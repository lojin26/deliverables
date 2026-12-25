<?php
/**
 * Responses to a report (FR-29 … FR-34).
 *
 * A report used to be a notice. Now it can be answered, in whichever of the two
 * directions makes sense:
 *
 *   a LOST report  →  "I may have found it"   (Kind = 'Found_It')
 *   a FOUND report →  "This might be mine"    (Kind = 'Mine')
 *
 * WHAT THIS SERVICE DOES NOT DO, AND THAT IS THE POINT
 * ----------------------------------------------------
 * It does not decide ownership. Blind matching still does, unchanged: the answer a
 * person types is handed straight to MatchingService and is never stored by this class.
 * A photograph can support a claim and can never grant one. What this service adds is
 * the conversation around that decision — who asked, what they said, what the owner is
 * allowed to see before the question is settled, and what happens to the losers when
 * somebody finally gets it right.
 *
 * THE ASYMMETRY, WHICH IS NOT AN ACCIDENT
 * ----------------------------------------
 * The two directions verify in opposite orders, because the secret belongs to whoever
 * is holding the item:
 *
 *   FOUND report: the finder already posted a clue. A claimant answers it when they
 *                 respond, so the response IS the verification attempt and resolves at
 *                 once.
 *   LOST report:  the finder has the item and supplies a clue of their own. Now the
 *                 person who lost it must answer, so the response WAITS and the owner
 *                 verifies afterwards.
 *
 * Either way the clue lives in found_item_security, attached to a Found report — never
 * in this table. A 'Found_It' response therefore always links to a Found report: one the
 * finder already filed, or one created from the response in the same transaction.
 */
declare(strict_types=1);

final class ResponseService
{
    /** Statuses, in the vocabulary the interface shows. */
    public const NEW_        = 'New';
    public const AWAITING    = 'Awaiting_Verification';
    public const IN_PROGRESS = 'Verification_In_Progress';
    public const VERIFIED    = 'Verified';
    public const REJECTED    = 'Rejected';
    public const DISMISSED   = 'Dismissed';
    public const CANCELLED   = 'Cancelled';

    /** A response is live — it still counts against the one-per-person rule. */
    public const OPEN_STATES = [self::NEW_, self::AWAITING, self::IN_PROGRESS];

    public function __construct(
        private PDO $db,
        private ?MatchingService $matching = null,
        private ?NotificationService $notify = null,
        private ?ActivityLog $log = null,
        private ?AttachmentService $attachments = null
    ) {
        // Built when absent rather than skipped. An earlier round in this project learned
        // the cost of an optional dependency that quietly disables a required step: the
        // whole test suite ran the old rule while reporting success.
        $this->matching    ??= new MatchingService($this->db, $this->log);
        $this->notify      ??= new NotificationService($this->db);
        $this->attachments ??= new AttachmentService($this->db);
    }

    // =====================================================================
    //  May this person respond at all?
    // =====================================================================

    /**
     * @return string '' when allowed, otherwise the reason, which is also a translation
     *                key suffix: respond.refuse.<reason>
     */
    public function refuseReason(array $report, array $user): string
    {
        $uid = (int)$user['User_ID'];
        if ((int)$report['User_ID'] === $uid) {
            return 'own_report';                       // §10: no responding to yourself
        }
        if (!in_array((string)$report['Status'], ['Active', 'Matched'], true)) {
            return 'closed_report';                    // completed or withdrawn
        }
        // A found item that already has a verified owner is settled.
        if ((string)$report['Report_Type'] === 'Found') {
            $s = $this->db->prepare(
                "SELECT 1 FROM matches_ WHERE Found_Report_ID = :r AND Status = 'Verified' AND Claimant_ID <> :u"
            );
            $s->execute([':r' => (int)$report['Report_ID'], ':u' => $uid]);
            if ($s->fetchColumn()) {
                return 'already_matched';
            }
        }
        $existing = $this->byReportAndUser((int)$report['Report_ID'], $uid);
        // One LIVE response per person (§10) — but a verification that is still in
        // progress is not a duplicate, it is the same person using the attempts the
        // blind-match rule already grants them. Treating it as a duplicate would have
        // silently cut five attempts down to one, which is a change to the ownership
        // rule made by accident in the interaction layer.
        if ($existing !== null
            && in_array((string)$existing['Status'], [self::NEW_, self::AWAITING], true)) {
            return 'duplicate';
        }
        if ($existing !== null && (string)$existing['Status'] === self::VERIFIED) {
            return 'already_verified';
        }
        if ($this->tooMany($uid)) {
            return 'rate_limited';
        }
        return '';
    }

    /**
     * Has this person responded too often, too fast?
     *
     * A plain count over a window, which is all that is needed here: the cost of a
     * response is a notification to a stranger, so the limit exists to stop someone
     * papering every open report rather than to stop a machine.
     */
    private function tooMany(int $userId): bool
    {
        $limit  = cfg_int('RESPONSE_RATE_LIMIT', 10);
        $window = cfg_int('RESPONSE_RATE_WINDOW_SECONDS', 3600);
        $since  = gmdate('Y-m-d H:i:s', time() - $window);
        $s = $this->db->prepare(
            'SELECT COUNT(*) FROM report_responses WHERE Responder_ID = :u AND Created_At >= :t'
        );
        $s->execute([':u' => $userId, ':t' => $since]);
        return (int)$s->fetchColumn() >= $limit;
    }

    // =====================================================================
    //  Reading
    // =====================================================================

    public function byId(int $responseId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM report_responses WHERE Response_ID = :r');
        $s->execute([':r' => $responseId]);
        return $s->fetch() ?: null;
    }

    public function byReportAndUser(int $reportId, int $userId): ?array
    {
        $s = $this->db->prepare(
            'SELECT * FROM report_responses WHERE Report_ID = :r AND Responder_ID = :u'
        );
        $s->execute([':r' => $reportId, ':u' => $userId]);
        return $s->fetch() ?: null;
    }

    /** How many live responses a report has — the number on the owner's badge. */
    public function countFor(int $reportId): int
    {
        $in = implode(',', array_fill(0, count(self::OPEN_STATES), '?'));
        $s = $this->db->prepare(
            "SELECT COUNT(*) FROM report_responses WHERE Report_ID = ? AND Status IN ($in)"
        );
        $s->execute(array_merge([$reportId], self::OPEN_STATES));
        return (int)$s->fetchColumn();
    }

    /**
     * How many responses the owner can actually SEE on the responses page.
     *
     * Every one of them, because {@see forReport()} filters by nothing — which is the whole
     * reason this exists beside countFor(). countFor() answers a different question, "how
     * many still need you", and it is right for that: a dismissed or cancelled response is
     * not work. But the report page used it to label a button that OPENS the full list, so
     * the moment a response left the open states the two disagreed.
     *
     * The symptom was worse than a wrong number. Verifying a finder is the most important
     * thing that happens to a report, and the instant it succeeded the owner's own page went
     * back to reading *"View Responses (0)"* above *"When somebody does, you will see it here
     * and in your notifications."* — the response had moved to Verified, which is not an open
     * state. The list behind that button still held it. Nothing threw, nothing logged, and
     * the page returned 200.
     */
    public function countAllFor(int $reportId): int
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM report_responses WHERE Report_ID = :r');
        $s->execute([':r' => $reportId]);
        return (int)$s->fetchColumn();
    }

    /** Every response to a report, newest first, for its owner. */
    public function forReport(int $reportId): array
    {
        $s = $this->db->prepare(
            'SELECT rr.*, u.Full_Name AS Responder_Name,
                    l.Name AS Found_Location, l.Name_Ar AS Found_Location_Ar,
                    lr.Title AS Linked_Title, lr.Report_Type AS Linked_Type
               FROM report_responses rr
               JOIN users u ON u.User_ID = rr.Responder_ID
               LEFT JOIN locations l ON l.Location_ID = rr.Found_Location_ID
               LEFT JOIN reports  lr ON lr.Report_ID = rr.Linked_Report_ID
              WHERE rr.Report_ID = :r
              ORDER BY rr.Created_At DESC, rr.Response_ID DESC'
        );
        $s->execute([':r' => $reportId]);
        return $s->fetchAll();
    }

    /** The responses this user has sent, for their own "my responses" list. */
    public function byResponder(int $userId): array
    {
        $s = $this->db->prepare(
            'SELECT rr.*, r.Title, r.Report_Type, r.Status AS Report_Status
               FROM report_responses rr JOIN reports r ON r.Report_ID = rr.Report_ID
              WHERE rr.Responder_ID = :u
              ORDER BY rr.Created_At DESC'
        );
        $s->execute([':u' => $userId]);
        return $s->fetchAll();
    }

    /**
     * What the report owner may be told about a response that is NOT yet verified.
     *
     * This is the heart of the privacy design, so it is written as an allow-list: the
     * method builds a sentence out of the few facts that cannot identify anybody or give
     * away an answer, and it never touches the message, the image or the responder's name.
     *
     * Safe: that a response exists, when it arrived, which campus location a finder named,
     * and the date they say they found it. A place and a date are already public on the
     * report the finder would otherwise have filed.
     *
     * Withheld: the private message, the photograph, the responder's identity, and of
     * course anything resembling the clue.
     */
    public function safeSummary(array $response, array $report): string
    {
        if ((string)$response['Kind'] === 'Found_It') {
            $where = trim((string)($response['Found_Location'] ?? ''));
            $when  = trim((string)($response['Found_On'] ?? ''));
            if ($where !== '' && $when !== '') {
                return t('respond.summary.found_where_when', [
                    'place' => ref_name($response, 'Found_Location'),
                    'date'  => $when,
                ]);
            }
            if ($where !== '') {
                return t('respond.summary.found_where', ['place' => ref_name($response, 'Found_Location')]);
            }
            return t('respond.summary.found');
        }
        return t('respond.summary.claim');
    }

    // =====================================================================
    //  Creating — "I may have found it", on a LOST report
    // =====================================================================

    /**
     * Record a finder's response to a lost report.
     *
     * The finder must end up owning a Found report, because that is where the clue lives
     * and what the owner will later be verified against. They either pick one they have
     * already filed or let this method create one from what they typed — which is the
     * whole point of the form: the same facts are not entered twice.
     *
     * @param array{message:string, attachment_id:?int, location_id:?int, found_on:string,
     *              clue:string, clue_prompt:string, existing_found_id:?int, title:string,
     *              description:string} $in
     * @return array{ok:bool, error:?string, response_id:?int, found_report_id:?int}
     */
    public function respondFoundIt(array $report, array $finder, array $in): array
    {
        $finderId = (int)$finder['User_ID'];
        // The photograph is stored before this method is called. A response that is refused
        // must not leave it behind: every refusal below goes through here.
        $fail = function (string $m) use ($in, $finderId): array {
            $this->attachments->discardUnused($in['attachment_id'] ?? null, $finderId);
            return ['ok' => false, 'error' => $m, 'response_id' => null, 'found_report_id' => null];
        };

        $refusal = $this->refuseReason($report, $finder);
        if ($refusal !== '') {
            return $fail(t('respond.refuse.' . $refusal));
        }
        $existing = $in['existing_found_id'] ?? null;
        // A place that is not on the campus list is refused here, as the report form refuses
        // it — it used to reach the INSERT and come back as a foreign-key error (HTTP 500).
        $locId = $in['location_id'] ?? null;
        if ($locId !== null && !$this->locationExists((int)$locId)) {
            return $fail(t('val.location_invalid'));
        }

        Database::beginWrite($this->db);
        try {
            if ($existing !== null) {
                // The finder chose a Found report they already filed. It must be theirs,
                // still open, and already carry a clue — otherwise there is nothing for
                // the owner to be verified against.
                $s = $this->db->prepare(
                    "SELECT r.*, (SELECT COUNT(*) FROM found_item_security f WHERE f.Report_ID = r.Report_ID) AS Has_Clue
                       FROM reports r
                      WHERE r.Report_ID = :r AND r.User_ID = :u AND r.Report_Type = 'Found'
                        AND r.Status IN ('Active','Matched')"
                );
                $s->execute([':r' => $existing, ':u' => $finderId]);
                $found = $s->fetch();
                if (!$found) {
                    Database::rollBackWrite($this->db);
                    return $fail(t('respond.err.bad_found_report'));
                }
                if ((int)$found['Has_Clue'] === 0) {
                    Database::rollBackWrite($this->db);
                    return $fail(t('respond.err.found_report_no_clue'));
                }
                $foundReportId = (int)$found['Report_ID'];
                // Offering this report as the answer makes the post's text public for the
                // item. If the detail recorded on it says nothing beyond that, nobody could
                // be verified against it any more — the owner included.
                if (!$this->matching->clueStaysPrivateWhenAnswering($foundReportId, (int)$report['Report_ID'])) {
                    Database::rollBackWrite($this->db);
                    return $fail(t('respond.err.found_report_clue_public'));
                }
            } else {
                // Create the Found report from this one form.
                $clue = trim((string)$in['clue']);
                if ($clue === '') {
                    Database::rollBackWrite($this->db);
                    return $fail(t('respond.err.clue_required'));
                }
                $title = trim((string)$in['title']) !== ''
                    ? mb_substr(trim((string)$in['title']), 0, 120)
                    : t('respond.generated_title', ['item' => (string)$report['Title']]);
                $desc = trim((string)$in['description']) !== ''
                    ? mb_substr(trim((string)$in['description']), 0, 1000)
                    : t('respond.generated_desc');
                $locId = $locId ?? (int)$report['Location_ID'];
                // The detail must be a real ownership test: long enough, not given away by
                // the hint, and adding something to what will be public — this listing AND
                // the Lost post it answers, which anybody can read beside it. The rules are
                // MatchingService's, the same ones the report form applies; nothing about
                // the comparison is learned here beyond which rule, if any, was broken.
                // 150 is the width of found_item_security.Clue_Prompt, and what the form allows.
                $hint = mb_substr(trim((string)$in['clue_prompt']), 0, 150);
                $problems = MatchingService::clueProblems(mb_substr($clue, 0, 255), $hint,
                    $this->matching->listingText($title, $desc, $hint, (int)$report['Category_ID'], (int)$locId,
                        [(int)$report['Report_ID']]));
                if ($problems !== []) {
                    Database::rollBackWrite($this->db);
                    return $fail(t($problems[0]));
                }

                $this->db->prepare(
                    "INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status, Search_Text)
                     VALUES (:u, :c, :l, 'Found', :t, :d, 'Active', :sx)"
                )->execute([
                    ':u' => $finderId, ':c' => (int)$report['Category_ID'], ':l' => $locId,
                    ':t' => $title, ':d' => $desc,
                    ':sx' => SearchEngine::indexValue($title, $desc),
                ]);
                $foundReportId = (int)$this->db->lastInsertId();
                $this->db->prepare(
                    'INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt) VALUES (:r, :c, :p)'
                )->execute([
                    ':r' => $foundReportId,
                    ':c' => mb_substr($clue, 0, 255),
                    ':p' => $hint !== '' ? $hint : null,
                ]);
            }

            $this->db->prepare(
                'INSERT INTO report_responses
                   (Report_ID, Responder_ID, Kind, Status, Message, Attachment_ID,
                    Found_Location_ID, Found_On, Linked_Report_ID)
                 VALUES (:r, :u, \'Found_It\', :s, :m, :a, :l, :fo, :lr)'
            )->execute([
                ':r' => (int)$report['Report_ID'], ':u' => $finderId, ':s' => self::NEW_,
                ':m' => mb_substr(trim((string)$in['message']), 0, 2000) ?: null,
                ':a' => $in['attachment_id'] ?? null,
                ':l' => $in['location_id'] ?? null,
                ':fo' => $this->validDate((string)$in['found_on']),
                ':lr' => $foundReportId,
            ]);
            $responseId = (int)$this->db->lastInsertId();
            Database::commitWrite($this->db);
        } catch (PDOException $e) {
            Database::rollBackWrite($this->db);
            // The unique index is the backstop behind refuseReason(): two rapid clicks
            // arrive as two inserts, and only one can win.
            if (str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate entry')) {
                return $fail(t('respond.refuse.duplicate'));
            }
            $this->attachments->discardUnused($in['attachment_id'] ?? null, $finderId);
            throw $e;
        }

        $this->log?->write($finderId, 'RESPONSE_FOUND_IT', 'Report', (int)$report['Report_ID']);
        // The owner is told that something arrived — never what, and never from whom.
        $this->notify->push(
            (int)$report['User_ID'], 'response', 'notify.response_found_it',
            ['item' => (string)$report['Title']],
            'reports/responses', ['id' => (int)$report['Report_ID']]
        );
        return ['ok' => true, 'error' => null, 'response_id' => $responseId, 'found_report_id' => $foundReportId];
    }

    // =====================================================================
    //  Creating — "This might be mine", on a FOUND report
    // =====================================================================

    /**
     * Record a claim on a found report AND run the existing blind match on it.
     *
     * The answer is passed through to MatchingService and is deliberately not written
     * anywhere by this method: §3 asks for the verification answer to be kept apart from
     * ordinary message content, and the simplest way to keep two things apart is for one
     * of them never to be stored.
     *
     * @param array{message:string, attachment_id:?int, answer:string, linked_lost_id:?int} $in
     * @return array{ok:bool, error:?string, result:string, response_id:?int, match_id:?int, attempts_left:int}
     */
    public function respondMine(array $report, array $claimant, array $in): array
    {
        $out = static fn(bool $ok, string $result, ?string $err = null, ?int $rid = null,
                         ?int $mid = null, int $left = 0): array => [
            'ok' => $ok, 'error' => $err, 'result' => $result,
            'response_id' => $rid, 'match_id' => $mid, 'attempts_left' => $left,
        ];

        $claimantId = (int)$claimant['User_ID'];
        $reportId = (int)$report['Report_ID'];
        // A refusal leaves nothing behind: not a claim, not an attempt, and not the
        // photograph that was stored before this method was called.
        $refuse = function (string $message) use ($out, $in, $claimantId): array {
            $this->attachments->discardUnused($in['attachment_id'] ?? null, $claimantId);
            return $out(false, 'refused', $message);
        };

        $refusal = $this->refuseReason($report, $claimant);
        if ($refusal !== '') {
            return $refuse(t('respond.refuse.' . $refusal));
        }
        $answer = MatchingService::cleanAnswer((string)($in['answer'] ?? ''));
        if ($answer === '') {
            return $refuse(t('respond.err.answer_required'));
        }

        // The claim itself goes through the unchanged machinery.
        try {
            $claim = $this->matching->startClaim($reportId, $claimantId, $in['linked_lost_id'] ?? null);
        } catch (RuntimeException $e) {
            return $refuse($e->getMessage());
        }
        $matchId = (int)$claim['Match_ID'];
        $verdict = $this->matching->verifyOwnership($matchId, $answer);

        $status = match ($verdict['result']) {
            'verified'  => self::VERIFIED,
            'rejected'  => self::REJECTED,
            'competing' => self::CANCELLED,
            'locked'    => self::REJECTED,
            default     => self::IN_PROGRESS,
        };

        // Record the interaction whatever the outcome: a failed attempt is part of the
        // history the owner and an administrator may need to see.
        try {
            $this->db->prepare(
                'INSERT INTO report_responses
                   (Report_ID, Responder_ID, Kind, Status, Message, Attachment_ID, Linked_Report_ID, Match_ID)
                 VALUES (:r, :u, \'Mine\', :s, :m, :a, :lr, :mid)'
            )->execute([
                ':r' => $reportId, ':u' => $claimantId, ':s' => $status,
                ':m' => mb_substr(trim((string)$in['message']), 0, 2000) ?: null,
                ':a' => $in['attachment_id'] ?? null,
                ':lr' => $in['linked_lost_id'] ?? null,
                ':mid' => $matchId,
            ]);
            $responseId = (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), 'UNIQUE') && !str_contains($e->getMessage(), 'Duplicate entry')) {
                throw $e;
            }
            // A second attempt on the same report updates the first row rather than
            // adding another: the owner should see one history per person, not a list.
            $this->db->prepare(
                'UPDATE report_responses SET Status = :s, Match_ID = :mid, Updated_At = :t
                  WHERE Report_ID = :r AND Responder_ID = :u'
            )->execute([
                ':s' => $status, ':mid' => $matchId, ':t' => gmdate('Y-m-d H:i:s'),
                ':r' => $reportId, ':u' => $claimantId,
            ]);
            $existing = $this->byReportAndUser($reportId, $claimantId);
            $responseId = $existing === null ? 0 : (int)$existing['Response_ID'];
            // The row keeps the message and photograph of the first attempt, so a
            // photograph sent with this one belongs to nothing.
            $this->attachments->discardUnused($in['attachment_id'] ?? null, $claimantId);
        }

        $this->log?->write($claimantId, 'RESPONSE_MINE_' . strtoupper($verdict['result']), 'Report', $reportId);

        if ($status === self::VERIFIED) {
            $this->onVerified($responseId, $matchId);
            return $out(true, 'verified', null, $responseId, $matchId);
        }
        // Not verified: the owner learns only that somebody tried.
        $this->notify->push(
            (int)$report['User_ID'], 'response', 'notify.response_claim',
            ['item' => (string)$report['Title']],
            'reports/responses', ['id' => $reportId]
        );
        return $out(true, (string)$verdict['result'], null, $responseId, $matchId,
            (int)($verdict['attempts_left'] ?? 0));
    }

    // =====================================================================
    //  The owner verifies a finder's response  (LOST report direction)
    // =====================================================================

    /**
     * The person who lost the item answers the finder's clue.
     *
     * @return array{ok:bool, result:string, message:string, match_id:?int, attempts_left:int}
     */
    public function verifyFoundItResponse(int $responseId, array $owner, string $answer): array
    {
        $r = static fn(bool $ok, string $result, string $msg, ?int $mid = null, int $left = 0): array =>
            ['ok' => $ok, 'result' => $result, 'message' => $msg, 'match_id' => $mid, 'attempts_left' => $left];

        $resp = $this->byId($responseId);
        if ($resp === null) {
            return $r(false, 'not_found', t('respond.err.not_found'));
        }
        $report = $this->report((int)$resp['Report_ID']);
        if ($report === null || (int)$report['User_ID'] !== (int)$owner['User_ID']) {
            return $r(false, 'forbidden', t('respond.err.not_yours'));
        }
        if ((string)$resp['Kind'] !== 'Found_It') {
            return $r(false, 'forbidden', t('respond.err.wrong_kind'));
        }
        if (!in_array((string)$resp['Status'], self::OPEN_STATES, true)) {
            return $r(false, 'closed', t('respond.err.response_closed'));
        }
        $foundReportId = (int)$resp['Linked_Report_ID'];
        if ($foundReportId <= 0) {
            return $r(false, 'closed', t('respond.err.no_found_report'));
        }
        // A blank answer is not an attempt. The "This is mine" form already refuses one
        // without spending anything; this path spent one of the five on a slip of the
        // space bar, which the browser's `required` attribute does not stop.
        $answer = MatchingService::cleanAnswer($answer);
        if ($answer === '') {
            return $r(false, 'refused', t('respond.err.answer_required'));
        }

        // The owner of the LOST report is the claimant against the finder's FOUND report.
        // Their own lost report is linked explicitly — this is the report they responded
        // from, not a guess made from a shared category.
        try {
            $claim = $this->matching->startClaim($foundReportId, (int)$owner['User_ID'], (int)$report['Report_ID']);
        } catch (RuntimeException $e) {
            return $r(false, 'refused', $e->getMessage());
        }
        $matchId = (int)$claim['Match_ID'];
        $verdict = $this->matching->verifyOwnership($matchId, $answer);

        $status = match ($verdict['result']) {
            'verified'  => self::VERIFIED,
            'rejected', 'locked' => self::REJECTED,
            'competing' => self::CANCELLED,
            default     => self::IN_PROGRESS,
        };
        $this->db->prepare(
            'UPDATE report_responses SET Status = :s, Match_ID = :m, Updated_At = :t WHERE Response_ID = :r'
        )->execute([':s' => $status, ':m' => $matchId, ':t' => gmdate('Y-m-d H:i:s'), ':r' => $responseId]);

        if ($status === self::VERIFIED) {
            $this->onVerified($responseId, $matchId);
            return $r(true, 'verified', t('claim.verified'), $matchId);
        }
        if ($status === self::REJECTED) {
            $this->notify->push((int)$resp['Responder_ID'], 'response', 'notify.response_rejected',
                ['item' => (string)$report['Title']], 'reports/view', ['id' => (int)$report['Report_ID']]);
            return $r(true, 'rejected', t('claim.rejected'), $matchId);
        }
        // Settled before the answer was read, so the wording cannot depend on it. These two
        // used to fall through to "That does not match. Attempts left: 0." — which a right
        // answer got and a wrong one did not.
        if ($verdict['result'] === 'competing') {
            return $r(true, 'competing', t('claim.competing'), $matchId);
        }
        if ($verdict['result'] === 'closed') {
            return $r(true, 'closed', t('claim.closed'), $matchId);
        }
        return $r(true, (string)$verdict['result'],
            t('claim.incorrect', ['count' => (int)($verdict['attempts_left'] ?? 0)]),
            $matchId, (int)($verdict['attempts_left'] ?? 0));
    }

    // =====================================================================
    //  What happens the moment a response is verified
    // =====================================================================

    /**
     * Deliver the response into the private conversation and settle the competitors.
     *
     * The private message and its photograph have been sitting unread since the response
     * was written. Now that both sides are known to each other they become the first
     * message of the conversation — the SAME attachment row, not a copy, so there is one
     * file on disk and one place to authorise.
     */
    public function onVerified(int $responseId, int $matchId): void
    {
        $resp = $this->byId($responseId);
        if ($resp === null) {
            return;
        }
        $conv = $this->db->prepare('SELECT Conversation_ID FROM conversations WHERE Match_ID = :m');
        $conv->execute([':m' => $matchId]);
        $conversationId = $conv->fetchColumn();
        if ($conversationId === false) {
            // markVerified() creates it; if it is somehow absent, create it rather than
            // losing the message.
            $this->db->prepare('INSERT INTO conversations (Match_ID) VALUES (:m)')->execute([':m' => $matchId]);
            $conversationId = (int)$this->db->lastInsertId();
        }

        $text = trim((string)($resp['Message'] ?? ''));
        $attachmentId = $resp['Attachment_ID'] !== null ? (int)$resp['Attachment_ID'] : null;
        if ($text !== '' || $attachmentId !== null) {
            // Only once. Re-running verification must not post the message twice.
            $dup = $this->db->prepare(
                'SELECT COUNT(*) FROM messages WHERE Conversation_ID = :c AND Sender_ID = :s AND Message_Text = :t'
            );
            $dup->execute([':c' => (int)$conversationId, ':s' => (int)$resp['Responder_ID'], ':t' => $text]);
            if ((int)$dup->fetchColumn() === 0) {
                $this->db->prepare(
                    'INSERT INTO messages (Conversation_ID, Sender_ID, Message_Text, Attachment_ID)
                     VALUES (:c, :s, :t, :a)'
                )->execute([
                    ':c' => (int)$conversationId, ':s' => (int)$resp['Responder_ID'],
                    ':t' => $text, ':a' => $attachmentId,
                ]);
            }
        }

        // Everyone else who was waiting on this report is told, and their response is
        // settled rather than left hanging. Their history is kept: Cancelled, not deleted.
        $others = $this->db->prepare(
            "SELECT Response_ID, Responder_ID FROM report_responses
              WHERE Report_ID = :r AND Response_ID <> :id AND Status IN ('New','Awaiting_Verification','Verification_In_Progress')"
        );
        $others->execute([':r' => (int)$resp['Report_ID'], ':id' => $responseId]);
        foreach ($others->fetchAll() as $o) {
            $this->db->prepare(
                'UPDATE report_responses SET Status = :s, Updated_At = :t WHERE Response_ID = :r'
            )->execute([':s' => self::CANCELLED, ':t' => gmdate('Y-m-d H:i:s'), ':r' => (int)$o['Response_ID']]);
            $this->notify->push((int)$o['Responder_ID'], 'response', 'notify.response_cancelled',
                [], 'reports/view', ['id' => (int)$resp['Report_ID']]);
        }

        // And both participants learn that the match is made.
        $report = $this->report((int)$resp['Report_ID']);
        if ($report !== null) {
            foreach ([(int)$resp['Responder_ID'], (int)$report['User_ID']] as $uid) {
                $this->notify->push($uid, 'response', 'notify.response_verified',
                    ['item' => (string)$report['Title']], 'chat', ['match_id' => $matchId]);
            }
        }
        $this->log?->write(null, 'RESPONSE_VERIFIED', 'Response', $responseId);
    }

    // =====================================================================
    //  Dismissing, cancelling, reporting abuse
    // =====================================================================

    /** The report owner decides a response is not worth pursuing. */
    public function dismiss(int $responseId, array $owner): array
    {
        $resp = $this->byId($responseId);
        if ($resp === null) {
            return ['ok' => false, 'error' => t('respond.err.not_found')];
        }
        $report = $this->report((int)$resp['Report_ID']);
        if ($report === null || (int)$report['User_ID'] !== (int)$owner['User_ID']) {
            return ['ok' => false, 'error' => t('respond.err.not_yours')];
        }
        if (!in_array((string)$resp['Status'], self::OPEN_STATES, true)) {
            return ['ok' => false, 'error' => t('respond.err.response_closed')];
        }
        $this->db->prepare(
            'UPDATE report_responses SET Status = :s, Updated_At = :t WHERE Response_ID = :r'
        )->execute([':s' => self::DISMISSED, ':t' => gmdate('Y-m-d H:i:s'), ':r' => $responseId]);
        $this->log?->write((int)$owner['User_ID'], 'RESPONSE_DISMISSED', 'Response', $responseId);
        // The responder is told, without being told why — a reason would often be an
        // opinion about them rather than about the item.
        $this->notify->push((int)$resp['Responder_ID'], 'response', 'notify.response_dismissed',
            ['item' => (string)$report['Title']], 'reports/view', ['id' => (int)$report['Report_ID']]);
        return ['ok' => true, 'error' => null];
    }

    /** The responder withdraws their own response. */
    public function cancel(int $responseId, array $responder): array
    {
        $resp = $this->byId($responseId);
        if ($resp === null || (int)$resp['Responder_ID'] !== (int)$responder['User_ID']) {
            return ['ok' => false, 'error' => t('respond.err.not_yours')];
        }
        if (!in_array((string)$resp['Status'], self::OPEN_STATES, true)) {
            return ['ok' => false, 'error' => t('respond.err.response_closed')];
        }
        $this->db->prepare(
            'UPDATE report_responses SET Status = :s, Updated_At = :t WHERE Response_ID = :r'
        )->execute([':s' => self::CANCELLED, ':t' => gmdate('Y-m-d H:i:s'), ':r' => $responseId]);
        return ['ok' => true, 'error' => null];
    }

    /**
     * Report a response or a chat message as suspicious.
     *
     * It goes to the administrator's queue. The reporter does not have to justify
     * themselves to the other party, and the other party is not told — being told you
     * have been reported is itself a way of pressuring someone.
     */
    public function reportAbuse(array $reporter, ?int $responseId, ?int $messageId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            return ['ok' => false, 'error' => t('abuse.err.reason')];
        }
        if ($responseId === null && $messageId === null) {
            return ['ok' => false, 'error' => t('abuse.err.subject')];
        }
        // Only somebody involved may report it: the report owner, the responder, or a
        // participant of the conversation. Otherwise the form becomes a way to find out
        // whether a given id exists.
        if (!$this->mayReport($reporter, $responseId, $messageId)) {
            return ['ok' => false, 'error' => t('abuse.err.not_allowed')];
        }
        $dup = $this->db->prepare(
            'SELECT COUNT(*) FROM abuse_reports
              WHERE Reporter_ID = :u AND Status = \'Open\'
                AND ((Response_ID IS NOT NULL AND Response_ID = :r) OR (Message_ID IS NOT NULL AND Message_ID = :m))'
        );
        $dup->execute([':u' => (int)$reporter['User_ID'], ':r' => $responseId, ':m' => $messageId]);
        if ((int)$dup->fetchColumn() > 0) {
            return ['ok' => false, 'error' => t('abuse.err.duplicate')];
        }
        $this->db->prepare(
            'INSERT INTO abuse_reports (Reporter_ID, Response_ID, Message_ID, Reason) VALUES (:u, :r, :m, :x)'
        )->execute([
            ':u' => (int)$reporter['User_ID'], ':r' => $responseId, ':m' => $messageId,
            ':x' => mb_substr($reason, 0, 1000),
        ]);
        $this->log?->write((int)$reporter['User_ID'], 'ABUSE_REPORTED',
            $responseId !== null ? 'Response' : 'Message', $responseId ?? $messageId);
        return ['ok' => true, 'error' => null];
    }

    private function mayReport(array $user, ?int $responseId, ?int $messageId): bool
    {
        $uid = (int)$user['User_ID'];
        if (($user['Role'] ?? '') === 'Admin') {
            return true;
        }
        if ($responseId !== null) {
            $s = $this->db->prepare(
                'SELECT 1 FROM report_responses rr JOIN reports r ON r.Report_ID = rr.Report_ID
                  WHERE rr.Response_ID = :x AND (rr.Responder_ID = :u1 OR r.User_ID = :u2)'
            );
            $s->execute([':x' => $responseId, ':u1' => $uid, ':u2' => $uid]);
            return (bool)$s->fetchColumn();
        }
        $s = $this->db->prepare(
            'SELECT 1 FROM messages m
               JOIN conversations c ON c.Conversation_ID = m.Conversation_ID
               JOIN matches_ mt ON mt.Match_ID = c.Match_ID
               JOIN reports r ON r.Report_ID = mt.Found_Report_ID
              WHERE m.Message_ID = :x AND (mt.Claimant_ID = :u1 OR r.User_ID = :u2)'
        );
        $s->execute([':x' => $messageId, ':u1' => $uid, ':u2' => $uid]);
        return (bool)$s->fetchColumn();
    }

    // =====================================================================
    //  Small helpers
    // =====================================================================

    private function locationExists(int $locationId): bool
    {
        $s = $this->db->prepare('SELECT 1 FROM locations WHERE Location_ID = :l');
        $s->execute([':l' => $locationId]);
        return (bool)$s->fetchColumn();
    }

    private function report(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM reports WHERE Report_ID = :r');
        $s->execute([':r' => $id]);
        return $s->fetch() ?: null;
    }

    /** An ISO date, or null. Anything else is discarded rather than stored half-parsed. */
    private function validDate(string $v): ?string
    {
        $v = trim($v);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));
        return checkdate($m, $d, $y) ? $v : null;
    }

    /** The Found reports this user could attach to a Found_It response. */
    public function eligibleFoundReports(int $userId): array
    {
        $s = $this->db->prepare(
            "SELECT r.Report_ID, r.Title
               FROM reports r
              WHERE r.User_ID = :u AND r.Report_Type = 'Found' AND r.Status IN ('Active','Matched')
                AND EXISTS (SELECT 1 FROM found_item_security f WHERE f.Report_ID = r.Report_ID)
              ORDER BY r.Created_At DESC"
        );
        $s->execute([':u' => $userId]);
        return $s->fetchAll();
    }

    /** The Lost reports this user could attach to a Mine response. */
    public function eligibleLostReports(int $userId): array
    {
        $s = $this->db->prepare(
            "SELECT Report_ID, Title FROM reports
              WHERE User_ID = :u AND Report_Type = 'Lost' AND Status IN ('Active','Matched')
              ORDER BY Created_At DESC"
        );
        $s->execute([':u' => $userId]);
        return $s->fetchAll();
    }
}
