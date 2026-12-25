<?php
/**
 * Blind ownership matching (FR-11, FR-12) and the claim lifecycle.
 *
 * A claim ("match") is a claimant (user) against a FOUND report, optionally linked
 * to the claimant's own LOST report. A rejected claim ends only that attempt and
 * leaves the found report Active for other claimants. A verified claim enables one
 * private conversation. At most one Verified claim may exist per found item.
 *
 * The comparison itself — is this answer evidence of ownership? — lives in ClueMatcher.
 * This class owns everything around it: who may claim, how many attempts they get, what
 * the listing already shows in public, and what happens when a claim is verified. It
 * asks ClueMatcher one yes/no question and never learns, stores, logs or returns why.
 */
declare(strict_types=1);

require_once __DIR__ . '/ClueMatcher.php';

final class MatchingService
{
    /**
     * An answer is never read past this many characters: the width of the stored clue
     * (found_item_security.Secret_Clue). ClueMatcher applies the same limit on its side.
     */
    public const ANSWER_MAX = 255;

    /**
     * The most public text one comparison reads. NOTHING A LISTING SHOWS IS EVER CUT: text
     * that is on the page but was left out of the comparison would count as private
     * knowledge, and anybody who copied it would be verified. So the limit works the other
     * way round: new descriptions are held to DESCRIPTION_MAX at the door, every field is
     * read whole, and a listing that still shows more than this (a row older than the
     * limit, or a report offered to a great many posts) is not compared at all. It is
     * closed to online claims and no clue can be recorded against it.
     *
     * Measured: 20,000 characters cost 0.06 to 0.5 s per comparison; ordinary listings are
     * a few hundred characters.
     */
    public const PUBLIC_TEXT_MAX = 20000;
    /** Longest description the report form accepts (the form's maxlength is the same number). */
    public const DESCRIPTION_MAX = 2000;

    public function __construct(
        private PDO $db,
        private ?ActivityLog $log = null,
        private ?CustodyService $custody = null,
        private ?NotificationService $notify = null
    ) {}

    // ---- pure helpers (unit-tested directly) -------------------------------

    /**
     * Lower-case, strip punctuation, collapse whitespace.
     *
     * Used with keywords() by the report form to judge whether a clue is long enough to
     * be worth recording, and whether the public hint repeats it. It is NOT the reading
     * the ownership comparison uses — that is ClueMatcher's, which also folds Arabic
     * spelling, digits, units and languages.
     */
    public static function normalize(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s; // drop punctuation
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;              // collapse spaces
        return trim($s);
    }

    /**
     * Common English filler words ignored when matching, so natural phrasing still
     * matches. Short grammatical words are listed explicitly because the length filter
     * no longer discards them: a one- or two-character token is often the most
     * discriminating part of a clue (a size "M", initials "NG", a house number).
     */
    private const STOPWORDS = [
        // long fillers
        'the','and','with','for','has','have','had','was','were','are','this','that',
        'its','from','into','out','near','over','under','onto','off','per','via','our',
        'you','your','which','while','when','where','their','there','about','think',
        'maybe','please','item','thing','stuff','something','anything','mine','believe',
        // short grammatical words (1-2 characters)
        'a','an','as','at','be','by','do','if','in','is','it','me','my','no','of','on',
        'or','so','to','up','us','we',
    ];

    /**
     * Significant keywords of a normalised string: every token that is not a filler word.
     *
     * Short tokens are deliberately KEPT. Dropping tokens shorter than three characters
     * made a wrong but well-formed answer verify: for the clue "silver bracelet engraved
     * with initials ng", the answer "... initials ab" was accepted because "ng" and "ab"
     * were both discarded before comparison.
     */
    public static function keywords(string $normalized): array
    {
        $stop = array_flip(self::STOPWORDS);
        return array_values(array_filter(
            explode(' ', $normalized),
            static fn($w) => $w !== '' && !isset($stop[$w])
        ));
    }

    /**
     * How many descriptive details an answer may add beyond what the clue records.
     * A genuine owner describes the item in their own words and adds a handful of extra
     * details; a guesser lists every plausible word they can think of. The allowance is
     * proportional to the clue, with a small floor so short clues stay usable.
     */
    public static function noiseAllowance(int $clueDetailCount): int
    {
        return ClueMatcher::noiseAllowance($clueDetailCount);
    }

    /**
     * The blind-match rule: does the answer show knowledge of the item that the public
     * listing does not give away?
     *
     * An owner may answer naturally — in Arabic, English or both, in any order, with a
     * typing slip, leaving some details out. What is required is enough of the PRIVATE
     * part of the clue, weighted towards its distinctive details, and nothing that
     * contradicts it. The rule is ClueMatcher's; its header explains it step by step.
     *
     * The earlier rule required every significant word of the clue to be repeated in the
     * same language and spelling, which refused real owners ("iphon 15 max red" for
     * "apple iphone 15 pro max 256G RED") while testing nothing about the item itself.
     * What that rule did protect is kept: a long list of guesses still fails, public
     * information still proves nothing, and wrong initials or a wrong size still refuse.
     *
     * @param string $publicText what the listing already shows (title, description, hint,
     *                           category, location). Nothing in it counts as evidence.
     * @return bool only ever yes or no. A comparison that cannot be completed is a no.
     */
    public static function clueMatches(string $answer, string $storedClue, string $publicText = ''): bool
    {
        try {
            return ClueMatcher::matches($answer, $storedClue, $publicText);
        } catch (\Throwable $e) {
            self::noteFault($e);
            return false;
        }
    }

    /**
     * Does a clue say anything the listing does not already show?
     *
     * A clue that only repeats the public text can never be answered, because repeating
     * public text proves nothing — so the forms that record a clue ask this first.
     */
    public static function clueAddsPrivateDetail(string $clue, string $publicText): bool
    {
        if (!self::publicTextFits($publicText)) {
            return false;   // more public text than is ever compared: nothing can be private against it
        }
        try {
            return ClueMatcher::privateWeight($clue, $publicText) > 0.0;
        } catch (\Throwable $e) {
            self::noteFault($e);
            return true;    // never block a report because the check itself failed
        }
    }

    /** Is this public text short enough to be compared? listingText() never returns more than one character over. */
    public static function publicTextFits(string $publicText): bool
    {
        return mb_strlen($publicText) <= self::PUBLIC_TEXT_MAX;
    }

    /**
     * Tell the operator that a comparison could not be made — and nothing else.
     *
     * A comparison that throws is answered as "no" (above), which the person sees as an
     * ordinary wrong answer. Without a trace nobody would ever learn that the rule itself
     * was failing. Only the kind of fault and where it was raised are written: an
     * exception's message can quote its arguments, and here the arguments are a private
     * clue and somebody's answer.
     */
    private static function noteFault(\Throwable $e): void
    {
        error_log('Ownership comparison failed: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    }

    /**
     * What is wrong with a clue somebody is about to record, as translation keys in the
     * order the form shows them. An empty list means the clue may be recorded.
     *
     * ONE method for every form that records a clue. The report form used to carry these
     * rules inline and the "I found it" form had only the last of them, so a one-word clue
     * ("red") that the first form refuses was accepted by the second — and a stranger who
     * guessed the word was verified.
     *
     * @param string $publicText what the listing will show, from listingText()
     * @return list<string>
     */
    public static function clueProblems(string $clue, string $hint, string $publicText): array
    {
        $clue = trim($clue);
        if ($clue === '') {
            return ['val.clue_required'];
        }
        $problems = [];
        // The clue must carry enough detail to be a real ownership test. A one-word clue is
        // guessable whatever the matching rule does, so at least two significant words are
        // required (keywords() ignores fillers).
        $clueWords = self::keywords(self::normalize($clue));
        if (count($clueWords) < 2) {
            $problems[] = 'val.clue_too_weak';
        }
        // The public hint must not give the clue away.
        if (trim($hint) !== '') {
            $shared = array_intersect($clueWords, self::keywords(self::normalize($hint)));
            if (count($clueWords) > 0 && count($shared) >= max(1, (int)ceil(count($clueWords) / 2))) {
                $problems[] = 'val.hint_reveals_clue';
            }
        }
        // The clue must say something the listing does not already show. Whatever is public
        // is not evidence of ownership — in any language or spelling — so a clue made only
        // of that could never be answered, and the item could never be claimed.
        if (!self::clueAddsPrivateDetail($clue, $publicText)) {
            $problems[] = 'val.clue_not_private';
        }
        return $problems;
    }

    /**
     * An ownership answer as every route hands it to verifyOwnership(): broken bytes
     * replaced, the invisible characters at either end removed, and cut to ANSWER_MAX.
     *
     * '' means nothing was typed, and that is decided here, once, for all three routes: a
     * blank answer is turned away before it becomes a claim or costs an attempt. PHP's
     * trim() knows only ASCII — a non-breaking, zero-width or ideographic space was
     * "something" to it, went on to be compared, and cost one of the five attempts.
     */
    public static function cleanAnswer(string $raw): string
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_scrub($raw, 'UTF-8');
        }
        // Whitespace, every Unicode separator, control and format characters (zero-width
        // spaces and joiners, direction marks, the byte-order mark) and the few letters
        // that are drawn as nothing at all.
        $blank = '[\s\p{Z}\p{Cc}\p{Cf}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+';
        $text = preg_replace('/^' . $blank . '|' . $blank . '$/u', '', $raw);
        return mb_substr((string)$text, 0, self::ANSWER_MAX);
    }

    // ---- claim lifecycle ---------------------------------------------------

    /**
     * Start (or fetch the existing) claim by $claimantId against found report $foundReportId.
     * @throws RuntimeException on invalid target or self-claim.
     * @return array the match row.
     */
    public function startClaim(int $foundReportId, int $claimantId, ?int $lostReportId = null): array
    {
        $report = $this->fetchReport($foundReportId);
        if (!$report || $report['Report_Type'] !== 'Found') {
            throw new RuntimeException(t('val.not_found_report'));
        }
        if ((int)$report['User_ID'] === $claimantId) {
            throw new RuntimeException(t('val.self_claim'));
        }
        if (!in_array($report['Status'], ['Active', 'Matched'], true)) {
            throw new RuntimeException(t('val.report_closed_to_claims'));
        }
        if ($lostReportId !== null) {
            $lost = $this->fetchReport($lostReportId);
            if (!$lost || (int)$lost['User_ID'] !== $claimantId || $lost['Report_Type'] !== 'Lost') {
                throw new RuntimeException(t('val.lost_report_invalid'));
            }
        }

        $existing = $this->fetchClaim($foundReportId, $claimantId);
        if ($existing) {
            return $existing;
        }
        $stmt = $this->db->prepare(
            'INSERT INTO matches_ (Found_Report_ID, Claimant_ID, Lost_Report_ID, Status, Attempt_Count)
             VALUES (:f, :c, :l, \'Pending\', 0)'
        );
        try {
            $stmt->execute([':f' => $foundReportId, ':c' => $claimantId, ':l' => $lostReportId]);
        } catch (PDOException $e) {
            // Two requests from the same person arrived together and the other one created
            // the claim first: there is one claim per person and report, so use that one.
            // A PDOException IS a RuntimeException, and the callers show a RuntimeException's
            // message to the user — so a driver message must never leave this method.
            $existing = $this->fetchClaim($foundReportId, $claimantId);
            if ($existing) {
                return $existing;
            }
            throw new RuntimeException(t('claim.unable'));
        }
        $this->log?->write($claimantId, 'CLAIM_STARTED', 'Report', $foundReportId);
        return $this->fetchClaim($foundReportId, $claimantId);
    }

    /**
     * Verify an ownership answer for a pending claim.
     *
     * THE ATTEMPT LIMIT IS TAKEN BEFORE THE ANSWER IS READ. Each call first reserves one of
     * the claim's attempts with a single conditional UPDATE, and only a call that got one
     * goes on to compare anything. The earlier code read the counter, compared, and wrote
     * back "what I read, plus one": requests that overlapped all read the same number, so
     * a burst of guesses from several sessions cost one attempt between them — on a server
     * that runs requests in parallel, more than MAX_CLAIM_ATTEMPTS answers were compared.
     * Now the database counts, and the sixth answer is never compared at all.
     *
     * A correct answer gives its reservation back, so Attempt_Count stays what it has
     * always meant: the number of wrong answers.
     *
     * AN ITEM THAT IS NO LONGER AVAILABLE IS SETTLED BEFORE THE ANSWER IS READ, TOO. Once
     * somebody else has proved the item is theirs, or the report has been closed, no answer
     * is compared at all. This used to be found out only after a successful comparison, so a
     * late claimant was told "another claimant was verified first" for a right answer and
     * "that does not match" for a wrong one — the wording told the two apart, and up to five
     * answers could be tested against the clue of an item that was already matched.
     *
     * @return array{result:string,attempts_left:int,match_id:int}
     *   result ∈ {verified, rejected, incorrect, locked, competing, closed}
     */
    public function verifyOwnership(int $matchId, string $answer): array
    {
        $max = max(1, cfg_int('MAX_CLAIM_ATTEMPTS', 5));
        $match = $this->fetchClaimById($matchId);
        if (!$match) {
            throw new RuntimeException(t('val.claim_not_found'));
        }
        if ($match['Status'] === 'Verified') {
            return ['result' => 'verified', 'attempts_left' => 0, 'match_id' => $matchId];
        }
        if (in_array($match['Status'], ['Rejected', 'Cancelled'], true)) {
            return ['result' => 'locked', 'attempts_left' => 0, 'match_id' => $matchId];
        }

        $foundReportId = (int)$match['Found_Report_ID'];
        $clue = $this->fetchSecretClue($foundReportId);
        if ($clue === null) {
            return ['result' => 'closed', 'attempts_left' => 0, 'match_id' => $matchId];
        }

        // Another claimant already holds the verified claim: this one is settled as
        // Cancelled — the same outcome whatever was typed, and no attempt is spent on it.
        if ($this->verifiedByAnother($foundReportId, $matchId)) {
            $settle = $this->db->prepare(
                'UPDATE matches_ SET Status = \'Cancelled\' WHERE Match_ID = :id AND Status = \'Pending\''
            );
            $settle->execute([':id' => $matchId]);
            if ($settle->rowCount() === 1) {
                $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_CANCELLED', 'Match', $matchId, 'another claimant verified first');
            }
            return ['result' => 'competing', 'attempts_left' => 0, 'match_id' => $matchId];
        }
        // The report was completed or withdrawn after this claim was started.
        $report = $this->fetchReport($foundReportId);
        if (!$report || !in_array((string)$report['Status'], ['Active', 'Matched'], true)) {
            return ['result' => 'closed', 'attempts_left' => 0, 'match_id' => $matchId];
        }

        // What the listing shows, read before anything is counted. A listing that shows more
        // than can be compared is closed to online claims: cutting it would turn the part
        // left out into "private" knowledge.
        $public = $this->publicText($foundReportId);
        if (!self::publicTextFits($public)) {
            return ['result' => 'closed', 'attempts_left' => 0, 'match_id' => $matchId];
        }

        // Reserve this attempt. One statement, so it is atomic on SQLite and on MySQL alike.
        $take = $this->db->prepare(
            'UPDATE matches_ SET Attempt_Count = Attempt_Count + 1
              WHERE Match_ID = :id AND Status = \'Pending\' AND Attempt_Count < :max'
        );
        $take->execute([':id' => $matchId, ':max' => $max]);
        if ($take->rowCount() !== 1) {
            // Every attempt is already spoken for (or the claim was closed a moment ago).
            return ['result' => 'locked', 'attempts_left' => 0, 'match_id' => $matchId];
        }

        // Compared against the clue with the listing's own public text set aside: what
        // anybody can read on the report is not evidence of owning the item.
        if (self::clueMatches($answer, $clue, $public)) {
            $this->markVerified($match);
            $status = (string)($this->fetchClaimById($matchId)['Status'] ?? '');
            if ($status === 'Verified') {
                $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_VERIFIED', 'Match', $matchId);
                return ['result' => 'verified', 'attempts_left' => 0, 'match_id' => $matchId];
            }
            if ($status === 'Rejected') {
                // closed by the attempt limit while this answer was being checked
                return ['result' => 'locked', 'attempts_left' => 0, 'match_id' => $matchId];
            }
            return ['result' => 'competing', 'attempts_left' => 0, 'match_id' => $matchId];
        }

        // Incorrect. The attempt is already counted; close the claim once the limit is reached.
        $used = (int)($this->fetchClaimById($matchId)['Attempt_Count'] ?? $max);
        if ($used >= $max) {
            $close = $this->db->prepare(
                'UPDATE matches_ SET Status = \'Rejected\' WHERE Match_ID = :id AND Status = \'Pending\''
            );
            $close->execute([':id' => $matchId]);
            // Every counted wrong answer leaves one row in the log; the one that closed the
            // claim says so. (Answers checked at the same moment can all find the limit reached.)
            if ($close->rowCount() === 1) {
                $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_REJECTED', 'Match', $matchId, 'attempts exhausted');
            } else {
                $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_ATTEMPT_FAILED', 'Match', $matchId);
            }
            return ['result' => 'rejected', 'attempts_left' => 0, 'match_id' => $matchId];
        }
        $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_ATTEMPT_FAILED', 'Match', $matchId);
        return ['result' => 'incorrect', 'attempts_left' => $max - $used, 'match_id' => $matchId];
    }

    /**
     * Transactional transition to Verified: creates the conversation and marks reports Matched.
     *
     * Only a claim that is still Pending can become Verified, and whichever way this ends
     * the attempt verifyOwnership() reserved for the answer is handed back — the answer
     * was right, so it is not one of the wrong ones Attempt_Count counts.
     */
    private function markVerified(array $match): void
    {
        $matchId = (int)$match['Match_ID'];
        $giveBack = 'Attempt_Count = CASE WHEN Attempt_Count > 0 THEN Attempt_Count - 1 ELSE 0 END';
        Database::beginWrite($this->db);
        try {
            // guard: no other Verified claim already exists for this found item
            $g = $this->db->prepare(
                'SELECT COUNT(*) FROM matches_ WHERE Found_Report_ID = :f AND Status = \'Verified\' AND Match_ID <> :id'
            );
            $g->execute([':f' => (int)$match['Found_Report_ID'], ':id' => $matchId]);
            if ((int)$g->fetchColumn() > 0) {
                // Another claimant was verified first. Close this claim as Cancelled so the
                // losing claimant sees a settled outcome instead of a permanently Pending
                // claim, and so 'Cancelled' is a reachable state as Table 5.2 documents.
                $this->db->prepare('UPDATE matches_ SET Status = \'Cancelled\', ' . $giveBack
                                 . ' WHERE Match_ID = :id AND Status = \'Pending\'')
                         ->execute([':id' => $matchId]);
                Database::commitWrite($this->db);
                $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_CANCELLED', 'Match', $matchId, 'another claimant verified first');
                return;
            }
            $verify = $this->db->prepare(
                'UPDATE matches_ SET Status = \'Verified\', Verified_At = ' . $this->nowExpr() . ', ' . $giveBack
                . ' WHERE Match_ID = :id AND Status = \'Pending\''
            );
            $verify->execute([':id' => $matchId]);
            if ($verify->rowCount() !== 1) {
                // No longer Pending: the attempt limit closed this claim while the answer was
                // being checked. A closed claim stays closed.
                Database::rollBackWrite($this->db);
                return;
            }

            // one conversation per match
            $this->db->prepare('INSERT INTO conversations (Match_ID) VALUES (:m)')
                     ->execute([':m' => $matchId]);

            // mark the found report (and any linked lost report) as Matched
            $this->db->prepare('UPDATE reports SET Status = \'Matched\' WHERE Report_ID = :r AND Status = \'Active\'')
                     ->execute([':r' => (int)$match['Found_Report_ID']]);
            $ownerId = (int)$this->fetchReport((int)$match['Found_Report_ID'])['User_ID'];
            if ($match['Lost_Report_ID'] !== null) {
                $this->db->prepare('UPDATE reports SET Status = \'Matched\' WHERE Report_ID = :r AND Status = \'Active\'')
                         ->execute([':r' => (int)$match['Lost_Report_ID']]);
            }
            // The ownership rule above is unchanged. What follows does not decide
            // anything about ownership — it opens the physical-custody case that the
            // supervised handover needs, inside this same transaction so that a verified
            // claim and its case come into being together or not at all. A claim left
            // without a case would be invisible to Campus Security and could never be
            // returned.
            // Built here if the caller did not supply one, for the same reason
            // HandoverService does it: an optional dependency that silently disables a
            // required step is not optional, it is a bug waiting for a caller to forget.
            // A verified claim with no custody case is invisible to Campus Security and
            // can never be returned, so the case is not optional either.
            $this->custody ??= new CustodyService($this->db, $this->log, $this->notify);
            $this->notify ??= new NotificationService($this->db);
            $ref = $this->custody->openCase($matchId, (string)($match['Created_At'] ?? ''));
            if ($ref !== null) {
                $office = security_office_name();
                // Step 3 of the workflow: each side is told what to do next, and neither
                // instruction is "meet the other student".
                $this->notify->push((int)$ownerId, 'custody', 'notify.deposit_required',
                    ['ref' => $ref, 'office' => $office], 'handover', ['match_id' => $matchId]);
                $this->notify->push((int)$match['Claimant_ID'], 'custody', 'notify.await_deposit',
                    ['ref' => $ref, 'office' => $office], 'handover', ['match_id' => $matchId]);
            }
            Database::commitWrite($this->db);
        } catch (PDOException $e) {
            Database::rollBackWrite($this->db);
            // A unique-constraint violation means another claim was verified first; the
            // caller re-reads the row and reports 'competing'. Anything else is recorded
            // so a genuine database fault is not mistaken for a competing claim.
            if (!str_contains($e->getMessage(), 'UNIQUE') && !str_contains($e->getMessage(), 'Duplicate entry')) {
                $this->log?->write((int)$match['Claimant_ID'], 'CLAIM_VERIFY_ERROR', 'Match', $matchId, 'database error');
            }
            // Nothing was verified and nothing was wrong with the answer: the attempt is not spent.
            try {
                $this->db->prepare('UPDATE matches_ SET ' . $giveBack . ' WHERE Match_ID = :id AND Status = \'Pending\'')
                         ->execute([':id' => $matchId]);
            } catch (PDOException) {
                // the count stays one high; that errs on the side of the limit
            }
        }
    }

    // ---- small queries -----------------------------------------------------

    private function nowExpr(): string
    {
        return Database::isMysql($this->db) ? 'NOW()' : "datetime('now')";
    }
    private function fetchReport(int $id): ?array
    {
        $s = $this->db->prepare('SELECT * FROM reports WHERE Report_ID = :id');
        $s->execute([':id' => $id]);
        return $s->fetch() ?: null;
    }
    private function fetchClaim(int $foundReportId, int $claimantId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM matches_ WHERE Found_Report_ID = :f AND Claimant_ID = :c');
        $s->execute([':f' => $foundReportId, ':c' => $claimantId]);
        return $s->fetch() ?: null;
    }
    private function fetchClaimById(int $matchId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM matches_ WHERE Match_ID = :id');
        $s->execute([':id' => $matchId]);
        return $s->fetch() ?: null;
    }
    /** Does a claim other than this one already hold the verified place on the found report? */
    private function verifiedByAnother(int $foundReportId, int $matchId): bool
    {
        $s = $this->db->prepare(
            'SELECT COUNT(*) FROM matches_ WHERE Found_Report_ID = :f AND Status = \'Verified\' AND Match_ID <> :id'
        );
        $s->execute([':f' => $foundReportId, ':id' => $matchId]);
        return (int)$s->fetchColumn() > 0;
    }
    private function fetchSecretClue(int $foundReportId): ?string
    {
        $s = $this->db->prepare('SELECT Secret_Clue FROM found_item_security WHERE Report_ID = :r');
        $s->execute([':r' => $foundReportId]);
        $v = $s->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    /**
     * Everything a found report shows in public, as one text: its title and description,
     * the finder's hint, its category and location in both languages — and the same of
     * every Lost post it was offered as the answer to.
     *
     * @param list<int> $alsoAnswering Lost posts it is about to be offered to as well
     */
    private function publicText(int $foundReportId, array $alsoAnswering = []): string
    {
        $s = $this->db->prepare(
            'SELECT r.Title, r.Description, r.Category_ID, r.Location_ID, f.Clue_Prompt
               FROM reports r LEFT JOIN found_item_security f ON f.Report_ID = r.Report_ID
              WHERE r.Report_ID = :r'
        );
        $s->execute([':r' => $foundReportId]);
        $row = $s->fetch();
        if (!$row) {
            return '';
        }
        return $this->listingText((string)$row['Title'], (string)$row['Description'],
            (string)($row['Clue_Prompt'] ?? ''), (int)$row['Category_ID'], (int)$row['Location_ID'],
            array_merge($this->answeredLostReports($foundReportId), $alsoAnswering));
    }

    /**
     * The Lost posts a found report was offered as the answer to ("I may have found it"),
     * oldest first. This one read is all this class knows about responses.
     *
     * @return list<int>
     */
    private function answeredLostReports(int $foundReportId): array
    {
        $s = $this->db->prepare(
            "SELECT DISTINCT Report_ID FROM report_responses
              WHERE Kind = 'Found_It' AND Linked_Report_ID = :f
              ORDER BY Report_ID"
        );
        $s->execute([':f' => $foundReportId]);
        return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Would the clue already recorded on a found report still say something private if
     * the report were also offered as the answer to this Lost post?
     *
     * Offering it makes the post's text public for the item, so a clue that only repeats
     * the post would stop being answerable by anybody — the finder is told to record a
     * new detail instead. Asked here because only this class reads a clue.
     */
    public function clueStaysPrivateWhenAnswering(int $foundReportId, int $lostReportId): bool
    {
        $clue = $this->fetchSecretClue($foundReportId);
        return $clue !== null
            && self::clueAddsPrivateDetail($clue, $this->publicText($foundReportId, [$lostReportId]));
    }

    /**
     * The public text of a listing, from its parts — THE one place it is put together.
     * The forms call this before the report exists and publicText() calls it for every
     * answer, so what a new clue is checked against is exactly what a later answer will be
     * compared with.
     *
     * A found report filed in answer to somebody's Lost post is read next to that post: its
     * generated title quotes it, and the two are linked on screen. Whatever the post says is
     * therefore public for the item as well. It used to be left out, both here and at
     * verification — so a finder could record a clue made of the post's own words, and
     * anybody who read the post was verified as the owner.
     *
     * @param list<int> $answeredLostIds the Lost posts this listing answers, if any
     */
    public function listingText(string $title, string $description, string $hint, int $categoryId, int $locationId,
                                array $answeredLostIds = []): string
    {
        $text = '';
        // One sentence per field, so a phrase can never run on from one field into the next.
        // No field is shortened. Once the text is over the limit it stops growing, one
        // character past it — which publicTextFits() reads as "too much to compare".
        $add = static function (array $fields) use (&$text): void {
            foreach ($fields as $field) {
                $field = trim((string)$field);
                if ($field === '' || mb_strlen($text) > self::PUBLIC_TEXT_MAX) {
                    continue;
                }
                $text = mb_substr($text . ($text === '' ? '' : ' . ') . $field, 0, self::PUBLIC_TEXT_MAX + 1);
            }
        };
        $add([$title, $description, $hint]);
        $add($this->referenceNames($categoryId, $locationId));

        $post = $this->db->prepare(
            "SELECT Title, Description, Category_ID, Location_ID FROM reports
              WHERE Report_ID = :r AND Report_Type = 'Lost'"
        );
        foreach (array_unique(array_map('intval', $answeredLostIds)) as $lostId) {
            if (mb_strlen($text) > self::PUBLIC_TEXT_MAX) {
                break;
            }
            $post->execute([':r' => $lostId]);
            $lost = $post->fetch();
            if (!$lost) {
                continue;
            }
            $add([(string)$lost['Title'], (string)$lost['Description']]);
            // its category and place too, unless they are the listing's own and already there
            $add($this->referenceNames(
                (int)$lost['Category_ID'] === $categoryId ? 0 : (int)$lost['Category_ID'],
                (int)$lost['Location_ID'] === $locationId ? 0 : (int)$lost['Location_ID']
            ));
        }
        return $text;
    }

    /** A category's and a location's names, in both languages. An id of 0 adds nothing. */
    private function referenceNames(int $categoryId, int $locationId): array
    {
        $names = [];
        foreach ([
            ['SELECT Name, Name_Ar FROM categories WHERE Category_ID = :id', $categoryId],
            ['SELECT Name, Name_Ar, Campus_Area, Campus_Area_Ar FROM locations WHERE Location_ID = :id', $locationId],
        ] as [$sql, $id]) {
            if ($id <= 0) {
                continue;
            }
            $s = $this->db->prepare($sql);
            $s->execute([':id' => $id]);
            foreach ($s->fetch() ?: [] as $value) {
                $names[] = (string)$value;
            }
        }
        return $names;
    }
}
