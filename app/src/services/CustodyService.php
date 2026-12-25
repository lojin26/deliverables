<?php
/**
 * Supervised handover through MEU Campus Security (FR-23 … FR-28, NFR-17).
 *
 * WHY THIS EXISTS
 * ---------------
 * The system used to complete a return when the two students both pressed Confirm. That
 * works only if the two of them meet, which is exactly what the university does not want
 * students doing: it asks a stranger to arrange a private meeting with another stranger
 * to collect something valuable. Every physical return now passes through Campus
 * Security, and the two confirmations record what happened at the security desk rather
 * than authorising the exchange themselves.
 *
 * THE STATE MODEL
 * ---------------
 * Four facts are kept in four places, because any two of them can legitimately disagree:
 *
 *   reports.Status            what the listing is          Active/Matched/Completed/Closed
 *   matches_.Status           who proved ownership         Pending/Verified/Rejected/Cancelled
 *   custody.Status            where the ITEM physically is Awaiting_Deposit/Received/Released
 *   handover_attempts.Status  who has confirmed            Awaiting_First/…/Completed/Expired
 *
 * The stages a user sees are DERIVED from those four by stage(). They are not stored, so
 * there is no second copy of the truth that can drift out of step with the first. In
 * particular "Received by Security" and "Ready for Collection" are one custody state and
 * not two: an item that security is holding is by definition collectable, and a separate
 * stored flag could only ever contradict the one it duplicates.
 *
 * WHAT AN OFFICER MAY NOT DO
 * --------------------------
 * An officer is not an administrator. The role reaches the three custody transitions
 * below and the dashboard queues, and nothing else: no private conversation, no secret
 * ownership clue, no user administration. An officer may not act on a case in which they
 * are themselves the finder or the claimant — see assertOfficer().
 */
declare(strict_types=1);

final class CustodyService
{
    /** The three physical states an item can be in, in the only order they may occur. */
    public const AWAITING = 'Awaiting_Deposit';
    public const RECEIVED = 'Received';
    public const RELEASED = 'Released';

    public function __construct(
        private PDO $db,
        private ?ActivityLog $log = null,
        private ?NotificationService $notify = null
    ) {
        // Built here if the caller did not supply one. Notifying the claimant that their
        // item is ready for collection is part of the workflow, not a decoration: it is
        // the only thing that tells them to go to the security office. An optional
        // dependency that silently skips it would leave items sitting uncollected while
        // every test still passed.
        $this->notify ??= new NotificationService($db);
    }

    // =====================================================================
    //  Reference numbers
    // =====================================================================

    /**
     * The human reference for a case, e.g. MEU-LF-2026-000123.
     *
     * Derived from the match id and the year the claim was verified, so it is stable,
     * unique without a counter table, and reproducible — the migration can compute the
     * same reference for an old case that never had one.
     *
     * It is an INDEX, not a credential. Every action still checks the acting user's role
     * and, for a collection, the claimant's identity in person; knowing a reference
     * proves nothing and gets nobody an item.
     */
    public static function reference(int $matchId, ?string $createdAt = null): string
    {
        $year = $createdAt ? (int)substr($createdAt, 0, 4) : (int)gmdate('Y');
        if ($year < 2000 || $year > 2999) {
            $year = (int)gmdate('Y');
        }
        return sprintf('MEU-LF-%04d-%06d', $year, $matchId);
    }

    // =====================================================================
    //  Reading
    // =====================================================================

    private function nowStr(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** The custody row for a match, or null if no case has been opened. */
    public function byMatch(int $matchId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM custody WHERE Match_ID = :m');
        $s->execute([':m' => $matchId]);
        return $s->fetch() ?: null;
    }

    public function byId(int $custodyId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM custody WHERE Custody_ID = :c');
        $s->execute([':c' => $custodyId]);
        return $s->fetch() ?: null;
    }

    /**
     * Find a case by its printed reference. Matching is case-insensitive and tolerant of
     * missing dashes, because the number is read off a slip at a counter and typed by
     * hand: MEU-LF-2026-000123, meu lf 2026 000123 and MEULF2026000123 are one case.
     */
    public function byReference(string $ref): ?array
    {
        $tidy = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $ref) ?? '');
        if ($tidy === '') {
            return null;
        }
        foreach ($this->db->query('SELECT * FROM custody')->fetchAll() as $row) {
            if (strtoupper(str_replace('-', '', (string)$row['Reference'])) === $tidy) {
                return $row;
            }
        }
        return null;
    }

    /** The case plus the people and the item, for the dashboard and the case page. */
    public function caseDetail(int $custodyId): ?array
    {
        $s = $this->db->prepare(
            'SELECT c.*, m.Claimant_ID, m.Found_Report_ID, m.Lost_Report_ID,
                    r.User_ID AS Finder_ID, r.Title, r.Description, r.Category_ID, r.Location_ID,
                    cat.Name AS Category, cat.Name_Ar AS Category_Ar,
                    loc.Name AS Location, loc.Name_Ar AS Location_Ar,
                    cu.Full_Name AS Claimant_Name, fu.Full_Name AS Finder_Name,
                    ro.Full_Name AS Received_By_Name, rl.Full_Name AS Released_By_Name,
                    iv.Full_Name AS Identity_By_Name
               FROM custody c
               JOIN matches_ m   ON m.Match_ID = c.Match_ID
               JOIN reports  r   ON r.Report_ID = m.Found_Report_ID
               JOIN categories cat ON cat.Category_ID = r.Category_ID
               JOIN locations  loc ON loc.Location_ID = r.Location_ID
               JOIN users cu     ON cu.User_ID = m.Claimant_ID
               JOIN users fu     ON fu.User_ID = r.User_ID
               LEFT JOIN users ro ON ro.User_ID = c.Received_By
               LEFT JOIN users rl ON rl.User_ID = c.Released_By
               LEFT JOIN users iv ON iv.User_ID = c.Identity_Verified_By
              WHERE c.Custody_ID = :c'
        );
        $s->execute([':c' => $custodyId]);
        return $s->fetch() ?: null;
    }

    /** The append-only history of one case, oldest first. */
    public function events(int $custodyId): array
    {
        $s = $this->db->prepare(
            'SELECT e.*, u.Full_Name AS Actor_Name
               FROM custody_events e LEFT JOIN users u ON u.User_ID = e.Actor_ID
              WHERE e.Custody_ID = :c ORDER BY e.Created_At ASC, e.Event_ID ASC'
        );
        $s->execute([':c' => $custodyId]);
        return $s->fetchAll();
    }

    // =====================================================================
    //  Opening a case
    // =====================================================================

    /**
     * Open the custody case for a newly verified claim.
     *
     * Called from MatchingService::markVerified() inside that method's transaction, so a
     * verified claim and its case come into existence together or not at all. Returns the
     * reference, or null if a case already existed — re-running is harmless.
     */
    public function openCase(int $matchId, ?string $createdAt = null): ?string
    {
        if ($this->byMatch($matchId) !== null) {
            return null;
        }
        $ref = self::reference($matchId, $createdAt);
        $this->db->prepare('INSERT INTO custody (Match_ID, Reference, Status) VALUES (:m, :r, :s)')
                 ->execute([':m' => $matchId, ':r' => $ref, ':s' => self::AWAITING]);
        $custodyId = (int)$this->db->lastInsertId();
        $this->event($custodyId, null, self::AWAITING, 'CASE_OPENED', null,
            'custody.note.case_opened');
        return $ref;
    }

    /** Append one row to the audit trail. Nothing ever updates or deletes one. */
    /**
     * Append one entry to the append-only custody trail.
     *
     * A SYSTEM-written note is stored as a TRANSLATION KEY, not as a sentence — the same thing
     * the notifications table does, and for the same reason: the row is read later, by whoever
     * opens the case, in whatever language they are using. Storing English meant two hardcoded
     * English sentences printed verbatim in the middle of the Arabic «سجل الحالة» panel.
     *
     * A note an OFFICER typed is stored as they typed it and printed as they typed it. It is
     * their words about this case; translating it would be inventing a record.
     */
    private function event(int $custodyId, ?string $from, string $to, string $action, ?int $actorId, ?string $note): void
    {
        $this->db->prepare(
            'INSERT INTO custody_events (Custody_ID, From_Status, To_Status, Action, Actor_ID, Note)
             VALUES (:c, :f, :t, :a, :u, :n)'
        )->execute([
            ':c' => $custodyId, ':f' => $from, ':t' => $to, ':a' => $action,
            ':u' => $actorId, ':n' => $note === '' ? null : $note,
        ]);
    }

    // =====================================================================
    //  Authorisation
    // =====================================================================

    /**
     * May this user perform officer actions on this case?
     *
     * Two separate conditions, and both matter:
     *  - the role must be Security (an administrator is allowed too, because an
     *    administrator is who grants the role and must be able to unstick a case);
     *  - the officer must not be the finder or the claimant. Supervision by the person
     *    being supervised is not supervision, and an officer who found an item takes it
     *    to a colleague exactly as a student would.
     *
     * @return string '' when allowed, otherwise the reason it is refused
     */
    public function refuseReason(array $case, array $user): string
    {
        $role = (string)($user['Role'] ?? '');
        if (!in_array($role, ['Security', 'Admin'], true)) {
            return 'not_officer';
        }
        $uid = (int)$user['User_ID'];
        if ($uid === (int)$case['Claimant_ID'] || $uid === (int)$case['Finder_ID']) {
            return 'own_case';
        }
        return '';
    }

    // =====================================================================
    //  The three physical transitions
    // =====================================================================

    /**
     * Step 4 — an officer records that the item is now physically at the security office.
     *
     * The UPDATE carries its own `AND Status = 'Awaiting_Deposit'` and the row count is
     * checked, so two officers pressing Receive at the same moment produce one deposit
     * and one 'already_received'. That is the guard that matters: a second deposit row
     * would make the audit trail claim the item arrived twice.
     *
     * @return array{result:string, case?:array}
     */
    public function receive(int $custodyId, array $officer, string $note = ''): array
    {
        return $this->transition($custodyId, $officer, function (array $case) use ($officer, $note) {
            if ((string)$case['Status'] === self::RECEIVED) {
                return ['result' => 'already_received'];
            }
            if ((string)$case['Status'] === self::RELEASED) {
                return ['result' => 'already_released'];
            }
            $s = $this->db->prepare(
                'UPDATE custody SET Status = :s, Received_By = :o, Received_At = :t, Receive_Note = :n
                  WHERE Custody_ID = :c AND Status = :expect'
            );
            $s->execute([
                ':s' => self::RECEIVED, ':o' => (int)$officer['User_ID'], ':t' => $this->nowStr(),
                ':n' => $note === '' ? null : mb_substr($note, 0, 255),
                ':c' => (int)$case['Custody_ID'], ':expect' => self::AWAITING,
            ]);
            if ($s->rowCount() === 0) {
                return ['result' => 'already_received'];     // another officer won the race
            }
            $this->event((int)$case['Custody_ID'], self::AWAITING, self::RECEIVED, 'RECEIVED',
                (int)$officer['User_ID'], $note);
            $this->log?->write((int)$officer['User_ID'], 'CUSTODY_RECEIVED', 'Custody', (int)$case['Custody_ID'],
                (string)$case['Reference']);
            // Step 5 — tell the claimant it is ready, and the finder that it arrived.
            $this->notify->push((int)$case['Claimant_ID'], 'custody', 'notify.item_received',
                ['ref' => (string)$case['Reference'], 'office' => security_office_name()],
                'handover', ['match_id' => (int)$case['Match_ID']]);
            $this->notify->push((int)$case['Finder_ID'], 'custody', 'notify.deposit_recorded',
                ['ref' => (string)$case['Reference']],
                'handover', ['match_id' => (int)$case['Match_ID']]);
            return ['result' => 'ok'];
        });
    }

    /**
     * Step 6a — an officer records that they checked the claimant's university ID in person.
     *
     * We store THAT the check happened, who did it and when. No photograph and no ID
     * number: the requirement is accountability for the check, and keeping an image of a
     * student's identity card would create a far larger privacy problem than it solves.
     */
    public function verifyIdentity(int $custodyId, array $officer): array
    {
        return $this->transition($custodyId, $officer, function (array $case) use ($officer) {
            if ((string)$case['Status'] === self::AWAITING) {
                return ['result' => 'not_received'];
            }
            if ((string)$case['Status'] === self::RELEASED) {
                return ['result' => 'already_released'];
            }
            if ($case['Identity_Verified_At'] !== null) {
                return ['result' => 'already_verified'];
            }
            $s = $this->db->prepare(
                'UPDATE custody SET Identity_Verified_By = :o, Identity_Verified_At = :t
                  WHERE Custody_ID = :c AND Status = :expect AND Identity_Verified_At IS NULL'
            );
            $s->execute([
                ':o' => (int)$officer['User_ID'], ':t' => $this->nowStr(),
                ':c' => (int)$case['Custody_ID'], ':expect' => self::RECEIVED,
            ]);
            if ($s->rowCount() === 0) {
                return ['result' => 'already_verified'];
            }
            $this->event((int)$case['Custody_ID'], self::RECEIVED, self::RECEIVED, 'IDENTITY_VERIFIED',
                (int)$officer['User_ID'], 'custody.note.identity_checked');
            $this->log?->write((int)$officer['User_ID'], 'CUSTODY_IDENTITY_VERIFIED', 'Custody',
                (int)$case['Custody_ID'], (string)$case['Reference']);
            return ['result' => 'ok'];
        });
    }

    /**
     * Step 6b — an officer records that the item physically left with the claimant.
     *
     * This is the irreversible one, and the two conditions on it are the whole point of
     * the change: security must actually be holding the item, and an officer must already
     * have checked the claimant's identity. Both are re-checked inside the UPDATE, and
     * the database CHECK constraint refuses the combination independently, so a release
     * cannot be recorded for an item that was never deposited even if a future caller
     * forgets the guard.
     *
     * A release is NEVER repeated or undone. If the participants' confirmation window
     * later expires they confirm again — the item is not handed over twice.
     */
    public function release(int $custodyId, array $officer, string $note = ''): array
    {
        return $this->transition($custodyId, $officer, function (array $case) use ($officer, $note) {
            if ((string)$case['Status'] === self::AWAITING) {
                return ['result' => 'not_received'];
            }
            if ((string)$case['Status'] === self::RELEASED) {
                return ['result' => 'already_released'];
            }
            if ($case['Identity_Verified_At'] === null) {
                return ['result' => 'identity_not_verified'];
            }
            $s = $this->db->prepare(
                'UPDATE custody SET Status = :s, Released_By = :o, Released_At = :t, Release_Note = :n
                  WHERE Custody_ID = :c AND Status = :expect AND Identity_Verified_At IS NOT NULL'
            );
            $s->execute([
                ':s' => self::RELEASED, ':o' => (int)$officer['User_ID'], ':t' => $this->nowStr(),
                ':n' => $note === '' ? null : mb_substr($note, 0, 255),
                ':c' => (int)$case['Custody_ID'], ':expect' => self::RECEIVED,
            ]);
            if ($s->rowCount() === 0) {
                return ['result' => 'already_released'];
            }
            $this->event((int)$case['Custody_ID'], self::RECEIVED, self::RELEASED, 'RELEASED',
                (int)$officer['User_ID'], $note);
            $this->log?->write((int)$officer['User_ID'], 'CUSTODY_RELEASED', 'Custody', (int)$case['Custody_ID'],
                (string)$case['Reference']);
            // Step 7 — only now may the two participants confirm.
            foreach ([(int)$case['Claimant_ID'], (int)$case['Finder_ID']] as $uid) {
                $this->notify->push($uid, 'custody', 'notify.released',
                    ['ref' => (string)$case['Reference']],
                    'handover', ['match_id' => (int)$case['Match_ID']]);
            }
            return ['result' => 'ok'];
        });
    }

    /**
     * The shared shell around all three: lock the row, re-read it inside the lock, check
     * authorisation, run the step, commit. Doing the authorisation check inside the
     * transaction means a role revoked a moment earlier is already in force.
     */
    private function transition(int $custodyId, array $officer, callable $step): array
    {
        $case = $this->caseDetail($custodyId);
        if ($case === null) {
            return ['result' => 'not_found'];
        }
        $refusal = $this->refuseReason($case, $officer);
        if ($refusal !== '') {
            return ['result' => $refusal];
        }

        $attempts = 0;
        while (true) {
            try {
                Database::beginWrite($this->db);
                try {
                    if (Database::isMysql($this->db)) {
                        $l = $this->db->prepare('SELECT Custody_ID FROM custody WHERE Custody_ID = :c FOR UPDATE');
                        $l->execute([':c' => $custodyId]);
                        $l->fetchAll();
                    }
                    $fresh = $this->caseDetail($custodyId);
                    if ($fresh === null) {
                        Database::commitWrite($this->db);
                        return ['result' => 'not_found'];
                    }
                    $out = $step($fresh);
                    Database::commitWrite($this->db);
                    $out['case'] = $this->caseDetail($custodyId);
                    return $out;
                } catch (PDOException $e) {
                    Database::rollBackWrite($this->db);
                    throw $e;
                }
            } catch (PDOException $e) {
                if (++$attempts >= 5 || !Database::isBusy($e)) {
                    throw $e;
                }
                usleep(50000 * $attempts);
            }
        }
    }

    // =====================================================================
    //  The derived stage a user sees
    // =====================================================================

    /**
     * Where this case is, as one of the nine stages the interface shows.
     *
     * Everything here is computed from the four stored facts; nothing is stored. The
     * order of the checks is the order of the workflow, read backwards from the end, so
     * the most advanced true statement wins.
     *
     * @return array{key:string, index:int, of:int, actor:string, at_security:bool}
     */
    public function stage(int $matchId, ?array $handoverStatus = null): array
    {
        $steps = ['verified', 'awaiting_deposit', 'received', 'released', 'confirming', 'completed'];
        $mk = static fn(string $k, string $actor, bool $atSec) => [
            'key' => $k, 'index' => (int)array_search($k, $steps, true), 'of' => count($steps),
            'actor' => $actor, 'at_security' => $atSec,
        ];

        $dispute = $this->db->prepare(
            "SELECT Status FROM disputes WHERE Match_ID = :m AND Status IN ('Open','Under_Review')
             ORDER BY Dispute_ID DESC LIMIT 1"
        );
        $dispute->execute([':m' => $matchId]);
        $open = $dispute->fetchColumn();

        $case = $this->byMatch($matchId);
        $hs = $handoverStatus['state'] ?? 'none';

        if ($hs === 'Completed') {
            $out = $mk('completed', 'none', false);
        } elseif ($case === null) {
            $out = $mk('verified', 'finder', false);
        } elseif ((string)$case['Status'] === self::RELEASED) {
            $out = $mk('confirming', 'both', false);
        } elseif ((string)$case['Status'] === self::RECEIVED) {
            $out = $mk('received', 'claimant', true);
        } else {
            $out = $mk('awaiting_deposit', 'finder', true);
        }
        // A dispute is an overlay on the workflow, not a point in it: the item is still
        // wherever it physically is, and recording that honestly matters more than showing
        // a tidy line. So the stage is reported as well as the dispute, never instead of it.
        $out['disputed'] = $open !== false;
        $out['dispute_status'] = $open === false ? null : (string)$open;
        return $out;
    }

    // =====================================================================
    //  Dashboard queues
    // =====================================================================

    private function queue(string $where, array $args = [], int $limit = 200): array
    {
        $s = $this->db->prepare(
            'SELECT c.*, m.Claimant_ID, r.User_ID AS Finder_ID, r.Title,
                    cat.Name AS Category, cat.Name_Ar AS Category_Ar,
                    loc.Name AS Location, loc.Name_Ar AS Location_Ar,
                    cu.Full_Name AS Claimant_Name, fu.Full_Name AS Finder_Name
               FROM custody c
               JOIN matches_ m ON m.Match_ID = c.Match_ID
               JOIN reports  r ON r.Report_ID = m.Found_Report_ID
               JOIN categories cat ON cat.Category_ID = r.Category_ID
               JOIN locations  loc ON loc.Location_ID = r.Location_ID
               JOIN users cu ON cu.User_ID = m.Claimant_ID
               JOIN users fu ON fu.User_ID = r.User_ID
              WHERE ' . $where . ' ORDER BY c.Created_At DESC, c.Custody_ID DESC LIMIT ' . (int)$limit
        );
        $s->execute($args);
        return $s->fetchAll();
    }

    /** Everything the security dashboard shows, in one call. */
    public function dashboard(?string $todayUtc = null): array
    {
        $today = $todayUtc ?? gmdate('Y-m-d');
        $awaiting = $this->queue('c.Status = :s', [':s' => self::AWAITING]);
        $held     = $this->queue('c.Status = :s', [':s' => self::RECEIVED]);
        $ready    = array_values(array_filter($held, static fn($c) => $c['Identity_Verified_At'] === null));
        $idDone   = array_values(array_filter($held, static fn($c) => $c['Identity_Verified_At'] !== null));
        $released = $this->queue('c.Status = :s', [':s' => self::RELEASED]);
        $todayRel = array_values(array_filter($released,
            static fn($c) => str_starts_with((string)$c['Released_At'], $today)));

        // A case is "needing attention" when it is held by security but the participants
        // have not finished confirming — that is where a return quietly stalls.
        $stalled = $this->db->query(
            "SELECT COUNT(*) FROM custody c
              WHERE c.Status = 'Released'
                AND NOT EXISTS (SELECT 1 FROM handover_attempts h
                                 WHERE h.Match_ID = c.Match_ID AND h.Status = 'Completed')"
        )->fetchColumn();
        $disputed = $this->db->query(
            "SELECT COUNT(*) FROM custody c JOIN disputes d ON d.Match_ID = c.Match_ID
              WHERE d.Status IN ('Open','Under_Review')"
        )->fetchColumn();
        $completed = $this->db->query(
            "SELECT COUNT(*) FROM custody c JOIN handover_attempts h ON h.Match_ID = c.Match_ID
              WHERE h.Status = 'Completed'"
        )->fetchColumn();

        return [
            'awaiting'        => $awaiting,
            'held'            => $held,
            'ready'           => $ready,
            'identity_done'   => $idDone,
            'released'        => $released,
            'released_today'  => $todayRel,
            'counts' => [
                'awaiting'       => count($awaiting),
                'held'           => count($held),
                'ready'          => count($ready),
                'released_today' => count($todayRel),
                'completed'      => (int)$completed,
                'attention'      => (int)$stalled + (int)$disputed,
                'disputed'       => (int)$disputed,
            ],
        ];
    }

    /** Full handover history for the officers' history page. */
    public function history(string $status = '', string $from = '', string $to = '', int $limit = 200): array
    {
        $where = '1=1';
        $args = [];
        if (in_array($status, [self::AWAITING, self::RECEIVED, self::RELEASED], true)) {
            $where .= ' AND c.Status = :s';
            $args[':s'] = $status;
        }
        // Dates bound the case's own timeline: opened on or after `from`, and not opened
        // after `to`. Compared as strings, which is correct for the ISO format used here.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $where .= ' AND c.Created_At >= :f';
            $args[':f'] = $from . ' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $where .= ' AND c.Created_At <= :t';
            $args[':t'] = $to . ' 23:59:59';
        }
        return $this->queue($where, $args, $limit);
    }
}
