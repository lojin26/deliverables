<?php
/**
 * Handover confirmation (FR-15..FR-17, NFR-06, NFR-07).
 *
 * Rules enforced here:
 *  - Campus Security must ALREADY have released the item (custody.Status = 'Released').
 *    Until then a confirmation is refused with 'awaiting_security': the two students
 *    can no longer complete a return between themselves.
 *  - Only the two verified participants (claimant + found-report owner) may confirm.
 *  - The FIRST confirmation starts a window of HANDOVER_WINDOW_SECONDS (default 3600).
 *  - The case is Completed only when the OTHER participant confirms with
 *    (second - first) <= window  (inclusive).
 *  - Expiry is an elapsed-time condition, evaluated lazily on every access: an
 *    attempt Awaiting_Second with now-first > window becomes Expired and a fresh
 *    attempt (Attempt_No+1) opens, requiring two NEW confirmations. Stale
 *    confirmations are never reused (they belong to the expired Attempt_ID).
 *  - A single confirmation, or the same user clicking twice, never completes a case.
 */
declare(strict_types=1);

final class HandoverService
{
    public function __construct(
        private PDO $db,
        private ?ActivityLog $log = null,
        private ?CustodyService $custody = null
    ) {}

    /**
     * Has Campus Security recorded that the item physically left with the claimant?
     *
     * This is the gate the whole change turns on. Before it, two students pressing
     * Confirm completed a return — which only works if they met, which is precisely what
     * the university does not want. Now the two confirmations RECORD a handover that
     * Campus Security has already supervised; they no longer authorise one.
     *
     * The constructor argument is optional only so callers need not wire it by hand: if
     * it is missing, one is built on the same connection. The gate is therefore always
     * active, and tests/test_handover.php asserts that a case with no release cannot
     * complete no matter how the service was constructed.
     */
    private function securityReleased(int $matchId): bool
    {
        // If no service was injected, build one on the same connection rather than
        // treating the gate as satisfied.
        //
        // This is not a detail. The constructor argument is optional for convenience, and
        // an earlier version of this method returned true when it was absent — which
        // meant every caller that omitted it (including the entire test suite) silently
        // ran the OLD two-person rule while reporting success. A security rule that can
        // be switched off by not passing an argument is not a rule.
        $custody = $this->custody ??= new CustodyService($this->db);
        $case = $custody->byMatch($matchId);
        return $case !== null && (string)$case['Status'] === CustodyService::RELEASED;
    }

    private function window(): int
    {
        return cfg_int('HANDOVER_WINDOW_SECONDS', 3600);
    }
    private function fmt(int $epoch): string
    {
        return gmdate('Y-m-d H:i:s', $epoch);
    }
    private function toEpoch(?string $dt): int
    {
        return $dt ? (int)strtotime($dt . ' UTC') : 0;
    }

    /**
     * Take a row lock on the match for the duration of the transaction, so the two
     * participants' confirmations are serialised on MySQL/InnoDB. SQLite has no
     * SELECT … FOR UPDATE (and serialises writers anyway), so it is skipped there.
     */
    private function lockMatch(int $matchId): void
    {
        if (!Database::isMysql($this->db)) {
            return;
        }
        $s = $this->db->prepare('SELECT Match_ID FROM matches_ WHERE Match_ID = :id FOR UPDATE');
        $s->execute([':id' => $matchId]);
        $s->fetchAll();
    }

    /** The claimant and found-report owner of a verified match, or null. */
    public function participants(int $matchId): ?array
    {
        $s = $this->db->prepare(
            'SELECT m.Match_ID, m.Status, m.Claimant_ID, r.User_ID AS Owner_ID, m.Found_Report_ID, m.Lost_Report_ID
             FROM matches_ m JOIN reports r ON r.Report_ID = m.Found_Report_ID
             WHERE m.Match_ID = :id'
        );
        $s->execute([':id' => $matchId]);
        $row = $s->fetch();
        return $row ?: null;
    }

    public function isParticipant(int $matchId, int $userId): bool
    {
        $m = $this->participants($matchId);
        return $m !== null && in_array($userId, [(int)$m['Claimant_ID'], (int)$m['Owner_ID']], true);
    }

    /**
     * Lazily expire the open attempt if its window elapsed, optionally opening a fresh one.
     * @return array{attempt: ?array, just_expired: bool}
     */
    public function currentAttempt(int $matchId, ?int $now = null, bool $createIfNone = false): array
    {
        $now ??= time();
        $s = $this->db->prepare('SELECT * FROM handover_attempts WHERE Match_ID = :m ORDER BY Attempt_No DESC LIMIT 1');
        $s->execute([':m' => $matchId]);
        $att = $s->fetch() ?: null;
        $lastNo = $att ? (int)$att['Attempt_No'] : 0;
        $justExpired = false;

        if ($att && $att['Status'] === 'Awaiting_Second') {
            $elapsed = $now - $this->toEpoch($att['First_Confirmed_At']);
            if ($elapsed > $this->window()) {
                $this->db->prepare('UPDATE handover_attempts SET Status = \'Expired\' WHERE Attempt_ID = :a')
                         ->execute([':a' => $att['Attempt_ID']]);
                $this->log?->write(null, 'HANDOVER_EXPIRED', 'Match', $matchId);
                $att = null;
                $justExpired = true;
            }
        }
        // A Completed attempt is TERMINAL (Figure 5.12): never open a fresh attempt after
        // one. Only a swept-away Expired attempt, or no attempt at all, may start a retry.
        if (($att === null || $att['Status'] === 'Expired') && $createIfNone) {
            $next = $lastNo + 1; // never reuse an attempt number
            $this->db->prepare('INSERT INTO handover_attempts (Match_ID, Attempt_No, Status) VALUES (:m, :n, \'Awaiting_First\')')
                     ->execute([':m' => $matchId, ':n' => $next]);
            $id = (int)$this->db->lastInsertId();
            $s2 = $this->db->prepare('SELECT * FROM handover_attempts WHERE Attempt_ID = :a');
            $s2->execute([':a' => $id]);
            $att = $s2->fetch() ?: null;
        }
        return ['attempt' => $att, 'just_expired' => $justExpired];
    }

    /**
     * Record a handover confirmation by $userId.
     * @return array{result:string, attempt_no:int, elapsed?:int}
     *   result ∈ {first_recorded, completed, duplicate, expired_retry, not_participant,
     *             not_verified, already_completed, awaiting_security}
     */
    public function confirm(int $matchId, int $userId, ?int $now = null): array
    {
        $now ??= time();
        $m = $this->participants($matchId);
        if ($m === null || $m['Status'] !== 'Verified') {
            return ['result' => 'not_verified', 'attempt_no' => 0];
        }
        if (!in_array($userId, [(int)$m['Claimant_ID'], (int)$m['Owner_ID']], true)) {
            return ['result' => 'not_participant', 'attempt_no' => 0];
        }
        // The supervised-handover gate. Confirmations describe what happened at the
        // security desk, so there is nothing to describe until security says the item
        // left with the claimant. Checked here, on the server, whatever the two of them
        // may have agreed in chat.
        if (!$this->securityReleased($matchId)) {
            return ['result' => 'awaiting_security', 'attempt_no' => 0];
        }

        // Two participants may click Confirm at the same instant. A transient lock is
        // retried rather than surfaced as an error, so neither confirmation is lost.
        $attempts = 0;
        while (true) {
            try {
                return $this->confirmOnce($matchId, $userId, $now, $m);
            } catch (PDOException $e) {
                if (++$attempts >= 5 || !Database::isBusy($e)) {
                    throw $e;
                }
                usleep(50000 * $attempts); // 50ms, 100ms, 150ms, 200ms
            }
        }
    }

    /** One attempt at recording a confirmation, inside a single write transaction. */
    private function confirmOnce(int $matchId, int $userId, int $now, array $m): array
    {
        Database::beginWrite($this->db);
        try {
            // Serialise the two participants on MySQL/InnoDB. SQLite serialises writers by
            // itself, so without this lock the dual-confirmation race is only safe on the
            // demo database; on InnoDB two simultaneous confirmations could each read one
            // confirmation and neither would complete the case.
            $this->lockMatch($matchId);

            // sweep expiry + get (or open) the live attempt
            $cur = $this->currentAttempt($matchId, $now, true);
            $att = $cur['attempt'];
            $sweptExpired = $cur['just_expired'];

            // Completed is terminal: an extra click on a stale page must not re-open the case.
            if ($att === null || $att['Status'] === 'Completed') {
                Database::commitWrite($this->db);
                return ['result' => 'already_completed', 'attempt_no' => $att === null ? 0 : (int)$att['Attempt_No']];
            }
            $attemptId = (int)$att['Attempt_ID'];
            $attemptNo = (int)$att['Attempt_No'];

            // duplicate confirmation by the same user on this attempt -> idempotent, case stays open
            $dup = $this->db->prepare('SELECT COUNT(*) FROM confirmations WHERE Attempt_ID = :a AND User_ID = :u');
            $dup->execute([':a' => $attemptId, ':u' => $userId]);
            if ((int)$dup->fetchColumn() > 0) {
                Database::commitWrite($this->db);
                return ['result' => 'duplicate', 'attempt_no' => $attemptNo];
            }

            $this->db->prepare('INSERT INTO confirmations (Attempt_ID, User_ID, Confirmed_At) VALUES (:a, :u, :t)')
                     ->execute([':a' => $attemptId, ':u' => $userId, ':t' => $this->fmt($now)]);

            $cs = $this->db->prepare('SELECT User_ID, Confirmed_At FROM confirmations WHERE Attempt_ID = :a ORDER BY Confirmed_At ASC, Confirmation_ID ASC');
            $cs->execute([':a' => $attemptId]);
            $confs = $cs->fetchAll();

            if (count($confs) === 1) {
                // first confirmation of this attempt -> start the clock
                $this->db->prepare('UPDATE handover_attempts SET Status = \'Awaiting_Second\', First_Confirmed_At = :t WHERE Attempt_ID = :a')
                         ->execute([':t' => $this->fmt($now), ':a' => $attemptId]);
                $this->log?->write($userId, $sweptExpired ? 'HANDOVER_EXPIRED_RETRY' : 'HANDOVER_FIRST_CONFIRM', 'Match', $matchId);
                Database::commitWrite($this->db);
                // if a stale attempt was just expired, this confirmation starts a fresh attempt
                return ['result' => $sweptExpired ? 'expired_retry' : 'first_recorded', 'attempt_no' => $attemptNo];
            }

            // second confirmation of this attempt. The sweep guarantees it is within the window.
            $elapsed = $now - $this->toEpoch($confs[0]['Confirmed_At']);
            $this->db->prepare('UPDATE handover_attempts SET Status = \'Completed\', Completed_At = :t WHERE Attempt_ID = :a')
                     ->execute([':t' => $this->fmt($now), ':a' => $attemptId]);
            // Only a report that is still in the handover reaches Completed. A report the
            // owner has already Closed stays Closed: Closed is a terminal withdrawal and a
            // handover must not silently reverse it (Table 5.2 / Figure 5.12).
            $this->db->prepare('UPDATE reports SET Status = \'Completed\' WHERE Report_ID = :r AND Status IN (\'Active\', \'Matched\')')
                     ->execute([':r' => (int)$m['Found_Report_ID']]);
            if ($m['Lost_Report_ID'] !== null) {
                $this->db->prepare('UPDATE reports SET Status = \'Completed\' WHERE Report_ID = :r AND Status IN (\'Active\', \'Matched\')')
                         ->execute([':r' => (int)$m['Lost_Report_ID']]);
            }
            $this->log?->write($userId, 'HANDOVER_COMPLETED', 'Match', $matchId, 'elapsed=' . $elapsed . 's');
            Database::commitWrite($this->db);
            return ['result' => 'completed', 'attempt_no' => $attemptNo, 'elapsed' => $elapsed];
        } catch (PDOException $e) {
            Database::rollBackWrite($this->db);
            throw $e;
        }
    }

    /** A plain-language status for the handover UI. */
    public function status(int $matchId, ?int $now = null): array
    {
        $now ??= time();
        $cur = $this->currentAttempt($matchId, $now, false); // may lazily expire a ghosted attempt
        $att = $cur['attempt'];
        if ($att === null) {
            // re-read the latest row to surface a just-expired attempt
            $s = $this->db->prepare('SELECT * FROM handover_attempts WHERE Match_ID = :m ORDER BY Attempt_No DESC LIMIT 1');
            $s->execute([':m' => $matchId]);
            $att = $s->fetch() ?: null;
            if ($att === null) {
                return ['state' => 'none', 'label' => t('handover.label.none')];
            }
        }
        // The label is translated for display; the Status value itself stays English.
        $labels = [
            'Awaiting_First'  => t('handover.label.Awaiting_First'),
            'Awaiting_Second' => t('handover.label.Awaiting_Second'),
            'Completed'       => t('handover.label.Completed'),
            'Expired'         => t('handover.label.Expired'),
        ];
        $out = ['state' => $att['Status'], 'label' => $labels[$att['Status']] ?? $att['Status'], 'attempt_no' => (int)$att['Attempt_No']];
        if ($att['Status'] === 'Awaiting_Second') {
            $out['deadline_epoch'] = $this->toEpoch($att['First_Confirmed_At']) + $this->window();
            $out['seconds_left'] = max(0, $out['deadline_epoch'] - $now);
        }
        return $out;
    }
}
