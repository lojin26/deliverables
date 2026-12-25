<?php
/**
 * ClueMatcher — the comparison behind blind ownership verification (FR-11, FR-12).
 *
 * A finder records a PRIVATE clue. Somebody who says the item is theirs types an answer.
 * This class decides whether the answer shows knowledge of the item that the public
 * listing does not give away. It returns yes or no. It never tells anybody why.
 *
 * WHAT IT REPLACED, AND WHY
 * -------------------------
 * The earlier rule required every significant word of the clue to appear in the answer,
 * spelled the same way and in the same language. For the clue
 * "apple iphone 15 pro max 256G RED" the real owner who typed "iphon 15 max red" — or
 * anything at all in Arabic — was refused. Demanding the clue back word for word tests
 * memory of the finder's wording, which the owner has never seen, instead of knowledge
 * of the item.
 *
 * HOW AN ANSWER IS JUDGED
 * -----------------------
 *  1. Clue, answer and the listing's public text are read by ONE pipeline (read()):
 *     Unicode folding, Arabic normalisation, Arabic-Indic and Persian digits, units
 *     ("256G", "256 GB", "٢٥٦ جيجا"), multi-word phrases, negation, and the bilingual
 *     lexicon in clue_lexicon.php. Each text becomes a set of FACTS — a colour, a mark,
 *     a model number, a pair of initials — and every fact appears once however often,
 *     and in however many languages, it was typed. A colour, material, side, maker or
 *     motif is also tied to the thing it describes ("brown STRAP", "cat STICKER", "Visa
 *     CARD"), so the same value somewhere else on the item cannot stand in for it, and a
 *     value said of another thing is one more detail and not a contradiction. A number
 *     that belongs to the story of the loss ("at 3 pm", "row 3", "2 days ago") is not a
 *     fact about the item at all.
 *
 *  2. Facts of the clue that the listing already shows (title, description, hint,
 *     category, location) are PUBLIC. They are worth nothing. Only the rest — the
 *     private facts — can be evidence.
 *
 *  3. Answer facts are paired one-to-one with clue facts (pair()): the same concept, the
 *     same exact number, or an ordinary word within one typing slip — one edit (two in a
 *     word of nine letters or more), or a spelling that sounds the same ("dolfin"). A
 *     real word that merely looks like a colour or a brand ("blank", "steal") is never
 *     taken for it. Numbers, codes, sizes, initials and engraved text are never
 *     typo-matched.
 *
 *  4. A CONTRADICTION refuses the answer whatever else it gets right (contradictions()):
 *     another generation, capacity, edition, colour, shade, size, motif or maker than
 *     the one recorded for the same thing; a detail the answer denies, however the denial
 *     is phrased; two values for one attribute, whatever joins them ("red/blue", "13 or
 *     14", "M L", "ab ng"); wrong or missing engraved initials, names or text. Leaving a
 *     detail out is not a contradiction.
 *
 *  5. Otherwise the answer must (evaluate()):
 *       - cover enough of the private clue by WEIGHT, where a distinctive detail (a
 *         motif, a mark, a number) weighs more than a generic word. The share required
 *         rises as the clue gets shorter — see COVERAGE — and for a long clue stops
 *         growing once the confirmed weight is strong in itself — see STRONG_EVIDENCE;
 *       - reach an absolute floor of evidence (EVIDENCE_FLOOR);
 *       - confirm something particular to the item — a motif, a maker, a model, a number,
 *         a name — when it leans on the long-clue allowance or leaves one of only three
 *         details out: a colour, a scratch and a part are what any guess is made of;
 *       - be mostly supported: what it says that the clue does not record may not
 *         outweigh what the clue confirms (MIN_SUPPORT), and misspelling a list of
 *         guesses does not make it cheaper (SLIP_LIST);
 *       - not be a word list: no more unconfirmed descriptive details than confirmed
 *         ones (NOISE_FLOOR).
 *
 * A WORKED EXAMPLE
 * ----------------
 * Listing: "Phone". Private clue: "apple iphone 15 pro max 256G RED".
 *   private facts   iphone 1.0 · generation 15 2.0 · pro 1.0 · max 1.0 · 256 GB 2.0 · red 2.0
 *                   = 9.0 ("apple" is implied by "iphone" and adds nothing)
 *   six distinctive details -> 60% needed -> 5.4
 *   "iphon 15 max red"            iphone (one slip) + 15 + max + red = 6.0 -> 67% -> verified
 *   "ايفون ١٥ برو ماكس احمر"       iphone + 15 + pro + max + red      = 7.0 -> 78% -> verified
 *   "ايفون ١٥"                    iphone + 15                        = 3.0 -> 33% -> refused
 *   "red phone"                   red ("phone" is public)            = 2.0 -> 22% -> refused
 *   "iPhone 14 Pro Max 256GB red" 14 is another generation           -> contradiction
 *   "iPhone 15 Pro Max red blue black white"  three colours the clue does not record
 *                                                                    -> contradiction
 *
 * WHAT IT DELIBERATELY IS NOT
 * ---------------------------
 *  - Not the public search. It reuses the project's text normaliser and its
 *    character-based edit distance, and nothing else from src/search/: the search
 *    dictionary is permissive by design and would let "pro" stand in for "plus".
 *  - Not a service call. Everything here is local, deterministic PHP: no network, no
 *    model, no translation API, no randomness, no clock.
 *  - Not a reporter. evaluate() exists so the rule can be tested and explained; nothing
 *    that handles a request may show, store or log what it returns. MatchingService
 *    uses matches() only, which is a bare boolean.
 */
declare(strict_types=1);

require_once __DIR__ . '/../search/Normalizer.php';

final class ClueMatcher
{
    /** Answers and clues are compared over at most this many characters (the column size). */
    public const MAX_CHARS = 255;

    /**
     * Share of the private clue's weight an answer must cover, by how many DISTINCTIVE
     * private details the clue holds. Shorter clues demand more, and a clue with one or
     * two distinctive details demands all of them: with so little recorded, any omission
     * leaves nothing that tells an owner from a guesser.
     *
     * The figures were fixed against the cases in tests/test_blind_matching.php. For the
     * six-detail clue "apple iphone 15 pro max 256G RED" (weight 9) 0.60 accepts
     * "iphon 15 max red" (6.0) and refuses "iphone 15" (3.0) and "iphone 15 pro max"
     * (5.0): the model name alone, which is the easiest part to guess, is not enough.
     * For "blue leather keychain with a dolphin" (weight 7.0: blue 2.0, leather 1.5,
     * keychain 1.0, dolphin 2.5 — three distinctive details, because the word for the kind
     * of thing is never counted as one) 0.70 refuses "blue keychain" (3.0) and
     * "blue leather keychain" (4.5) and accepts "blue keychain with a dolphin" (5.5).
     */
    public const COVERAGE = [3 => 0.70, 4 => 0.65, 5 => 0.60];

    /** A detail weighing at least this much is distinctive; lighter ones are generic words. */
    public const DISTINCTIVE = 1.0;

    /** Private evidence, in weight, that every verified answer must reach (or the whole clue, if lighter). */
    public const EVIDENCE_FLOOR = 3.0;

    /** Confirmed weight must be at least this share of everything descriptive the answer says. */
    public const MIN_SUPPORT = 0.5;

    /** Unconfirmed descriptive details tolerated: this many, or one per confirmed detail if greater. */
    public const NOISE_FLOOR = 4;

    /**
     * A long clue does not ask for ever more. Once an answer has confirmed this much
     * private weight — four details as heavy as a colour or a mark — it is enough, provided
     * the answer is clean: at least CLEAN_SUPPORT of what it says must be confirmed. The
     * second condition is what keeps this from helping a guesser, who reaches a high
     * total only by listing many things and being wrong about some of them.
     *
     * Pinned by tests (tests/test_blind_matching.php, section 48): against an eleven-detail
     * phone clue (weight 17.5) an answer giving generation, variant, both colours and the
     * wallpaper (8.5, nothing wrong) verifies; "Anker 20000mAh with a panda sticker"
     * against a weight-15.5 clue (7.5) does not.
     */
    public const STRONG_EVIDENCE = 8.0;
    public const CLEAN_SUPPORT = 0.8;

    /**
     * This many unconfirmed words that are each one typing slip from a word the lexicon
     * knows are a guess list in disguise — "starr heartt flowerr catt" — and each then
     * costs what the word it imitates would have cost. One or two are an owner's typos.
     */
    public const SLIP_LIST = 3;

    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** Arabic particles written attached to the next word, longest first. */
    private const AR_PREFIXES = ['وبال', 'وعال', 'ولل', 'وال', 'بال', 'فال', 'كال', 'عال', 'لل', 'ال', 'وب', 'ول', 'و', 'ب', 'ل', 'ف', 'ك'];
    /** Arabic endings that leave the word's meaning unchanged for this purpose. */
    private const AR_SUFFIXES = ['تين', 'ها', 'هم', 'نا', 'ين', 'ان', 'ات', 'ه', 'ي', 'ك', 'و'];
    /** The forms of the article a word is stored without when the lexicon does not know it. */
    private const AR_ARTICLES = ['وبال', 'وعال', 'ولل', 'وال', 'بال', 'فال', 'كال', 'عال', 'لل', 'ال'];

    /**
     * Classes that describe an item. An unconfirmed one counts towards the word-list guard.
     *
     * Sides, places and adjectives are deliberately not here. An owner who says WHERE the
     * sticker is ("on the front left corner") or adds "a small scratch at the back" to a
     * finder's short clue is describing, not guessing; counting each of those words as a
     * detail refused exactly such answers when it was tried (pinned in test group 42).
     * They are paid for by weight instead, and lightly.
     */
    private const DESCRIPTIVE = ['color', 'material', 'design', 'mark', 'shape', 'brand', 'family', 'variant',
                                 'size', 'detail', 'part', 'item', 'topic', 'code', 'ident', 'name'];
    /** A number or code beside one of these is part of a model name ("iPhone 15", "Galaxy A52"). */
    private const MODEL_CONTEXT = ['family', 'brand', 'variant'];
    /** Things that can be counted ("two keys", "3 stickers"). */
    private const COUNTABLE = ['item', 'part', 'mark', 'design', 'detail'];
    /** Words that may stand between a count and its noun ("3 small red stickers"). */
    private const BEFORE_NOUN = ['color', 'adj', 'material', 'shape'];
    /** Attributes an item can have several values of; all other groups allow exactly one. */
    private const MULTI_GROUPS = ['color', 'material', 'topic', 'side', 'depth', 'height'];
    /** Number roles that say nothing about what kind of item it is. */
    private const NOT_DESCRIBING = ['id', 'count', 'label', 'year', 'comp'];
    /** What a colour, a material or a side can belong to: "brown STRAP", "left SLEEVE". */
    private const HEAD_CLASSES = ['item', 'part', 'design'];
    /** What a phrase may hold between an attribute and the thing it describes. */
    private const IN_PHRASE = ['color', 'material', 'adj', 'shape', 'design', 'brand', 'family', 'variant',
                               'size', 'position', 'item', 'part', 'mark', 'detail', 'topic'];
    /**
     * Details that are particular to one item: a motif, a maker, a model, a subject, a size
     * — and every number, code, name and unknown word. The rest (a colour, a scratch, a
     * part, a side) is what any guess is made of.
     */
    private const SPECIFIC = ['design', 'brand', 'family', 'variant', 'topic', 'size'];
    /** Arabic one-letter particles written attached to the next word. */
    private const AR_PARTICLES = ['و', 'ف', 'ب', 'ل', 'ك'];
    /** Put in front of dotted initials while a text is cut into tokens (a private-use character). */
    private const INITIALS_MARK = "\u{E000}";

    /** @var array<string,mixed>|null the compiled lexicon */
    private static ?array $lexicon = null;
    /** @var list<string> inconsistencies found while compiling it */
    private static array $problems = [];

    // =====================================================================
    //  Public surface
    // =====================================================================

    /** Does the answer establish ownership? The only thing request-handling code may ask. */
    public static function matches(string $answer, string $clue, string $publicText = ''): bool
    {
        return self::evaluate($answer, $clue, $publicText)['verified'] === true;
    }

    /**
     * Weight of what a clue says beyond the listing's public text. Zero means the clue
     * only repeats the listing, so nobody could ever be verified against it.
     */
    public static function privateWeight(string $clue, string $publicText = ''): float
    {
        $P = self::read($publicText);
        $C = self::read(self::cap($clue), $P);
        return array_sum(self::privateFacts($C, $P));
    }

    /** Problems in clue_lexicon.php (a term in two concepts, an unknown class …). Empty when sound. */
    public static function lexiconProblems(): array
    {
        self::lexicon();
        return self::$problems;
    }

    /**
     * The full reasoning behind a decision.
     *
     * @internal For tests and for explaining the rule. It names matched and missing
     *           details, so its result must never reach a response, a page, a
     *           notification or a log. tests/test_regressions.php (R14j to R14l) asserts
     *           that no request-handling file calls it, that only MatchingService talks
     *           to this class, and that it asks nothing but yes-or-no questions.
     *
     * @return array{verified:bool, reason:string, coverage:float, required:float, support:float,
     *               private_weight:float, matched_weight:float, unsupported_weight:float,
     *               details:int, matched:array, missing:array, unsupported:array,
     *               public:array, conflicts:array}
     */
    public static function evaluate(string $answer, string $clue, string $publicText = ''): array
    {
        $out = [
            'verified' => false, 'reason' => '', 'coverage' => 0.0, 'required' => 1.0, 'support' => 0.0,
            'private_weight' => 0.0, 'matched_weight' => 0.0, 'unsupported_weight' => 0.0, 'details' => 0,
            'matched' => [], 'missing' => [], 'unsupported' => [], 'public' => [], 'conflicts' => [],
        ];
        $P = self::read($publicText);
        $A = self::read(self::cap($answer), $P);
        $C = self::read(self::cap($clue), $P);

        if ($A['facts'] === []) {
            return ['reason' => 'empty_answer'] + $out;
        }
        if ($C['facts'] === []) {
            // A clue with nothing recognisable in it (filler words only) holds no private
            // detail, so nobody can be verified against it — not even with its own text.
            return ['reason' => 'no_private_detail'] + $out;
        }

        $shown           = self::shownBy($P, $C);       // clue fact => the public fact that reveals it
        [$told, $backs]  = self::pair($A, $C, true);    // clue fact => answer fact, and the reverse
        // answer fact => the public fact that already shows it. Asked this way round on
        // purpose: the listing's "Apple" does not show an answer's "iPhone", and its
        // "ending 7730" does not show the whole number — the answer knows more than that.
        $repeats         = self::shownBy($P, $A);

        // For WEIGHT a clue fact is public as well when it is made only of words that stand
        // on the listing (privateFacts() adds those); $shown itself stays the fact-level map.
        $private = self::privateFacts($C, $P, $shown);
        $out['public'] = array_keys(array_diff_key($C['facts'], $private));
        $out['private_weight'] = $W = array_sum($private);
        if ($private === []) {
            return ['reason' => 'no_private_detail'] + $out;
        }

        // The clue's own text, typed back, is the whole clue: nothing can be missing from it
        // or contradict it, however it is phrased. (Never reached for a clue that only
        // repeats the listing — that one has no private fact and was refused above.)
        if ($C['norm'] !== '' && hash_equals($C['norm'], $A['norm'])) {
            $out['matched'] = $private;
            $out['matched_weight'] = $W;
            $out['coverage'] = $out['support'] = 1.0;
            $out['details'] = count($private);
            return ['verified' => true, 'reason' => 'verified'] + $out;
        }

        // ---- what the answer confirms, and what it adds --------------------------------
        $M = 0.0;
        foreach ($private as $ck => $w) {
            $ak = $told[$ck] ?? null;
            // What the listing shows is never evidence, however the answer came to match it.
            if ($ak !== null && !isset($repeats[$ak]) && self::agree($A['facts'][$ak], $C['facts'][$ck])) {
                $M += $w;
                $out['matched'][$ck] = $w;
            } else {
                $out['missing'][$ck] = $w;
            }
        }
        // "engraved with the initials RK": whoever knows the letters has confirmed the words
        // that announce them, whether or not the answer repeats those words.
        $given = [];        // … also when the letters weigh nothing: "engraved N", found in Building N
        foreach ($C['facts'] as $ck => $c) {
            $ak = $told[$ck] ?? null;
            if (!isset($private[$ck]) && !isset($shown[$ck]) && $ak !== null && !isset($repeats[$ak])
                && self::agree($A['facts'][$ak], $c)) {
                $given[$ck] = true;
            }
        }
        foreach ($out['missing'] as $ck => $w) {
            foreach (array_keys($C['facts'][$ck]['for'] ?? []) as $idKey) {
                if (isset($out['matched'][$idKey]) || isset($given[$idKey])) {
                    $M += $w;
                    $out['matched'][$ck] = $w;
                    unset($out['missing'][$ck]);
                    break;
                }
            }
        }
        $U = 0.0;
        $noise = 0;
        foreach ($A['facts'] as $ak => $a) {
            if (isset($backs[$ak]) || isset($repeats[$ak]) || self::saysAbsent($a) || self::isNeutral($a, $C, $P)) {
                continue;   // confirmed, repeats the listing, denies something unrecorded, or a near value
            }
            if ($a['class'] === 'filler' || ($a['kind'] === 'number' && $a['role'] === 'id' && !empty($a['story']))) {
                continue;   // a word or a telephone number that only counts when it confirms a recorded one
            }
            $U += $a['x'];
            $out['unsupported'][$ak] = $a['x'];
            if (in_array($a['class'], self::DESCRIPTIVE, true)
                || ($a['kind'] === 'number' && !in_array($a['role'], ['year', 'comp'], true))) {
                $noise++;
            }
        }
        // Misspelling a list of guesses must not make it cheaper than spelling it.
        $slips = [];
        foreach ($out['unsupported'] as $ak => $x) {
            $id = self::typoEligible($A['facts'][$ak]) ? self::imitates((string)$A['facts'][$ak]['text']) : null;
            if ($id !== null) {
                $slips[$ak] = self::lexicon()['concept'][$id];
            }
        }
        if (count($slips) >= self::SLIP_LIST) {
            foreach ($slips as $ak => $c) {
                $more = max(0.0, $c['x'] - $out['unsupported'][$ak]);
                $U += $more;
                $out['unsupported'][$ak] += $more;
                if (in_array($c['class'], self::DESCRIPTIVE, true)) {
                    $noise++;
                }
            }
        }
        $out['matched_weight'] = $M;
        $out['unsupported_weight'] = $U;
        $out['coverage'] = $W > 0 ? $M / $W : 0.0;
        $out['support'] = ($M + $U) > 0 ? $M / ($M + $U) : 0.0;

        // ---- contradictions override any score -----------------------------------------
        $out['conflicts'] = self::contradictions($A, $C, $P, $shown, $told, $backs, $repeats);
        if ($out['conflicts'] !== []) {
            return ['reason' => 'contradiction'] + $out;
        }

        // ---- enough of the private clue? -----------------------------------------------
        // The word for the kind of thing ("keychain", "wallet") is evidence, but it is never
        // what makes one keychain different from another, so it does not count as a detail.
        $major = array_filter($private, static fn(float $w, string $ck): bool
            => $w >= self::DISTINCTIVE && $C['facts'][$ck]['class'] !== 'item', ARRAY_FILTER_USE_BOTH);
        if ($major === []) {
            $major = $private;      // a clue made only of generic words: every one of them counts
        }
        $out['details'] = $n = count($major);
        $eps = 1e-9;
        $all = array_diff_key($major, $out['matched']) === [];
        // has the answer confirmed anything particular to this item, or only what any
        // guess is made of — a colour, a scratch, a part?
        $specific = false;
        foreach ($out['matched'] as $ck => $w) {
            $c = $C['facts'][$ck];
            if ($c['kind'] !== 'concept' || in_array($c['class'], self::SPECIFIC, true)) {
                $specific = true;
                break;
            }
        }
        $floor = $M + $eps >= min(self::EVIDENCE_FLOOR, $W);
        if ($n <= 2) {
            $out['required'] = 1.0;
            if (!$all || !$floor) {
                return ['reason' => 'insufficient_evidence'] + $out;
            }
        } else {
            $out['required'] = $need = self::COVERAGE[min($n, 5)];
            // three details, confirmed only by generic ones: all three, or it is a guess
            $enough = $out['coverage'] + $eps >= $need && $floor && ($n > 3 || $specific || $all);
            $strong = $specific && $M + $eps >= self::STRONG_EVIDENCE && $out['support'] + $eps >= self::CLEAN_SUPPORT;
            if (!$enough && $strong) {
                $out['required'] = self::STRONG_EVIDENCE / $W;
            }
            if (!$enough && !$strong) {
                return ['reason' => 'insufficient_evidence'] + $out;
            }
        }

        // ---- a description, not a list of guesses --------------------------------------
        if ($out['support'] + $eps < self::MIN_SUPPORT) {
            return ['reason' => 'mostly_unsupported'] + $out;
        }
        if ($noise > self::noiseAllowance(count($out['matched']))) {
            return ['reason' => 'word_list'] + $out;
        }
        return ['verified' => true, 'reason' => 'verified'] + $out;
    }

    /**
     * How many unconfirmed descriptive details an answer may add before it reads as a word
     * list: as many as it has confirmed, and never fewer than NOISE_FLOOR.
     */
    public static function noiseAllowance(int $confirmedDetails): int
    {
        return max(self::NOISE_FLOOR, $confirmedDetails);
    }

    // =====================================================================
    //  Evidence and contradictions
    // =====================================================================

    /**
     * The clue's facts that the listing does not show, with the weight each carries.
     *
     * A brand its own model family implies ("apple iphone") carries nothing extra: the
     * pair is one fact, not two, whoever says it. The same goes for the kind of thing a
     * family is ("iphone ... phone").
     *
     * @return array<string,float>
     */
    private static function privateFacts(array $C, array $P, ?array $shown = null): array
    {
        $shown ??= self::shownBy($P, $C);
        $shown += self::spelledOnListing($C, $P);
        $implied = self::impliedBrands($C) + self::impliedBrands($P) + self::impliedKinds($C) + self::impliedKinds($P);
        $out = [];
        foreach ($C['facts'] as $ck => $c) {
            if (isset($shown[$ck])) {
                continue;
            }
            if (($c['class'] === 'brand' || $c['class'] === 'item') && isset($implied[$c['id']]) && !self::saysAbsent($c)) {
                continue;
            }
            if ($c['w'] > 0) {
                $out[$ck] = (float)$c['w'];
            }
        }
        return $out;
    }

    /**
     * The facts of a text ($T) that the listing ($P) already shows.
     *
     * A listing that merely mentions a thing does not show that it is absent: "does it
     * have a cover?" in the hint leaves the clue's "no cover" private.
     *
     * @return array<string,string> fact of $T => the public fact that shows it
     */
    private static function shownBy(array $P, array $T): array
    {
        [$shown] = self::pair($P, $T);
        foreach ($shown as $tk => $pk) {
            if (!self::agree($P['facts'][$pk], $T['facts'][$tk])) {
                unset($shown[$tk]);
            }
        }
        return $shown;
    }

    /**
     * Clue facts made only of words that stand on the listing, in whatever sense the
     * listing uses them: "central" beside a "Central Library", the "1" of "Gate 1", "power"
     * and "bank" of a "power bank" — and the same words misspelled. Anybody can copy them
     * from the listing, so they WEIGH nothing. That is all this does: such a fact is still
     * compared, and an engraved letter that happens to stand on the listing is still
     * required and still exact (contradictions() never sees this list).
     *
     * A detail the clue says is absent stays private: a listing that merely mentions a
     * cover does not show that there is none. So does a number the clue ties to the item —
     * a generation, a capacity, a size, a count of things, an edition, a year: "found on 12
     * December at gate 2" shows nothing about an iPhone 12 with 2 stickers. (The same
     * number in the same role on the listing is public as a fact, not through this list.)
     *
     * @return array<string,string> clue fact => a marker
     */
    private static function spelledOnListing(array $C, array $P): array
    {
        $public = $P['words'] ?? [];
        if ($public === []) {
            return [];
        }
        $out = [];
        foreach ($C['facts'] as $ck => $c) {
            if (self::saysAbsent($c) || !empty($c['some'])
                || ($c['kind'] === 'number' && !in_array($c['role'], ['id', 'plain'], true))) {
                continue;
            }
            $slips = self::typoEligible($c);
            foreach ($c['src'] ?? [] as $typed) {
                $all = $typed !== [];
                foreach ($typed as $w) {
                    $w = self::wordKey((string)$w);
                    $there = isset($public[$w]);
                    if (!$there && $slips) {
                        foreach ($public as $pw => $_) {
                            if (self::typo($w, (string)$pw)) {
                                $there = true;
                                break;
                            }
                        }
                    }
                    if (!$there) {
                        $all = false;
                        break;
                    }
                }
                if ($all) {
                    $out[$ck] = '~words';
                    break;
                }
            }
        }
        return $out;
    }

    /** A word as it is compared with the words of the listing: Arabic without its article and particles. */
    private static function wordKey(string $w): string
    {
        return preg_match('/^\p{Arabic}+$/u', $w) === 1 ? self::arabicCore($w) : $w;
    }

    /** @return array<string,true> brands named implicitly by the model families in a text */
    private static function impliedBrands(array $T): array
    {
        $lx = self::lexicon();
        $out = [];
        foreach ($T['facts'] as $f) {
            if ($f['kind'] === 'concept' && !$f['neg'] && isset($lx['implies'][$f['id']])) {
                $out[$lx['implies'][$f['id']]] = true;
            }
        }
        return $out;
    }

    /** @return array<string,true> kinds of item named implicitly by the model families in a text */
    private static function impliedKinds(array $T): array
    {
        $lx = self::lexicon();
        $out = [];
        foreach ($T['facts'] as $f) {
            if ($f['kind'] === 'concept' && !$f['neg'] && isset($lx['kindOf'][$f['id']])) {
                $out[$lx['kindOf'][$f['id']]] = true;
            }
        }
        return $out;
    }

    /**
     * Do an answer fact and a clue fact say the same about a thing?
     *
     * Both assert it, or both say it is not there — "no charger" and "charger missing" are
     * one fact. A thing that is only partly there ("one button is missing") fits either.
     * "Missing" against a mention is a contradiction when the mention plainly says the
     * thing is there ("with its charger"), and none when it describes its condition ("the
     * button is cut off"). A denial ("no cover") contradicts any mention.
     */
    private static function agree(array $a, array $c): bool
    {
        if (!empty($a['mixed'])) {
            return false;
        }
        if (!empty($a['some']) || !empty($c['some'])) {
            return true;
        }
        $there = static fn(array $f): string => $f['neg'] ? 'no' : (!empty($f['gone']) ? 'gone' : 'yes');
        $pa = $there($a);
        $pc = $there($c);
        if ($pa === $pc || ($pa !== 'yes' && $pc !== 'yes')) {
            return true;
        }
        if ($pa === 'no' || $pc === 'no') {
            return false;
        }
        return !empty(($pa === 'yes' ? $a : $c)['state']);
    }

    /** Is a fact a statement that something is NOT there ("no cover", "charger missing")? */
    private static function saysAbsent(array $f): bool
    {
        return $f['neg'] || !empty($f['gone']);
    }

    /**
     * An unconfirmed answer fact that is neither evidence nor a cost: a brand the recorded
     * model already implies, or a value people honestly confuse with the recorded one
     * (grey for silver, rose gold for gold).
     */
    private static function isNeutral(array $a, array $C, array $P): bool
    {
        if ($a['kind'] !== 'concept') {
            return false;
        }
        $lx = self::lexicon();
        if ($a['class'] === 'brand') {
            $implied = self::impliedBrands($C) + self::impliedBrands($P);
            return isset($implied[$a['id']]);
        }
        if ($a['class'] === 'item') {
            $implied = self::impliedKinds($C) + self::impliedKinds($P);
            if (isset($implied[$a['id']])) {
                return true;            // "phone", said of a recorded iPhone
            }
        }
        if ($a['group'] !== null && isset($lx['compatible'][$a['id']])) {
            foreach ($C['facts'] as $c) {
                if ($c['kind'] === 'concept' && !$c['neg'] && isset($lx['compatible'][$a['id']][$c['id']])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Everything in the answer that cannot be true of the item the clue describes.
     *
     * Omission is never listed here. A contradiction needs the answer to SAY something:
     * a different value for an attribute the clue records, a denial of a recorded detail,
     * or two alternatives for one attribute.
     *
     * @return list<string> short internal codes; empty when the answer is consistent
     */
    private static function contradictions(array $A, array $C, array $P, array $shown, array $told, array $backs, array $repeats): array
    {
        $lx = self::lexicon();
        $found = [];

        // 1. A recorded detail denied, an absent one asserted, or both at once.
        foreach ($told as $ck => $ak) {
            $a = $A['facts'][$ak];
            $c = $C['facts'][$ck];
            if (!empty($a['mixed'])) {
                $found[] = 'hedge';
            } elseif (!self::agree($a, $c)) {
                $found[] = 'negation';
            }
        }

        // 2. A required identifier (engraved initials, the digits of a number) left out.
        foreach ($C['facts'] as $ck => $c) {
            if (!empty($c['req']) && !isset($shown[$ck]) && !isset($told[$ck])) {
                $found[] = 'identifier_missing';
            }
        }

        // 3. Attribute groups: another colour, material, side, brand, family, variant, size.
        $recorded = [];
        foreach ($C['facts'] as $c) {
            if ($c['group'] !== null && !$c['neg']) {
                $recorded[$c['group']] = true;
            }
        }
        $impliedC = self::impliedBrands($C);
        if ($impliedC !== []) {
            $recorded['brand'] = true;
        }
        $impliedP = self::impliedBrands($P);

        // The thing a value belongs to. The item itself — by the name the listing uses,
        // or, when the listing names none, by the first item a text names — is '*'.
        $whole = [];
        foreach ($P['facts'] as $pf) {
            if ($pf['kind'] === 'concept' && $pf['class'] === 'item') {
                $whole[$pf['id']] = true;
            }
        }
        $whole += self::impliedKinds($P);
        $thing = static function (string $head, array $T) use ($whole): string {
            return ($head !== '' && (isset($whole[$head]) || ($whole === [] && $head === $T['subject']))) ? '*' : $head;
        };
        $same = static fn(string $a, string $b): bool => $a === $b || ($a !== '' && $b !== '' && self::sameThing($a, $b));
        $fitsValue = static function (string $v, array $values) use ($lx): bool {
            foreach ($values as $r => $_) {
                if ($v === $r || isset($lx['compatible'][$v][$r]) || isset($lx['bridge'][$v][$r])) {
                    return true;
                }
            }
            return false;
        };

        // 3a. Makers and models. A maker is the maker of ONE thing: "Visa card" in a
        //     Lacoste wallet, a "Zain SIM" in a Samsung, an "iPhone charger" made by Anker
        //     add a detail; "Samsung phone" for an Apple phone replaces one.
        $makers = [];                                   // what the clue records: [brand, thing, is it "for" a model]
        foreach ($C['facts'] as $ck => $c) {
            if ($c['kind'] !== 'concept' || $c['neg']) {
                continue;
            }
            $on = $thing((string)($C['heads'][$ck] ?? ''), $C);
            if ($c['class'] === 'brand') {
                $makers[] = [$c['id'], $on === '' ? '*' : $on, !empty($c['fits'])];
            } elseif (isset($lx['implies'][$c['id']])) {
                $makers[] = [$lx['implies'][$c['id']], $on === '' ? '*' : $on, !empty($c['fits'])];
            }
        }
        $families = [];
        foreach ($C['facts'] as $ck => $c) {
            if ($c['kind'] === 'concept' && $c['class'] === 'family' && !$c['neg']) {
                $on = $thing((string)($C['heads'][$ck] ?? ''), $C);
                $families[] = [$c['id'], $on === '' ? '*' : $on, !empty($c['fits'])];
            }
        }
        $clashes = static function (string $on, bool $fits, array $records) use ($same): bool {
            foreach ($records as [, $thingC, $fitsC]) {
                if ($fitsC !== $fits) {
                    continue;                           // what it is for is not who made it
                }
                if ($fits || $same($on === '' ? '*' : $on, $thingC)) {
                    return true;
                }
            }
            return false;
        };
        $strays = ['brand' => 0, 'family' => 0];
        $foreign = [];
        foreach ($A['facts'] as $ak => $a) {
            if ($a['neg'] || !empty($a['mixed']) || $a['kind'] !== 'concept') {
                continue;
            }
            $on = $thing((string)($A['heads'][$ak] ?? ''), $A);
            $fits = !empty($a['fits']);
            // a model family that belongs to another maker than the recorded one
            if (isset($lx['implies'][$a['id']]) && isset($recorded['brand'])) {
                $b = $lx['implies'][$a['id']];
                if (!isset($C['facts']['c:' . $b]) && !isset($impliedC[$b]) && !isset($P['facts']['c:' . $b]) && !isset($impliedP[$b])
                    && $clashes($on, $fits, $makers)) {
                    $found[] = 'brand';
                }
            }
            $g = $a['group'];
            if ($g === null || isset($backs[$ak]) || isset($repeats[$ak]) || self::isNeutral($a, $C, $P) || !isset($recorded[$g])) {
                continue;                               // confirmed, public, or about something the clue does not record
            }
            if ($g === 'brand' || $g === 'family') {
                if ($clashes($on, $fits, $g === 'brand' ? $makers : $families)) {
                    $found[] = $g;
                } elseif (!$fits && ++$strays[$g] >= 2) {
                    $found[] = $g;                      // a maker for this and a maker for that: a list
                }
            } elseif (!in_array($g, self::MULTI_GROUPS, true)) {
                $found[] = $g;                          // one variant, one size: any other value is wrong
            } else {
                $foreign[$g][] = $ak;
            }
        }
        foreach ($foreign as $g => $keys) {
            if (count($keys) >= 2) {
                $found[] = $g;                          // a list of guesses
            }
        }

        // 3b. Colours, materials, sides: the same thing in a value the clue does not record
        //     for it. "Black strap" where the strap is brown — even when black is recorded
        //     somewhere else on the item — and "red blue" where the item is red. A value
        //     said of nothing in particular fits wherever the clue records it; a value
        //     said of a thing the clue gives no value for is one more detail.
        $gone = ['A' => [], 'C' => []];              // things a text says are (partly) not there
        $byThing = static function (array $T, bool $record) use ($thing, &$gone): array {
            $out = [];
            foreach ($T['binds'] as $g => $heads) {
                if ($g === 'motif') {
                    continue;
                }
                foreach ($heads as $h => $values) {
                    $on = $thing((string)$h, $T);
                    if ($record && $on === '') {
                        $on = '*';                      // the clue's "RED" is the colour of the item
                    }
                    $out[$g][$on] = ($out[$g][$on] ?? []) + $values;
                    $f = $T['facts']['c:' . $h] ?? null;
                    if ($f !== null && (!empty($f['some']) || !empty($f['gone']) || $f['neg'])) {
                        $gone[$record ? 'C' : 'A'][$on] = true;
                    }
                }
            }
            return $out;
        };
        $recordedOn = $byThing($C, true);
        foreach ($byThing($A, false) as $g => $heads) {
            $on = $recordedOn[$g] ?? [];
            if ($on === []) {
                continue;
            }
            $anywhere = [];
            foreach ($on as $values) {
                $anywhere += $values;
            }
            foreach ($heads as $ha => $said) {
                $ha = (string)$ha;
                foreach ($said as $va => $_) {
                    if (isset($repeats['c:' . $va])) {
                        continue;                       // the listing's own words
                    }
                    if ($ha === '') {
                        // "…, brown leather, …": fits the strap the clue records as brown
                        $wrong = !$fitsValue($va, $anywhere) && isset($on['*']);
                    } else {
                        $there = isset($on[$ha]) ? [$ha => $on[$ha]]
                            : array_filter($on, static fn($hc): bool => $same($ha, (string)$hc), ARRAY_FILTER_USE_KEY);
                        $wrong = false;
                        foreach ($there as $hc => $values) {
                            // "only the right earbud is inside" for "left earbud missing":
                            // one text names what is gone and the other what is left
                            if (in_array($g, ['side', 'depth', 'height'], true) && isset($gone['A'][$ha]) !== isset($gone['C'][(string)$hc])) {
                                continue;
                            }
                            $wrong = !$fitsValue($va, $values);
                            if (!$wrong) {
                                break;
                            }
                        }
                    }
                    if ($wrong) {
                        $found[] = $g;
                    }
                }
            }
        }

        // 3c. A dark shade for a light one: "navy" where "light blue" is recorded.
        foreach ($told as $ck => $ak) {
            $ta = $A['facts'][$ak]['tone'] ?? null;
            $tc = $C['facts'][$ck]['tone'] ?? null;
            if ($ta !== null && $tc !== null && $ta !== $tc) {
                $found[] = 'color';
            }
        }

        // 3d. Another motif on the same sticker, photo or keychain: "a photo of a horse"
        //     where the clue records a photo of a cat. Naming the recorded one and adding
        //     another is an extra detail, not a replacement.
        foreach ($A['binds']['motif'] ?? [] as $carrier => $said) {
            foreach ($C['binds']['motif'] ?? [] as $carrierC => $rec) {
                if ($same((string)$carrier, (string)$carrierC) && array_intersect_key($said, $rec) === []) {
                    foreach ($said as $va => $_) {
                        if (!isset($backs['c:' . $va]) && !isset($repeats['c:' . $va])) {
                            $found[] = 'design';
                        }
                    }
                }
            }
        }

        // 3e. A recorded size against a size given in other words: "L", "large hoodie",
        //     "small medium large".
        $sized = false;
        foreach ($C['facts'] as $c) {
            if (!$c['neg'] && ($c['group'] === 'size' || ($c['kind'] === 'number' && $c['role'] === 'size'))) {
                $sized = true;
            }
        }
        if ($sized) {
            foreach ($A['sizes'] as [$sizeId, $head, $beside]) {
                if (!isset($C['facts']['c:' . $sizeId]) && ($beside || $thing((string)$head, $A) === '*')) {
                    $found[] = 'size';
                }
            }
            foreach ($A['facts'] as $ak => $a) {
                if ($a['kind'] === 'token' && $a['class'] === 'short' && !$a['neg'] && !isset($backs[$ak]) && !isset($repeats[$ak])
                    && mb_strlen((string)$a['text'], 'UTF-8') === 1 && isset($lx['cuedSizes'][(string)$a['text']])) {
                    $found[] = 'size';
                }
            }
        }

        // 4. Numbers: never approximate, and typed — a capacity is not a generation.
        $digits = static fn(array $f): int => strlen((string)$f['value']);
        $years = static fn(array $f): bool => $f['role'] === 'year' || ($f['role'] === 'id' && strlen((string)$f['value']) === 4);
        foreach ($A['facts'] as $ak => $a) {
            if ($a['kind'] !== 'number' || $a['neg'] || isset($backs[$ak]) || isset($repeats[$ak])) {
                continue;
            }
            $role = $a['role'];
            if (!empty($a['story']) && ($role === 'year' || $role === 'id')) {
                continue;                       // the year it was bought, a number to call: the story
            }
            foreach ($C['facts'] as $ck => $c) {
                if ($c['kind'] !== 'number' || $c['neg']) {
                    continue;
                }
                $open = !isset($told[$ck]);
                $cr = $c['role'];
                if ($role === 'comp' || $cr === 'comp') {
                    // a recorded date against another date written the same way: "expires 08/27", "09/26"
                    $clash = $open && $role === $cr && $a['shape'] === 'date' && $c['shape'] === 'date'
                        && substr_count((string)$a['value'], '.') === substr_count((string)$c['value'], '.');
                } elseif ($years($a) && $years($c) && ($role === 'year' || $cr === 'year')) {
                    // a year on the item is exact: "dated 2021" for a recorded 2023 — whichever
                    // of the two was read as a year and whichever as engraved digits
                    $clash = $open;
                } elseif ($role === 'year' || $cr === 'year') {
                    $clash = false;
                } elseif ($role === 'plain') {
                    // a bare number is another value for a recorded number that is still open,
                    // or for one of its own length ("eu 43 uk 42" for a recorded size 42)
                    $clash = !in_array($cr, self::NOT_DESCRIBING, true)
                        && ($open || ($digits($a) >= 2 && $digits($a) === $digits($c)));
                } elseif ($role === 'count' || $role === 'label') {
                    $clash = (($cr === 'count' || $cr === 'label') && $c['noun'] === $a['noun'])
                        || ($cr === 'model' && self::rolesAgree($a, $c));
                } elseif ($role === 'id') {
                    // a second guess at a recorded identifier: it is still open, or this
                    // number has exactly its length
                    $clash = $cr === 'id' && ($open || $digits($c) === $digits($a));
                } elseif ($cr === 'plain') {
                    $clash = $open;
                } else {
                    // the same kind of quantity, whatever it was called: "RAM 128" for a
                    // recorded 256 GB, "iPad 10" for the 9th generation, "Nike 43" for size 42
                    $clash = $cr !== 'id' && self::rolesAgree($a, $c);
                }
                if ($clash) {
                    $found[] = 'number';
                    break;
                }
            }
        }

        // 4b. A run of numbers where the clue confirms one: "40 41 42 43 44", "13 or 14",
        //     "2015 2016 2017". The others are guesses at the same thing.
        $inRun = [];
        foreach ($A['facts'] as $ak => $a) {
            if ($a['kind'] === 'number' && !$a['neg'] && $a['run'] > 0) {
                $inRun[$a['run']][] = $ak;
            }
        }
        foreach ($inRun as $members) {
            if (count($members) < 2) {
                continue;
            }
            foreach ($members as $hit) {
                if (!isset($backs[$hit])) {
                    continue;
                }
                $c = $C['facts'][$backs[$hit]];
                foreach ($members as $other) {
                    if ($other === $hit || isset($backs[$other]) || isset($repeats[$other])) {
                        continue;
                    }
                    $o = $A['facts'][$other];
                    if ($c['kind'] === 'number' && ($o['role'] === $A['facts'][$hit]['role'] || self::rolesAgree($o, $c))) {
                        $found[] = 'alternatives';
                        break 3;
                    }
                }
            }
        }

        // 5. Codes, engraved identifiers and names: exact, and exclusive.
        $clueHas = ['model' => false, 'free' => false, 'ident' => false, 'name' => []];
        $clueOpen = ['free' => false, 'name' => []];
        // the form of a code: "a52" and "a53" are letter-digit-digit, and so two values of one thing
        $form = static fn(string $code): string => (string)preg_replace(['/\p{L}/u', '/\d/'], ['a', '0'], $code);
        $forms = [];
        foreach ($C['facts'] as $ck => $c) {
            if ($c['kind'] !== 'token' || $c['neg']) {
                continue;
            }
            $open = !isset($told[$ck]);
            if ($c['class'] === 'code') {
                $forms[$form((string)$c['text'])] = true;
                $clueHas[$c['role']] = true;
                if ($open && $c['role'] === 'free') {
                    $clueOpen['free'] = true;
                }
            } elseif ($c['class'] === 'ident') {
                $clueHas['ident'] = true;
            } elseif ($c['class'] === 'name' || !empty($c['says'])) {
                if ($open) {
                    $clueOpen['name'][$c['script']] = true;
                }
                if (!empty($c['req'])) {
                    $clueHas['name'][$c['script']] = true;      // engraved text: exact, like initials
                }
            }
        }
        foreach ($A['facts'] as $ak => $a) {
            if ($a['kind'] !== 'token' || $a['neg'] || isset($backs[$ak]) || isset($repeats[$ak])) {
                continue;
            }
            if ($a['class'] === 'code') {
                if (($a['role'] === 'model' && $clueHas['model']) || ($a['role'] === 'free' && $clueOpen['free'])
                    || isset($forms[$form((string)$a['text'])])) {
                    $found[] = 'code';          // wherever in the answer it stands
                }
            } elseif ($a['class'] === 'ident' && $clueHas['ident']) {
                $found[] = 'identifier';
            } elseif (($a['class'] === 'name' || !empty($a['says']))
                && (isset($clueOpen['name'][$a['script']]) || (!empty($a['req']) && isset($clueHas['name'][$a['script']])))) {
                $found[] = 'name';              // another name, or more engraved text than there is
            }
        }

        // 5b. Short groups of letters beside the recorded initials — "ab ng", a list of
        //     initials — are further guesses at them, with or without the word "initials".
        $letters = static fn(array $f): bool => $f['kind'] === 'token' && in_array($f['class'], ['short', 'ident'], true)
            && !$f['neg'] && preg_match('/^\p{L}{1,3}$/u', (string)$f['text']) === 1;
        $sameForm = static fn(array $a, array $c): bool => $a['script'] === $c['script']
            && mb_strlen((string)$a['text'], 'UTF-8') === mb_strlen((string)$c['text'], 'UTF-8');
        $groups = [];
        $stray = 0;
        foreach ($A['facts'] as $ak => $a) {
            if (!$letters($a)) {
                continue;
            }
            $groups[$a['run']][] = $ak;
            if (!isset($backs[$ak]) && !isset($repeats[$ak])) {
                foreach ($C['facts'] as $c) {
                    if ($c['kind'] === 'token' && $c['class'] === 'ident' && !$c['neg'] && $sameForm($a, $c)) {
                        $stray++;
                        break;
                    }
                }
            }
        }
        if ($stray >= 2) {
            $found[] = 'identifier';
        }
        foreach ($groups as $members) {
            foreach ($members as $hit) {
                $c = isset($backs[$hit]) ? $C['facts'][$backs[$hit]] : null;
                if ($c === null || $c['class'] !== 'ident') {
                    continue;
                }
                foreach ($members as $other) {
                    if ($other !== $hit && !isset($backs[$other]) && !isset($repeats[$other]) && $sameForm($A['facts'][$other], $c)) {
                        $found[] = 'identifier';
                        break 3;
                    }
                }
            }
        }

        // 6. "X or Y" for one attribute, where the clue confirms only one of them.
        foreach ($A['alts'] as [$k1, $k2, $soft]) {
            $a1 = $A['facts'][$k1] ?? null;
            $a2 = $A['facts'][$k2] ?? null;
            if ($a1 === null || $a2 === null || $a1['neg'] || $a2['neg']) {
                continue;
            }
            // "or" between two marks is a guess; "maybe" between them is an owner unsure of the second
            $sameAttribute = ($a1['group'] !== null && $a1['group'] === $a2['group'])
                || (!$soft && $a1['class'] === $a2['class'] && ($a1['kind'] !== 'number' || $a1['role'] === $a2['role']))
                || ($soft && $a1['kind'] === 'number' && $a2['kind'] === 'number' && $a1['role'] === $a2['role']);
            if (!$sameAttribute) {
                continue;
            }
            $m1 = isset($backs[$k1]);
            $m2 = isset($backs[$k2]);
            if ($m1 !== $m2 && !isset($repeats[$m1 ? $k2 : $k1])) {
                $found[] = 'alternatives';
            }
        }

        return array_values(array_unique($found));
    }

    // =====================================================================
    //  Pairing: which fact of one text is which fact of the other
    // =====================================================================

    /**
     * Pair the facts of a claiming text ($X) with those of a recorded text ($Y), each at
     * most once.
     *
     * @param bool $tails whether the claiming text may give only the END of a recorded
     *                    number ("ends with 4821" for the whole number). Allowed for an
     *                    answer; never for the public listing, whose "ending 7730" does not
     *                    reveal the rest of the number.
     * @return array{0: array<string,string>, 1: array<string,string>} [Y key => X key, X key => Y key]
     */
    private static function pair(array $X, array $Y, bool $tails = false): array
    {
        $lx = self::lexicon();
        $yx = [];
        $xy = [];

        // 1. The same concept, or the same exact token.
        foreach ($X['facts'] as $xk => $x) {
            if ($x['kind'] !== 'number' && isset($Y['facts'][$xk])) {
                $yx[$xk] = $xk;
                $xy[$xk] = $xk;
            }
        }

        // 2. Numbers: the same digits in a compatible role. The same role is preferred.
        foreach ([true, false] as $strict) {
            foreach ($X['facts'] as $xk => $x) {
                if ($x['kind'] !== 'number' || isset($xy[$xk])) {
                    continue;
                }
                foreach ($Y['facts'] as $yk => $y) {
                    if ($y['kind'] !== 'number' || isset($yx[$yk]) || $y['value'] !== $x['value']) {
                        continue;
                    }
                    if ($strict ? self::sameRole($x, $y) : self::rolesAgree($x, $y)) {
                        $yx[$yk] = $xk;
                        $xy[$xk] = $yk;
                        break;
                    }
                }
            }
        }

        // 2a. A recorded identifier is whatever number is on the item, however the other
        //     text introduces it: "visa 4417", "نمرة 12", "tag 12".
        foreach ($Y['facts'] as $yk => $y) {
            if ($y['kind'] !== 'number' || $y['role'] !== 'id' || isset($yx[$yk]) || strlen((string)$y['value']) < 2) {
                continue;
            }
            foreach ($X['facts'] as $xk => $x) {
                if ($x['kind'] === 'number' && !isset($xy[$xk]) && $x['role'] !== 'comp' && $x['value'] === $y['value']) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                    break;
                }
            }
        }

        // 2b. An identifier given in full against its recorded ending ("ending 4821"), or —
        //     for an answer — its ending against the full record. Four digits at least.
        foreach ($X['facts'] as $xk => $x) {
            if ($x['kind'] !== 'number' || $x['role'] !== 'id' || isset($xy[$xk])) {
                continue;
            }
            $xv = (string)$x['value'];
            foreach ($Y['facts'] as $yk => $y) {
                if ($y['kind'] !== 'number' || $y['role'] !== 'id' || isset($yx[$yk])) {
                    continue;
                }
                $yv = (string)$y['value'];
                $whole = strlen($yv) >= 4 && strlen($xv) > strlen($yv) && str_ends_with($xv, $yv);
                $tail = $tails && strlen($xv) >= 4 && strlen($yv) > strlen($xv) && str_ends_with($yv, $xv);
                if ($whole || $tail) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                    break;
                }
            }
        }

        // 2c. Two words for one thing where usage overlaps: a "cap" is a lid or a hat.
        foreach ($X['facts'] as $xk => $x) {
            if ($x['kind'] !== 'concept' || isset($xy[$xk]) || !isset($lx['bridge'][$x['id']])) {
                continue;
            }
            foreach ($lx['bridge'][$x['id']] as $other => $_) {
                $yk = 'c:' . $other;
                if (isset($Y['facts'][$yk]) && !isset($yx[$yk])) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                    break;
                }
            }
        }

        // 3. A model family names its maker and its kind: "iphone" confirms a recorded
        //    "apple" and a recorded "phone". Never the other way round.
        foreach ($Y['facts'] as $yk => $y) {
            if (($y['class'] !== 'brand' && $y['class'] !== 'item') || isset($yx[$yk]) || self::saysAbsent($y)) {
                continue;                       // "AirPods case, no earbuds": the name does not put them there
            }
            $via = $y['class'] === 'brand' ? 'implies' : 'kindOf';
            foreach ($X['facts'] as $xk => $x) {
                if ($x['kind'] === 'concept' && !$x['neg'] && ($lx[$via][$x['id']] ?? null) === $y['id']) {
                    $yx[$yk] = $xk;
                    $xy[$xk] ??= $yk;
                    break;
                }
            }
        }

        // 4. A size letter typed without the word "size".
        foreach ([[$X, $Y, false], [$Y, $X, true]] as [$S, $T, $flip]) {
            foreach ($S['facts'] as $sk => $s) {
                if ($s['kind'] !== 'token' || !isset($lx['cuedSizes'][$s['text']])) {
                    continue;
                }
                $tk = 'c:' . $lx['cuedSizes'][$s['text']];
                $xk = $flip ? $tk : $sk;
                $yk = $flip ? $sk : $tk;
                if (isset($T['facts'][$tk]) && !isset($xy[$xk]) && !isset($yx[$yk])) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                }
            }
        }

        // 5. A code typed in two pieces: "fx 991" for "fx991".
        foreach ($Y['facts'] as $yk => $y) {
            if ($y['class'] !== 'code' && $y['class'] !== 'ident') {
                continue;
            }
            $parts = $X['joins'][$y['text']] ?? null;
            if ($parts !== null && !isset($yx[$yk]) && array_intersect_key($xy, array_flip($parts)) === []) {
                $yx[$yk] = $parts[0];
                foreach ($parts as $part) {
                    $xy[$part] = $yk;
                }
            }
        }
        foreach ($X['facts'] as $xk => $x) {
            if ($x['class'] !== 'code' && $x['class'] !== 'ident') {
                continue;
            }
            $parts = $Y['joins'][$x['text']] ?? null;
            if ($parts !== null && !isset($xy[$xk]) && array_intersect_key($yx, array_flip($parts)) === []) {
                $xy[$xk] = $parts[0];
                foreach ($parts as $part) {
                    $yx[$part] = $xk;
                }
            }
        }

        // 5b. A model code without its series letters: "991ES" for "fx-991ES". The digits
        //     and everything after them must be identical, and only one side may carry
        //     letters in front — "gx991es" is another model, not another spelling.
        foreach ($X['facts'] as $xk => $x) {
            if ($x['class'] !== 'code' || isset($xy[$xk])) {
                continue;
            }
            foreach ($Y['facts'] as $yk => $y) {
                if ($y['class'] !== 'code' || isset($yx[$yk])) {
                    continue;
                }
                if (self::codeCore((string)$x['text']) === $y['text'] || self::codeCore((string)$y['text']) === $x['text']) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                    break;
                }
            }
        }

        // 6. A typing slip in an ordinary word, on either side (see typo() for what counts as one).
        foreach ($X['facts'] as $xk => $x) {
            if (isset($xy[$xk]) || !self::typoEligible($x)) {
                continue;
            }
            foreach ($Y['facts'] as $yk => $y) {
                if (isset($yx[$yk])) {
                    continue;
                }
                if (self::slipOf($x['text'], $y) || self::slipOf((string)($x['raw'] ?? $x['text']), $y)) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                    break;
                }
            }
        }
        foreach ($Y['facts'] as $yk => $y) {
            if (isset($yx[$yk]) || !self::typoEligible($y)) {
                continue;
            }
            foreach ($X['facts'] as $xk => $x) {
                if (isset($xy[$xk]) || $x['kind'] !== 'concept') {
                    continue;
                }
                if (self::slipOf($y['text'], $x) || self::slipOf((string)($y['raw'] ?? $y['text']), $x)) {
                    $yx[$yk] = $xk;
                    $xy[$xk] = $yk;
                    break;
                }
            }
        }

        return [$yx, $xy];
    }

    /** The digits-first part of a model code that has up to three series letters in front, or null. */
    private static function codeCore(string $code): ?string
    {
        return preg_match('/^\p{L}{1,3}(\d{3,}[\p{L}\d]*)$/u', $code, $m) ? $m[1] : null;
    }

    /** Only ordinary words are typo-matched: never numbers, codes, initials, names or sizes. */
    private static function typoEligible(array $f): bool
    {
        return $f['kind'] === 'token' && $f['class'] === 'word';
    }

    /** Is $word one typing slip away from the fact $f (an ordinary word, or any spelling of a concept)? */
    private static function slipOf(string $word, array $f): bool
    {
        if ($f['kind'] === 'token') {
            return $f['class'] === 'word' && self::typo($word, $f['text']);
        }
        if ($f['kind'] !== 'concept' || isset(self::lexicon()['notTypos'][$word])) {
            return false;       // "blank" is a word of its own: it never stands for "black"
        }
        foreach (self::lexicon()['concept'][$f['id']]['terms'] as $term) {
            if (!str_contains($term, ' ') && self::typo($word, $term)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Bounded, character-based typo tolerance.
     *
     * One edit (an adjacent swap counts as one), same first letter, same script, letters
     * only, and both words long enough that one edit is a slip and not another word:
     * at least four characters, the longer at least five. Two edits are allowed only from
     * nine characters up. The distance is MeuSearchNormalizer::editDistance(), which
     * counts characters — PHP's levenshtein() counts bytes and would charge two for every
     * Arabic letter.
     *
     * A word spelled the way it sounds is the same slip, however many letters it moves:
     * "dolfin" for "dolphin", "ifone" for "iphone", "jaket" for "jacket". Those are
     * accepted only when the two spellings sound exactly alike (see soundKey()).
     */
    private static function typo(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $la = mb_strlen($a, 'UTF-8');
        $lb = mb_strlen($b, 'UTF-8');
        if (min($la, $lb) < 4 || max($la, $lb) < 5) {
            return false;
        }
        if (!preg_match('/^\p{L}+$/u', $a) || !preg_match('/^\p{L}+$/u', $b)
            || MeuSearchNormalizer::hasArabic($a) !== MeuSearchNormalizer::hasArabic($b)) {
            return false;
        }
        if (self::soundKey($a) === self::soundKey($b)) {
            return true;
        }
        if (mb_substr($a, 0, 1, 'UTF-8') !== mb_substr($b, 0, 1, 'UTF-8')) {
            return false;
        }
        $budget = min($la, $lb) >= 9 ? 2 : 1;
        return abs($la - $lb) <= $budget && MeuSearchNormalizer::editDistance($a, $b, $budget) <= $budget;
    }

    /**
     * How a Latin-script word sounds, as far as spelling slips go: "ph" is "f", "ck" is
     * "k", and a doubled letter is one. Deliberately small — every rule added here makes
     * two different words the same word. Arabic is returned unchanged: its spelling
     * variants are already folded when the text is read.
     */
    private static function soundKey(string $w): string
    {
        if (MeuSearchNormalizer::hasArabic($w)) {
            return $w;
        }
        $w = str_replace(['ph', 'ck'], ['f', 'k'], $w);
        return (string)preg_replace('/(\p{L})\1+/u', '$1', $w);
    }

    private static function sameRole(array $a, array $b): bool
    {
        return $a['role'] === $b['role'] && (!in_array($a['role'], ['count', 'label'], true) || $a['noun'] === $b['noun']);
    }

    /** May two numbers with the same digits be the same detail? */
    private static function rolesAgree(array $a, array $b): bool
    {
        $ra = $a['role'];
        $rb = $b['role'];
        $counted = ['count', 'label'];
        if (in_array($ra, $counted, true) && in_array($rb, $counted, true)) {
            return $a['noun'] === $b['noun'];               // "8 editions"? no: the 8th edition
        }
        if ($ra === $rb) {
            return true;
        }
        if ($ra === 'plain' || $rb === 'plain') {
            return true;                                    // a bare number can be any of them
        }
        $pair = [$ra, $rb];
        sort($pair);
        if ($pair === ['id', 'year'] || $pair === ['gb', 'ram']) {
            return true;
        }
        // "iPad 9" is the 9th generation, and "Nike 43" is a size 43
        $other = $ra === 'model' ? $b : ($rb === 'model' ? $a : null);
        return $other !== null && ($other['role'] === 'size'
            || ($other['role'] === 'label' && in_array($other['noun'], ['detail.generation', 'detail.series', 'detail.version'], true)));
    }

    // =====================================================================
    //  Reading a text into facts
    // =====================================================================

    private static function cap(string $text): string
    {
        return mb_substr($text, 0, self::MAX_CHARS, 'UTF-8');
    }

    /**
     * Read a text into facts.
     *
     * @return array{facts: array<string,array>, alts: list<array{0:string,1:string,2:bool}>,
     *               joins: array<string,list<string>>,
     *               binds: array<string,array<string,array<string,true>>>,
     *               heads: array<string,string>, sizes: list<array{0:string,1:string,2:bool}>,
     *               subject: string, norm: string}
     *         alts: pairs of facts joined by "or" (true in the third place: by "maybe");
     *         binds: attribute group => thing => values said of it ('' = of nothing in
     *         particular; 'motif' => carrier => motifs on it); heads: maker or model fact =>
     *         the thing it is the maker of; sizes: size words with the thing they are said
     *         of and whether they stand beside another size; subject: the first item named.
     */
    private static function read(string $text, ?array $P = null): array
    {
        $lx = self::lexicon();
        $E = self::elements($text);
        $n = count($E);
        $facts = [];
        $seq = [];                  // [element index, fact key] in reading order
        $alts = [];
        $neg = 0;                   // filler words a pending negation may still skip
        $negExist = false;          // the pending negation denies that a thing is there ("no", "without")
        $negSubj = false;           // … and stands for the thing itself ("nothing is broken")
        $negQual = false;           // … and a colour in front of the thing narrowed it ("no RED sticker")
        $negCarry = false;          // the last fact was denied: "or"/"nor" extends the denial
        $listed = [];               // the kinds of thing the listing itself names
        foreach ($P['facts'] ?? [] as $pf) {
            // what the listing is about — not an accessory its hint asks after ("which key is missing?")
            if ($pf['kind'] === 'concept' && $pf['class'] === 'item' && !self::saysAbsent($pf) && empty($pf['some'])) {
                $listed[$pf['id']] = true;
            }
        }
        if ($P !== null) {
            $listed += self::impliedKinds($P);
        }
        $firstThing = null;         // the first item or part the text names
        $intro = false;             // a clause that names the item has already ended
        $named = false;             // … because something that names it was read
        $partly = [];               // element index => that thing is only partly there
        $goneAt = [];               // element index => that thing is said to be missing
        $cue = null;                // ['kind' => digit|size|id|name, 'ttl' => int, …]
        $spent = null;              // the cue the last fact used up: "size 42 or 43" repeats it
        $altFrom = null;            // the fact before a pending "or"
        $altTtl = 0;
        $altSoft = false;           // … or before a pending "maybe"
        $shape = 0;                 // "shaped like a …": the next thing named is a motif
        $skip = -1;
        $lastNum = null;            // [index of the last element of the number read last, its fact key]
        $lastShort = null;          // the same for a short group of letters: "ab ng"
        $runs = 0;                  // numbers written one after another form a run: "40 41 42"

        $classOf = static function (?array $e) use ($lx): ?string {
            return ($e !== null && $e['t'] === 'concept') ? $lx['concept'][$e['id']]['class'] : null;
        };
        $hasModel = false;          // the text names a maker or a model somewhere
        foreach ($E as $x) {
            if (in_array($classOf($x), ['family', 'brand'], true)) {
                $hasModel = true;
                break;
            }
        }
        $emit = function (array $f, int $k, ?string $by = null, ?array $words = null) use (&$facts, &$seq, &$alts, &$neg, &$negExist, &$negQual, &$negCarry, &$altFrom, &$altTtl, &$altSoft, &$spent, &$firstThing, &$named, &$partly, &$goneAt, $E, $classOf): void {
            $words ??= $E[$k]['words'] ?? [(string)($E[$k]['raw'] ?? $E[$k]['text'])];
            $isNeg = false;
            $qualified = false;
            if ($neg > 0) {
                $next = $E[$k + 1] ?? null;
                $nextClass = $classOf($next);
                // "no big scratches": the denial belongs to the noun, not to the adjective.
                // ("not the original charger" only denies that it is the original one.)
                $defer = $negExist && $f['class'] === 'adj' && $next !== null
                    && (in_array($nextClass, self::COUNTABLE, true) || $next['t'] === 'word');
                if (!$defer && $negExist && in_array($f['class'], ['color', 'material', 'shape', 'size', 'position'], true)
                    && self::thingAfter($E, $k) !== null) {
                    $negQual = true;
                    return;         // "no red sticker": the sticker is denied, and its colour says nothing
                }
                if (!$defer && $next !== null && !MeuSearchNormalizer::hasArabic((string)($E[$k]['raw'] ?? ''))) {
                    // English puts the thing last: in "no deep scratches" and "no phone case" the
                    // word in front only says which scratches, which case. It is not denied
                    // itself, and it is no fact about the item.
                    $unknown = $f['kind'] === 'token' && in_array($f['class'], ['word', 'short'], true);
                    $noun = $f['kind'] === 'concept' && in_array($f['class'], ['item', 'part'], true);
                    if (($unknown && $negExist && in_array($nextClass, self::COUNTABLE, true))
                        || ($noun && in_array($nextClass, ['item', 'part'], true))) {
                        return;
                    }
                }
                if (!$defer) {
                    $isNeg = true;
                    $neg = 0;
                    $qualified = $negQual;
                    $negQual = false;
                }
            }
            $negCarry = $isNeg;
            $spent = $by;
            $key = $f['key'];
            if ($f['kind'] === 'concept' && in_array($f['class'], ['item', 'part', 'family', 'brand'], true)) {
                $named = true;
                if ($firstThing === null && $f['class'] !== 'brand' && $f['class'] !== 'family') {
                    $firstThing = $key;
                }
            }
            if (isset($facts[$key])) {
                if ($facts[$key]['neg'] !== $isNeg) {
                    if ($isNeg && $qualified) {
                        // "a red sticker, no blue sticker": the sticker is still there
                    } elseif (!$isNeg && !empty($facts[$key]['qneg'])) {
                        $facts[$key]['neg'] = false;        // "no blue sticker, but a red sticker"
                        $facts[$key]['qneg'] = false;
                    } else {
                        $facts[$key]['mixed'] = true;
                    }
                }
                if (!empty($f['req'])) {
                    $facts[$key]['req'] = true;
                }
                if ($f['class'] === 'variant' && $facts[$key]['class'] === 'adj') {
                    foreach (['class', 'group', 'x'] as $p) {
                        $facts[$key][$p] = $f[$p];
                    }
                }
                $facts[$key]['w'] = max($facts[$key]['w'], $f['w']);
                $facts[$key]['src'][] = $words;
            } else {
                $facts[$key] = ['neg' => $isNeg, 'qneg' => $isNeg && $qualified] + $f + ['mixed' => false, 'req' => false, 'id' => null, 'group' => null,
                                                         'role' => null, 'noun' => null, 'value' => null, 'script' => null,
                                                         'some' => false, 'story' => false, 'gone' => false, 'state' => false,
                                                         'run' => 0, 'shape' => null, 'for' => [], 'says' => false,
                                                         'fits' => false, 'tone' => null];
                $facts[$key]['src'] = [$words];
            }
            if (isset($partly[$k])) {
                $facts[$key]['some'] = true;
            }
            if (isset($goneAt[$k])) {
                $facts[$key]['gone'] = true;
            }
            if ($f['kind'] === 'concept' && ($f['class'] === 'part' || $f['class'] === 'item') && self::hasCondition($E, $k)) {
                $facts[$key]['state'] = true;           // "the button is cut off": about its condition
            }
            if ($altFrom !== null && $altFrom !== $key) {
                $alts[] = [$altFrom, $key, $altSoft];
            }
            $altFrom = null;
            $altTtl = 0;
            $seq[] = [$k, $key];
        };
        // short groups of letters written one after another form a run, like numbers: "ab ng"
        $shortRun = function (int $from, int $to, array &$f) use (&$lastShort, &$runs, &$facts, $E): void {
            $run = null;
            if ($lastShort !== null && isset($facts[$lastShort[1]])) {
                $gap = $from - $lastShort[0];
                $between = $gap === 2 ? $E[$from - 1] : null;
                if ($gap === 1 || ($between !== null && (in_array($between['t'], ['alt', 'brk'], true)
                    || ($between['t'] === 'stop' && in_array($between['raw'], ['and', 'و'], true))))) {
                    $run = $facts[$lastShort[1]]['run'];
                }
            }
            $f['run'] = $run ?: ++$runs;
            $lastShort = [$to, $f['key']];
        };
        $tick = static function (?array $c): ?array {
            if ($c === null) {
                return null;
            }
            $c['ttl']--;
            return $c['ttl'] > 0 ? $c : null;
        };
        // "charger missing", "the cap is gone", "ناقصه الشاحن": the thing is not there — the
        // same fact as "no charger" — so the thing it is said of is marked as gone. Returns
        // true when the word tells the story of the loss and adds no mark of its own, false
        // when it is a mark on the item, and null when it is not said of a thing at all.
        $absent = function (int $k, bool $mayPrecede, bool $needsLink) use (&$facts, &$firstThing, &$intro, &$partly, &$goneAt, $E, $listed): ?bool {
            [$what, $j, $oneOfThem] = self::absence($E, $k, $mayPrecede, $needsLink);
            if ($what === 'none') {
                return null;                            // not said of a thing
            }
            $key = 'c:' . $E[$j]['id'];
            if (isset($listed[$E[$j]['id']]) && !$oneOfThem) {
                // "my wallet is missing": how it was lost. "LEFT earbud missing", "one earbud
                // missing" is about the item: part of it is not there.
                return true;
            }
            // Said of the first thing a text names it may be the same story, or may not:
            // that is left open, and fits whatever the other text says.
            $story = !$intro && ($j > $k ? $firstThing === null : $firstThing === $key);
            if ($what === 'some' || $story) {
                $partly[$j] = true;                     // "one button is missing": the buttons are still there
                if (isset($facts[$key])) {
                    $facts[$key]['some'] = true;
                }
            } else {
                $goneAt[$j] = true;
                if (isset($facts[$key])) {
                    $facts[$key]['gone'] = true;
                }
            }
            return false;
        };

        for ($k = 0; $k < $n; $k++) {
            if ($k <= $skip) {
                continue;
            }
            $e = $E[$k];
            if ($altFrom !== null && --$altTtl < 0) {
                $altFrom = null;
            }

            $rawE = (string)$e['raw'];
            $lenE = mb_strlen($rawE, 'UTF-8');
            $oneWord = $e['i'] === $e['j'] && !in_array($e['t'], ['num', 'comp', 'code', 'inits', 'brk'], true)
                && preg_match('/^\p{L}+$/u', $rawE) === 1;
            $beside = $cue !== null && !empty($cue['clean']) && ($cue['at'] ?? -9) === $k - 1;

            // "Building L", "Gate B", "قاعة ج": a letter after a place says where it was.
            $before = $E[$k - 1] ?? null;
            if ($oneWord && $lenE === 1 && $before !== null && $before['t'] === 'concept' && isset($lx['numberedPlace'][$before['id']])) {
                continue;
            }

            // Initials are whatever stands where initials stand, even when the letters spell
            // a word this lexicon knows ("IT", "AM", "HP", "حرف و"):
            if ($oneWord && $lenE <= 3) {
                $idCue = $cue !== null && $cue['kind'] === 'id';
                $as = false;
                if ($idCue && !empty($e['caps'])) {
                    $as = true;                             // capitals written as capitals, after the cue
                } elseif ($idCue && $beside && !empty($e['cap1'])) {
                    $as = !self::isPronounHere($E, $k);     // "engraved A inside" — not "the initials I wrote"
                } elseif ($idCue && $beside && !empty($cue['letters'])) {
                    // right after the word for letters: "initials am", "the letter a", "حرف ب"
                    $as = $lenE === 1 ? !empty($cue['one']) : !isset($lx['cueFollowers'][$rawE]);
                } elseif (!$idCue && !empty($e['caps']) && $e['t'] !== 'concept' && self::idCueFollows($E, $k)) {
                    $as = true;                             // "AM engraved on it"
                }
                if ($as) {
                    $e = ['t' => 'word', 'text' => $rawE, 'i' => $e['i'], 'j' => $e['j'], 'raw' => $rawE, 'ident' => true];
                }
            }
            // A name is whatever stands where a name stands, even when the letters spell a
            // word this lexicon knows: "اسم سلمى" is Salma, not a staircase; "the name May".
            $nameCue = $cue !== null && $cue['kind'] === 'name' && !empty($cue['clean']);
            if ($nameCue && $e['t'] === 'concept' && $e['i'] === $e['j'] && self::readsAsName($e)) {
                $e = ['t' => 'word', 'text' => $rawE, 'i' => $e['i'], 'j' => $e['j'], 'raw' => $rawE];
            } elseif ($oneWord && $lenE >= 2 && !in_array($e['t'], ['word', 'concept'], true) && empty($e['conj'])
                && self::mayBeName($E, $k)) {
                if ($nameCue && $beside) {
                    $e = ['t' => 'word', 'text' => $rawE, 'i' => $e['i'], 'j' => $e['j'], 'raw' => $rawE];
                } elseif ($e['t'] === 'stop' && !isset($facts['t:' . $rawE])) {
                    // Anywhere else it stays filler — but filler that can still confirm a
                    // recorded name: "مكتوب عليها ليلى", "it has May on it". It weighs
                    // nothing and costs nothing on its own.
                    $facts['t:' . $rawE] = ['key' => 't:' . $rawE, 'kind' => 'token', 'class' => 'filler', 'text' => $rawE,
                                            'w' => 0.0, 'x' => 0.0, 'neg' => false, 'mixed' => false, 'req' => false, 'id' => null,
                                            'group' => null, 'role' => null, 'noun' => null, 'value' => null,
                                            'script' => MeuSearchNormalizer::hasArabic($rawE) ? 'ar' : 'la', 'some' => false,
                                            'story' => false, 'gone' => false, 'state' => false, 'run' => 0, 'shape' => null,
                                            'for' => [], 'says' => false];
                }
            }

            switch ($e['t']) {
                case 'brk':
                    $neg = 0;
                    $negCarry = false;
                    $shape = 0;
                    $intro = $intro || $named;
                    break;

                case 'stop':
                    // "الشاشة ما هي مكسورة": said of a thing, "ما هي" denies what follows.
                    // ("ما هو لون الغلاف؟" asks; it denies nothing.)
                    if ($e['raw'] === 'ما' && in_array($E[$k + 1]['raw'] ?? '', ['هي', 'هو', 'هم', 'كان', 'كانت'], true)
                        && in_array($classOf($E[$k - 1] ?? null), ['part', 'item'], true)
                        && in_array($classOf($E[$k + 2] ?? null), ['mark', 'adj', 'color', 'material', 'shape'], true)) {
                        $neg = 4;
                        $negExist = false;
                        $negSubj = false;
                        $skip = $k + 1;
                        break;
                    }
                    if ($neg > 0) {
                        $t = $e['text'];
                        // "nothing IS broken": the verb belongs to the denial
                        $ends = isset($lx['negExempt'][$t]) || (isset($lx['negCancel'][$t]) && !($negSubj && isset($lx['links'][$t])));
                        if ($t === 'its' && self::thingAfter($E, $k) !== null) {
                            $ends = false;              // "without its cap" — "no, its red" is another sentence
                        }
                        $neg = $ends ? 0 : $neg - 1;
                    }
                    if ($shape > 0) {
                        $shape--;
                    }
                    $cue = $tick($cue);
                    if ($cue !== null && ($cue['at'] ?? -9) === $k - 1 && isset($lx['links'][$e['text']])) {
                        $cue['at'] = $k;                // "the initials ARE …", "the letter IS …"
                    }
                    break;

                case 'neg':
                    if ($e['raw'] === 'no' && ($E[$k + 1]['t'] ?? '') === 'num') {
                        $cue = ['kind' => 'digit', 'ttl' => 2];         // "tag no 12": a number, not a denial
                        break;
                    }
                    if ($e['text'] === 'غير' && isset($E[$k + 1]) && $E[$k + 1]['t'] === 'concept' && self::isDefinite($E[$k + 1])) {
                        break;                          // "غير الكفر في ستيكر": besides the cover — which is there
                    }
                    if (self::tellsOfLoss($E, $k, $listed)) {
                        $skip = $k + 1;                 // "I can't find my red wallet": how it was lost
                        break;
                    }
                    // "القلم مش معه", "the charger is not included": said after a thing, it
                    // is not there — the same as "missing"
                    $after = $E[$k + 1] ?? null;
                    $span = 0;
                    if ($after !== null && in_array($after['t'], ['stop', 'word'], true)) {
                        if (isset($lx['presence'][$after['text']]) || isset($lx['presence'][$after['raw']])) {
                            $span = 1;
                        } elseif ($after['text'] === 'with' && in_array($E[$k + 2]['text'] ?? '', ['it', 'them'], true)) {
                            $span = 2;
                        }
                    }
                    $gone = $span > 0 ? $absent($k, false, false) : null;
                    if ($gone !== null) {
                        if ($gone === false) {
                            $emit(self::conceptFact('mark.missing', 'missing'), $k);
                        }
                        $skip = $k + $span;
                        break;
                    }
                    $neg = 4;
                    $negExist = isset($lx['negExist'][$e['text']]);
                    $negSubj = isset($lx['negSubject'][$e['text']]);
                    $negQual = false;
                    break;

                case 'alt':
                    if (!$negCarry && $e['text'] === 'ولا') {
                        // Between two values of one attribute it is "or": "اسود ولا ازرق", "13 ولا
                        // 14". Anywhere else it is "not (even) a": "ولا خدش", "ما فيه ولا خدش".
                        $last = $seq !== [] ? $seq[count($seq) - 1] : null;
                        $prevF = null;
                        if ($lastNum !== null && $lastNum[0] === $k - 1) {
                            $prevF = $facts[$lastNum[1]] ?? null;
                        } elseif ($last !== null && $last[0] === $k - 1) {
                            $prevF = $facts[$last[1]] ?? null;
                        }
                        $nx = $E[$k + 1] ?? null;
                        $alike = false;
                        if ($prevF !== null && $nx !== null) {
                            $models = ['brand', 'family', 'variant'];
                            $nc = $classOf($nx);
                            if ($prevF['kind'] === 'number') {
                                $alike = in_array($nx['t'], ['num', 'comp', 'numword'], true);
                            } elseif ($prevF['kind'] === 'concept') {
                                $alike = $nc !== null && ($nc === $prevF['class']
                                    || (in_array($nc, $models, true) && in_array($prevF['class'], $models, true)));
                            } else {
                                $alike = in_array($nx['t'], ['word', 'code', 'inits'], true);
                            }
                        }
                        if (!$alike) {
                            $neg = 4;
                            $negExist = true;
                            $negSubj = false;
                            $negQual = false;
                            break;
                        }
                    }
                    if ($negCarry) {
                        $neg = 4;                       // "no scratches or dents"
                    } elseif ($seq !== []) {
                        $altFrom = $seq[count($seq) - 1][1];
                        $altTtl = 4;
                        $altSoft = !empty($e['soft']);
                        if ($spent !== null) {
                            $cue = ['kind' => $spent, 'ttl' => 2];      // "size M or L": L is a size too
                        }
                    }
                    break;

                case 'dcue':
                    $cue = ['kind' => 'digit', 'ttl' => 4, 'last' => isset($lx['lastWords'][(string)$e['raw']])];
                    break;

                case 'scue':
                    $cue = ['kind' => 'size', 'ttl' => 2];
                    break;

                case 'pcue':
                    $shape = 3;
                    break;

                case 'gone':
                    // "the cap is gone", "الغطاء ضايع": a part of the item is not there. Anywhere
                    // else the word tells how the item was lost, which describes nothing.
                    if ($absent($k, false, true) === false) {
                        $emit(self::conceptFact('mark.missing', (string)$e['text']), $k);
                    }
                    $cue = $tick($cue);
                    break;

                case 'unit':
                case 'unitglued':
                case 'month':
                case 'ram':
                    $cue = $tick($cue);
                    break;                              // meaningless without the number beside it

                case 'ordinal':
                case 'ordword':
                    // "8th edition", "first page", "الطبعة الثامنة": a label. Anywhere else, filler.
                    $noun = self::labelled($E, $k, true);
                    if ($noun !== null) {
                        $emit(self::numberFact((string)($e['v'] ?? $e['text']), 'label', $noun), $k);
                    }
                    $cue = $tick($cue);
                    break;

                case 'numword':
                    $noun = self::countedNoun($E, $k);
                    if ($noun !== null) {
                        $emit(self::numberFact((string)$e['v'], 'count', $noun), $k);
                    }
                    break;

                case 'num':
                case 'comp':
                    [$fact, $used] = self::readNumber($E, $k, $cue, $listed);
                    $skip = $k + $used;
                    if ($fact === null) {
                        $cue = $tick($cue);
                        break;
                    }
                    $by = null;
                    if (in_array($cue['kind'] ?? '', ['digit', 'size', 'id'], true)) {
                        $by = $cue['kind'];
                        $cue = null;
                    }
                    if ($fact['role'] === 'plain' && $altFrom !== null && ($facts[$altFrom]['kind'] ?? '') === 'number'
                        && !in_array($facts[$altFrom]['role'], ['plain', 'comp'], true)) {
                        // "15 or 14": the second number is the same kind of thing as the first
                        $fact = self::numberFact((string)$fact['value'], $facts[$altFrom]['role'], $facts[$altFrom]['noun']);
                    }
                    // A number written straight after another — "13 12", "40 41 42", "13 or 14",
                    // "11, 12, 13" — is one more value for the same thing.
                    $before = ($lastNum !== null && isset($facts[$lastNum[1]])) ? $facts[$lastNum[1]] : null;
                    $beside = $before !== null && $lastNum[0] === $k - 1;
                    $listed2 = $before !== null && $lastNum[0] === $k - 2 && in_array($E[$k - 1]['t'], ['alt', 'brk'], true);
                    if ($beside && $fact['role'] === 'plain' && !in_array($before['role'], ['plain', 'comp'], true)) {
                        $fact = self::numberFact((string)$fact['value'], $before['role'], $before['noun']);
                    }
                    $fact['run'] = ($beside || $listed2) ? $before['run'] : ++$runs;
                    $lastNum = [$k + $used, $fact['key']];
                    if ($altFrom !== null && ($facts[$altFrom]['kind'] ?? '') === 'number' && empty($facts[$altFrom]['req'])
                        && in_array($facts[$altFrom]['role'], ['plain', 'id', 'year'], true)
                        && !in_array($fact['role'], ['plain', 'id', 'year', 'comp', 'count', 'label'], true)) {
                        // "10000 or 20000 mAh": the first number is a capacity too, so the
                        // pair is two values for one attribute and not two unrelated numbers
                        $old = $facts[$altFrom];
                        $as = self::numberFact((string)$old['value'], $fact['role'], $fact['noun']);
                        if (!isset($facts[$as['key']])) {
                            unset($facts[$altFrom]);
                            $facts[$as['key']] = $as + $old;
                            foreach ($seq as $si => $entry) {
                                if ($entry[1] === $altFrom) {
                                    $seq[$si][1] = $as['key'];
                                }
                            }
                            foreach ($alts as $ai => $pairOf) {
                                $alts[$ai] = [$pairOf[0] === $altFrom ? $as['key'] : $pairOf[0], $pairOf[1] === $altFrom ? $as['key'] : $pairOf[1], $pairOf[2]];
                            }
                            $altFrom = $as['key'];
                        }
                    }
                    $emit($fact, $k, $by);
                    break;

                case 'inits':
                    // "N.G.", "م.ع": dotted letters are initials with or without a cue, and
                    // initials are an exact, required identifier
                    $emit(self::tokenFact((string)$e['text'], 'ident'), $k, 'id');
                    $cue = ($cue['kind'] ?? '') === 'id' ? ['kind' => 'id', 'ttl' => 1] : $tick($cue);
                    break;

                case 'code':
                    if ($cue !== null && ($cue['kind'] === 'digit' || $cue['kind'] === 'id')) {
                        $by = $cue['kind'];
                        $cue = $by === 'id' ? ['kind' => 'id', 'ttl' => 1] : null;
                        $emit(self::tokenFact($e['text'], 'ident'), $k, $by);
                        break;
                    }
                    $before = $E[$k - 1] ?? null;
                    if ($before !== null && $before['t'] === 'concept' && isset($lx['numberedPlace'][$before['id']])) {
                        break;                          // "room B12": where it was, not what it is
                    }
                    $model = in_array($classOf($E[$k - 1] ?? null), self::MODEL_CONTEXT, true)
                        || in_array($classOf($E[$k + 1] ?? null), ['family', 'variant'], true);
                    $emit(self::tokenFact($e['text'], 'code', $model ? 'model' : 'free'), $k);
                    $cue = $tick($cue);
                    break;

                case 'concept':
                    $id = $e['id'];
                    $class = $lx['concept'][$id]['class'];
                    if ($e['text'] === 'left' && self::leftIsVerb($E, $k)) {
                        break;                          // "I left it in the library"
                    }
                    if ($e['text'] === 'back' && isset($lx['backAfter'][$E[$k - 1]['raw'] ?? ''])) {
                        break;                          // "I want it back"
                    }
                    if ($class === 'position' && self::isWhere($E, $k)) {
                        break;                          // "at the back of the hall": where, not what
                    }
                    if ($id === 'mark.missing' && $absent($k, true, false) === true) {
                        $cue = $tick($cue);
                        break;                          // "my wallet is missing": how it was lost
                    }
                    $by = null;
                    if ($cue !== null && $cue['kind'] === 'size') {
                        if (isset($lx['cuedSizes'][$e['text']])) {
                            $id = $lx['cuedSizes'][$e['text']];         // "size small", "مقاس وسط"
                            $class = $lx['concept'][$id]['class'];
                            $by = 'size';
                        }
                        $cue = null;
                    }
                    $f = self::conceptFact($id, (string)$e['text']);
                    if ($class === 'variant' && !self::isVariantHere($E, $k, $classOf, $hasModel)) {
                        // "mini umbrella", "plus a sticker": an ordinary word here, not a model variant
                        $f = ['class' => 'adj', 'group' => null, 'w' => 0.5, 'x' => 0.25] + $f;
                    }
                    if ($shape > 0 && in_array($class, ['item', 'part', 'detail', 'place'], true)) {
                        $f['w'] = max($f['w'], 2.5);                    // "shaped like a boot": a motif
                    }
                    $shape = 0;
                    $emit($f, $k, $by);
                    // the words that announce an identifier: "engraved with the initials …"
                    $from = array_merge(in_array($cue['kind'] ?? '', ['id', 'name'], true) ? ($cue['from'] ?? []) : [], [$f['key']]);
                    if (isset($lx['idCue'][$id])) {
                        $cue = ['kind' => 'id', 'ttl' => 5, 'clean' => true, 'at' => $k, 'from' => $from,
                                'letters' => $id === 'detail.initials', 'one' => isset($lx['oneLetter'][(string)$e['text']])];
                    } elseif (isset($lx['nameCue'][$id])) {
                        $cue = ['kind' => 'name', 'ttl' => 4, 'left' => 2, 'clean' => true, 'at' => $k, 'from' => $from,
                                'req' => ($cue['kind'] ?? '') === 'id'];
                    } else {
                        $cue = $tick($cue);
                        if ($cue !== null) {
                            $cue['clean'] = false;      // something else now stands between cue and text
                        }
                    }
                    break;

                case 'word':
                    $t = (string)$e['text'];
                    $raw = (string)$e['raw'];
                    $shape = 0;
                    if (isset($lx['postNeg'][$raw]) && $seq !== [] && $seq[count($seq) - 1][0] === $k - 1) {
                        $lastKey = $seq[count($seq) - 1][1];
                        if (isset($facts[$lastKey]) && in_array($facts[$lastKey]['class'], self::COUNTABLE, true)) {
                            // "scratch free", "crack-free screen": the thing just named is denied
                            $times = count(array_filter($seq, static fn(array $q): bool => $q[1] === $lastKey));
                            if ($times > 1) {
                                $facts[$lastKey]['mixed'] = true;
                            } else {
                                $facts[$lastKey]['neg'] = true;
                            }
                            break;
                        }
                    }
                    $kind = $cue['kind'] ?? '';
                    if ($kind === 'size') {
                        $cue = null;
                        $kind = '';
                        if (isset($lx['cuedSizes'][$raw])) {
                            $emit(self::conceptFact($lx['cuedSizes'][$raw], $raw), $k, 'size');
                            break;
                        }
                    }
                    $announce = function (string $key) use (&$facts, &$cue): void {
                        foreach ($cue['from'] ?? [] as $fk) {
                            if (isset($facts[$fk])) {
                                $facts[$fk]['for'][$key] = true;    // "engraved", "initials": they announce it
                            }
                        }
                    };
                    if (($kind === 'id' || !empty($e['ident'])) && mb_strlen($raw, 'UTF-8') <= 3) {
                        // letters typed apart: "N G", "N-G", "N & G" and "N and G" are NG
                        $txt = $raw;
                        $j = $k;
                        while (mb_strlen($raw, 'UTF-8') === 1 && mb_strlen($txt, 'UTF-8') < 4) {
                            $step = 1;
                            $nx = $E[$j + 1] ?? null;
                            if ($nx !== null && $nx['t'] === 'stop' && in_array($nx['raw'], ['and', 'و'], true)
                                && (!empty($E[$j + 2]['cap1']) || MeuSearchNormalizer::hasArabic((string)($E[$j + 2]['raw'] ?? '')))) {
                                $step = 2;
                                $nx = $E[$j + 2];
                            }
                            if ($nx === null || $nx['i'] !== $nx['j'] || in_array($nx['t'], ['num', 'comp', 'code', 'inits', 'brk'], true)
                                || preg_match('/^\p{L}$/u', (string)$nx['raw']) !== 1) {
                                break;
                            }
                            $j += $step;
                            $txt .= $nx['raw'];
                        }
                        $skip = $j;
                        $f = self::tokenFact($txt, 'ident');
                        $announce($f['key']);
                        $shortRun($k, $j, $f);
                        $cue = $kind === 'id' ? ['kind' => 'id', 'ttl' => 1, 'from' => $cue['from'] ?? []] : $cue;   // a list of initials is still initials
                        $emit($f, $k, 'id', $j > $k ? mb_str_split($txt, 1, 'UTF-8') : [$raw]);
                        break;
                    }
                    if (($kind === 'id' || $kind === 'name') && !empty($cue['clean'])) {
                        // engraved or written text, a name: compared exactly. What is engraved
                        // is required; a name that is only mentioned is weighed like any detail.
                        $req = $kind === 'id' || !empty($cue['req']);
                        $left = ($cue['left'] ?? 2) - 1;
                        $f = ['req' => $req] + self::tokenFact($raw, 'name');
                        $announce($f['key']);
                        $cue = $left > 0 ? ['kind' => 'name', 'ttl' => 1, 'left' => $left, 'clean' => true, 'req' => $req,
                                            'at' => $k, 'from' => $cue['from'] ?? []] : null;
                        $emit($f, $k);
                        break;
                    }
                    $cue = $tick($cue);
                    if ($cue !== null) {
                        $cue['clean'] = false;
                    }
                    $len = mb_strlen($t, 'UTF-8');
                    // "mising": a slip in the word must not turn "charger missing" into "charger"
                    if (self::slipOf($raw, ['kind' => 'concept', 'id' => 'mark.missing'])) {
                        if ($absent($k, true, false) !== true) {
                            $emit(self::conceptFact('mark.missing', $raw), $k);
                        }
                        break;
                    }
                    // a misspelled colour, material, brand or model name
                    $near = self::nearConcept($raw) ?? ($t !== $raw ? self::nearConcept($t) : null);
                    if ($near !== null) {
                        $f = self::conceptFact($near, $t);
                        if ($f['class'] === 'variant' && !self::isVariantHere($E, $k, $classOf, $hasModel)) {
                            $f = ['class' => 'adj', 'group' => null, 'w' => 0.5, 'x' => 0.25] + $f;
                        }
                        $emit($f, $k);
                        break;
                    }
                    $f = self::tokenFact($t, $len <= 3 ? 'short' : 'word') + ['raw' => $raw];
                    // "Ahmad is written on the back", "it says Ahmad", "مكتوب عليه أحمد": written
                    // text, although nothing calls it a name
                    if ($len >= 3 && $raw === $t && (!empty($e['capd']) || MeuSearchNormalizer::hasArabic($raw))
                        && self::inTextPlace($E, $k)) {
                        $f['says'] = true;
                    }
                    if ($len <= 3 && preg_match('/^\p{L}+$/u', $t) === 1) {
                        $shortRun($k, $k, $f);
                    }
                    $emit($f, $k);
                    break;
            }
        }

        // "fx 991", "fx991 es" and "fx 991 es" beside each other can be read as one code.
        $joins = [];
        $piece = static function (array $f): ?string {
            if ($f['kind'] === 'number') {
                return preg_match('/^\d+$/', (string)$f['value']) ? (string)$f['value'] : null;
            }
            if ($f['kind'] !== 'token' || $f['neg']) {
                return null;
            }
            return ($f['class'] === 'code' || (in_array($f['class'], ['short', 'word'], true) && mb_strlen($f['text'], 'UTF-8') <= 4))
                ? (string)$f['text'] : null;
        };
        for ($i = 0, $m = count($seq); $i < $m; $i++) {
            $joined = '';
            $keys = [];
            for ($d = 0; $d < 3 && $i + $d < $m; $d++) {
                [$kd, $keyd] = $seq[$i + $d];
                $part = isset($facts[$keyd]) ? $piece($facts[$keyd]) : null;
                if ($part === null || ($d > 0 && $kd !== $seq[$i + $d - 1][0] + 1) || in_array($keyd, $keys, true)) {
                    break;
                }
                $joined .= $part;
                $keys[] = $keyd;
                if ($d > 0 && preg_match('/\p{L}/u', $joined) && preg_match('/\d/', $joined)) {
                    $joins[$joined] ??= $keys;
                }
            }
        }

        // Which thing each colour, material and side belongs to: "brown STRAP", "left SLEEVE";
        // whose maker a brand is; what a motif is on; and what "small" is said of.
        $binds = [];
        $heads = [];
        $sizes = [];
        $subject = '';              // the first item the text names: what it is about
        $isSize = static function (?array $x) use ($lx): bool {
            return $x !== null && (($x['t'] === 'concept' && $lx['concept'][$x['id']]['group'] === 'size')
                || (in_array($x['t'], ['concept', 'word'], true) && isset($lx['cuedSizes'][(string)$x['text']])));
        };
        foreach ($seq as [$k, $key]) {
            $f = $facts[$key] ?? null;
            if ($f === null || $f['kind'] !== 'concept') {
                continue;
            }
            if ($subject === '' && $f['class'] === 'item' && !$f['neg']) {
                $subject = (string)$f['id'];
            }
            if ($f['neg'] || $f['mixed']) {
                continue;
            }
            if (in_array($f['group'], self::MULTI_GROUPS, true)) {
                // '' stands for nothing in particular: "RED" in "iPhone 15 Pro Max 256G RED"
                $binds[$f['group']][self::headOf($E, $k) ?? ''][$f['id']] = true;
                if ($f['class'] === 'color') {
                    $term = (string)$E[$k]['text'];
                    $tone = isset($lx['darkShade'][$term]) ? 'dark' : (isset($lx['lightShade'][$term]) ? 'light' : null);
                    foreach ([$E[$k - 1] ?? null, $E[$k + 1] ?? null] as $x) {
                        if ($tone === null && $x !== null && $x['t'] === 'concept' && isset($lx['tones'][$x['id']])) {
                            $tone = $lx['tones'][$x['id']];
                        }
                    }
                    $facts[$key]['tone'] ??= $tone;
                }
            } elseif ($f['class'] === 'brand' || $f['class'] === 'family') {
                $head = self::headOf($E, $k);
                $heads[$key] ??= $head ?? '';
                $before = $E[$k - 1] ?? null;
                if ($before !== null && $before['t'] === 'stop' && isset($lx['determiners'][(string)$before['raw']])) {
                    $before = $E[$k - 2] ?? null;
                }
                $raw = (string)$E[$k]['raw'];
                if (($before !== null && isset($lx['forWords'][(string)$before['raw']]))
                    || (str_starts_with($raw, 'ل') && !str_starts_with((string)$E[$k]['text'], 'ل'))
                    || ($f['class'] === 'family' && $head !== null && isset($lx['accessory'][$head]))) {
                    $facts[$key]['fits'] = true;        // "for my Samsung", "iPhone charger", "شاحن لايفون"
                }
            } elseif ($f['class'] === 'design') {
                $carrier = self::carrierOf($E, $k);
                if ($carrier !== null) {
                    $binds['motif'][$carrier][$f['id']] = true;
                }
            } elseif ($f['class'] === 'adj' && isset($lx['cuedSizes'][(string)$E[$k]['text']])) {
                $sizes[] = [$lx['cuedSizes'][(string)$E[$k]['text']], self::headOf($E, $k) ?? '',
                            $isSize($E[$k - 1] ?? null) || $isSize($E[$k + 1] ?? null)];
            }
        }

        $words = [];                // every word typed, in whatever sense it was read
        foreach ($E as $el) {
            if ($el['t'] !== 'brk') {
                foreach ($el['words'] ?? [(string)($el['raw'] ?? $el['text'])] as $w) {
                    $words[self::wordKey((string)$w)] = true;
                }
            }
        }
        return ['facts' => $facts, 'alts' => $alts, 'joins' => $joins, 'binds' => $binds, 'heads' => $heads,
                'sizes' => $sizes, 'subject' => $subject, 'words' => $words,
                'norm' => MeuSearchNormalizer::normalize(strtr($text, self::DIGITS))];
    }

    /**
     * What the motif at element $k is on: the sticker in "cat sticker", "a sticker of a
     * cat" and "ملصق قطة"; the photo in "a photo of a grey cat". Null when it is on nothing
     * in particular.
     */
    private static function carrierOf(array $E, int $k): ?string
    {
        $lx = self::lexicon();
        $isCarrier = static fn(?array $x): bool => $x !== null && $x['t'] === 'concept' && isset($lx['carrier'][$x['id']]);
        if (!MeuSearchNormalizer::hasArabic((string)$E[$k]['raw']) && $isCarrier($E[$k + 1] ?? null)) {
            return $E[$k + 1]['id'];
        }
        for ($j = $k - 1, $hops = 0; $j >= 0 && $hops < 5; $j--, $hops++) {
            $x = $E[$j];
            if ($isCarrier($x)) {
                return $x['id'];
            }
            $passes = in_array($x['t'], ['stop', 'pcue'], true)
                || ($x['t'] === 'concept' && in_array($lx['concept'][$x['id']]['class'], ['color', 'adj', 'shape'], true));
            if (!$passes) {
                break;
            }
        }
        return null;
    }

    /** @return array<string,mixed> a lexicon concept as a fact */
    private static function conceptFact(string $id, string $text): array
    {
        $c = self::lexicon()['concept'][$id];
        return ['key' => 'c:' . $id, 'kind' => 'concept', 'id' => $id, 'class' => $c['class'],
                'group' => $c['group'], 'w' => $c['w'], 'x' => $c['x'], 'text' => $text];
    }

    /**
     * The thing an attribute at element $k describes: the strap in "brown leather strap",
     * "the strap is brown" and "سير جلد بني". Null when it describes the item as a whole.
     *
     * English puts the thing last in its phrase and Arabic puts it first, so the search
     * runs forwards for a Latin word and backwards for an Arabic one, and never leaves the
     * phrase the attribute stands in.
     */
    private static function headOf(array $E, int $k): ?string
    {
        $lx = self::lexicon();
        $isHead = static function (array $e) use ($lx): bool {
            return $e['t'] === 'concept'
                && (in_array($lx['concept'][$e['id']]['class'], self::HEAD_CLASSES, true) || isset($lx['headsExtra'][$e['id']]));
        };
        $inPhrase = static function (array $e) use ($lx): bool {
            return match ($e['t']) {
                'concept' => in_array($lx['concept'][$e['id']]['class'], self::IN_PHRASE, true),
                'num', 'code', 'unit', 'unitglued', 'word', 'ordinal', 'ram', 'inits' => true,
                default => false,
            };
        };
        $isLink = static fn(array $e): bool => $e['t'] === 'stop' && isset($lx['links'][$e['text']]);

        // A word the lexicon does not know can still be the thing described — "red lining",
        // "البطانة حمراء" — when nothing better stands in the phrase.
        $asWord = static fn(array $e): ?string => $e['t'] === 'word' ? 't:' . $e['text'] : null;
        // A side can be the thing described when nothing else is: "black leather BOTTOM",
        // "blue inside". (Not for a side itself — "bottom left" is one place.)
        $isSide = static fn(?array $e): bool => $e !== null && $e['t'] === 'concept' && $lx['concept'][$e['id']]['class'] === 'position';
        $sides = !$isSide($E[$k]);

        if (MeuSearchNormalizer::hasArabic((string)$E[$k]['raw'])) {
            $head = null;
            $word = null;
            $side = null;
            for ($j = $k - 1; $j >= 0; $j--) {
                $e = $E[$j];
                if ($isHead($e)) {
                    // "بالمقبض خيط أحمر": the string is red, not the handle. A noun with the
                    // article, or one in the other script, does not continue the compound.
                    if ($head !== null && (self::isDefinite($e) || !MeuSearchNormalizer::hasArabic((string)$e['raw']))) {
                        break;
                    }
                    $head = $e['id'];                   // "ملصق قلب أحمر": the sticker, not the heart
                    if (self::startsOwnPhrase($e)) {
                        break;                          // "شنطة سحابها احمر": the zipper, not the bag
                    }
                } elseif ($head === null && $e['t'] === 'stop' && $e['text'] === 'من' && $isSide($E[$j + 1] ?? null)) {
                    continue;                           // "البطانة من جوا صفرا": the lining, seen from inside
                } elseif ($head !== null || (!$isLink($e) && !$inPhrase($e))) {
                    break;
                } else {
                    $word ??= $asWord($e);
                    if ($isSide($e)) {
                        $side ??= $e['id'];
                    }
                }
                if (!empty($e['conj'])) {
                    break;                              // "و…" opens a new part of the sentence
                }
            }
            return $head ?? $word ?? ($sides ? $side : null);
        }
        $head = null;
        $word = null;
        $side = null;
        for ($j = $k + 1; isset($E[$j]); $j++) {
            if ($isHead($E[$j])) {
                $head = $E[$j]['id'];                   // "red heart sticker": the sticker
            } elseif ($head !== null || !$inPhrase($E[$j])) {
                break;
            } else {
                $word = $asWord($E[$j]) ?? $word;
                if ($isSide($E[$j])) {
                    $side = $E[$j]['id'];
                }
            }
        }
        if ($head !== null || $word !== null || ($sides && $side !== null)) {
            return $head ?? $word ?? $side;
        }
        for ($j = $k - 1; $j >= 0; $j--) {              // "the strap is dark brown"
            $e = $E[$j];
            if ($isHead($e)) {
                return $e['id'];
            }
            $skippable = $isLink($e) || ($e['t'] === 'concept'
                && in_array($lx['concept'][$e['id']]['class'], ['color', 'material', 'adj', 'position'], true));
            if (!$skippable) {
                return $asWord($e);
            }
        }
        return null;
    }

    /**
     * What an absence word at element $k ("missing", "ناقص", "gone", "ضايع") says, and of
     * which element.
     *
     *   of    that thing is not there: "charger missing", "the lid is gone", "القلم ناقص",
     *         "غطاها ضايع", and named after the word, "missing its cap", "ناقصه الشاحن"
     *   some  part of a set is gone and the thing is still there: "one button is missing",
     *         "left earbud missing", "F5 key missing", "pages missing", "ناقصها زر"
     *   none  the word stands on its own, or tells how the item was lost
     *
     * Only a part or an accessory can be absent in this sense, and only when it is one
     * definite thing: a count, a side, a plural or an Arabic noun without the article
     * leaves it open whether any of it remains, and is read as "some".
     *
     * @param bool $mayPrecede the word may stand before the thing ("missing its cap"); "gone"
     *                         and "not there" only follow it
     * @param bool $needsLink  "lost" and "gone" count only as "the cap IS gone" or after an
     *                         Arabic noun with the article — "card lost yesterday" is the story
     * @return array{0: string, 1: int, 2: bool} what is said ('of' the thing, 'some' of it,
     *         'none'), the element it is said of, and whether a side or a count says outright
     *         that it is one of several
     */
    private static function absence(array $E, int $k, bool $mayPrecede, bool $needsLink): array
    {
        $lx = self::lexicon();
        $classOf = static fn(?array $x): ?string => ($x !== null && $x['t'] === 'concept') ? $lx['concept'][$x['id']]['class'] : null;
        $isThing = static fn(?array $x): bool => in_array($classOf($x), ['part', 'item'], true);
        $isSide = static fn(?array $x): bool => $x !== null && $x['t'] === 'concept' && $lx['concept'][$x['id']]['group'] === 'side';
        $isMod = static fn(?array $x): bool => in_array($classOf($x), ['color', 'adj', 'material', 'shape', 'position'], true);
        $counts = static fn(?array $x): bool => $x !== null && (in_array($x['t'], ['numword', 'num'], true)
            || (in_array($x['t'], ['stop', 'word'], true) && isset($lx['someOf'][$x['text']])));
        // one definite thing, or an open number of them?
        $open = static function (array $thing): bool {
            $raw = (string)$thing['raw'];
            if (MeuSearchNormalizer::hasArabic($raw)) {
                // definite with the article ("القلم") or with "its" ("غطاها"); open without ("زر ناقص")
                $its = !str_ends_with($raw, (string)$thing['text']) && preg_match('/(?:ها|هم|هن|نا|ه|ي|ك)$/u', $raw) === 1;
                return !self::isDefinite($thing) && !$its;
            }
            return str_ends_with($raw, 's') && !str_ends_with($raw, 'ss');     // "pages missing"
        };
        // "F5 key", "3 buttons": one named out of several, or a number of them
        $oneOf = static fn(?array $x): bool => $x !== null && in_array($x['t'], ['code', 'num', 'numword', 'ordinal', 'ordword', 'inits'], true);

        if ($mayPrecede) {
            // "missing its cap", "missing the left earbud", "ناقصه الشاحن"
            $j = $k + 1;
            $some = false;
            while (isset($E[$j]) && $E[$j]['t'] === 'stop' && isset($lx['determiners'][$E[$j]['text']])) {
                $some = $some || isset($lx['someOf'][$E[$j]['text']]);
                $j++;
            }
            if (isset($E[$j]) && in_array($E[$j]['t'], ['numword', 'num'], true)) {
                $some = true;
                $j++;
            }
            while ($isMod($E[$j] ?? null)) {
                $some = $some || $isSide($E[$j]);
                $j++;
            }
            if ($isThing($E[$j] ?? null)) {
                return [($some || $open($E[$j])) ? 'some' : 'of', $j, $some];
            }
        }

        // "charger missing", "the lid is gone", "مفتاح واحد ناقص"
        $j = $k - 1;
        $some = false;
        $linked = false;
        for (; $j >= 0; $j--) {
            $x = $E[$j];
            if ($x['t'] === 'stop' && (isset($lx['links'][$x['text']]) || isset($lx['someOf'][$x['text']]))) {
                $linked = $linked || isset($lx['links'][$x['text']]);
                $some = $some || isset($lx['someOf'][$x['text']]);
            } elseif ($oneOf($x)) {
                $some = true;                           // "زر F5 ناقص": which one of them
            } else {
                break;
            }
        }
        if ($j < 0 || !$isThing($E[$j])) {
            return ['none', -1, false];
        }
        $arabic = MeuSearchNormalizer::hasArabic((string)$E[$j]['raw']);
        if ($needsLink && !($arabic ? !$open($E[$j]) : $linked)) {
            return ['none', -1, false];                 // "card lost yesterday": the story, not the item
        }
        for ($i = $j - 1; $i >= 0 && $isMod($E[$i]); $i--) {
            $some = $some || $isSide($E[$i]);
        }
        $some = $some || $counts($E[$i] ?? null) || $oneOf($E[$i] ?? null);
        return [($some || $open($E[$j])) ? 'some' : 'of', $j, $some];
    }

    /**
     * Is the thing at element $k described by its condition — "the button is cut off",
     * "broken zipper", "الزر مقطوع" — and not simply said to be there ("with its charger")?
     * A mark or a word this lexicon does not know, right beside the thing, is taken as one.
     */
    private static function hasCondition(array $E, int $k): bool
    {
        $lx = self::lexicon();
        $passes = static function (array $x) use ($lx): bool {
            if ($x['t'] === 'stop') {
                return isset($lx['links'][$x['text']]);
            }
            return $x['t'] === 'concept' && in_array($lx['concept'][$x['id']]['class'], ['color', 'adj', 'material', 'shape', 'position', 'size'], true);
        };
        $tells = static fn(array $x): bool => $x['t'] === 'word' || $x['t'] === 'gone'
            || ($x['t'] === 'concept' && $lx['concept'][$x['id']]['class'] === 'mark');
        foreach ([1, -1] as $step) {
            for ($j = $k + $step, $hops = 0; isset($E[$j]) && $hops < 4; $j += $step, $hops++) {
                if ($tells($E[$j])) {
                    return true;
                }
                if (!$passes($E[$j])) {
                    break;
                }
            }
        }
        return false;
    }

    /**
     * "I can't find my red wallet", "haven't seen my keys since Monday", "مش لاقي شنطتي":
     * the owner telling how the item was lost — nothing is denied. It has to be the item
     * itself that cannot be found: "can't see ANY logo" and "can't find my NAME on it"
     * deny the logo and the name.
     *
     * @param array<string,bool> $listed the kinds of thing the listing itself names
     */
    private static function tellsOfLoss(array $E, int $k, array $listed): bool
    {
        $lx = self::lexicon();
        $verb = $E[$k + 1] ?? null;
        if ($verb === null || !isset($lx['findVerbs'][(string)$verb['raw']])) {
            return false;
        }
        $j = $k + 2;
        $mine = false;
        $det = $E[$j] ?? null;
        if ($det !== null && $det['t'] === 'stop') {
            if (isset($lx['mine'][(string)$det['raw']])) {
                $mine = true;
            } elseif (!in_array($det['raw'], ['the', 'this', 'that'], true)) {
                return false;
            }
            $j++;
        }
        for ($hops = 0; isset($E[$j]) && $hops < 5; $j++, $hops++) {
            $x = $E[$j];
            if ($x['t'] === 'word') {
                continue;
            }
            if ($x['t'] !== 'concept') {
                break;
            }
            $class = $lx['concept'][$x['id']]['class'];
            if ($class === 'item') {
                $raw = (string)$x['raw'];
                $own = $mine || (MeuSearchNormalizer::hasArabic($raw) && $raw !== (string)$x['text'] && str_ends_with($raw, 'ي'));
                return $own || isset($listed[$x['id']]);
            }
            if (in_array($class, ['part', 'detail', 'mark', 'design'], true)) {
                return false;
            }
            if ($mine && in_array($class, ['family', 'brand'], true)) {
                return true;                            // "can't find my iPhone"
            }
        }
        return $mine;
    }

    /** The thing an attribute at element $k describes when it is named right after it ("red STICKER"), or null. */
    private static function thingAfter(array $E, int $k): ?string
    {
        $lx = self::lexicon();
        for ($j = $k + 1, $hops = 0; isset($E[$j]) && $hops <= 3; $j++, $hops++) {
            if ($E[$j]['t'] !== 'concept') {
                return null;
            }
            $class = $lx['concept'][$E[$j]['id']]['class'];
            if (in_array($class, self::COUNTABLE, true)) {
                return $E[$j]['id'];
            }
            if (!in_array($class, ['color', 'adj', 'material', 'shape', 'position', 'size'], true)) {
                return null;
            }
        }
        return null;
    }

    /**
     * Is a word the lexicon knows, standing right after "name" / "اسم", really the name?
     *
     * Yes when the lexicon only reached it by cutting an ending off ("سلمى" read as "سلم",
     * stairs), and when it is a motif word people are named after ("قمر", "وردة", "Rose").
     * No for what naturally follows the word "name": "name written", "name tag", "اسم
     * الشركة", "الاسم بالأحمر" — and never for a brand, which is the brand's name.
     */
    private static function readsAsName(array $e): bool
    {
        $class = self::lexicon()['concept'][$e['id']]['class'];
        if (in_array($class, ['mark', 'position', 'part', 'item', 'detail', 'brand', 'family', 'variant'], true)) {
            return false;
        }
        $raw = (string)$e['raw'];
        $text = (string)$e['text'];
        if ($raw === $text) {
            return $class === 'design';
        }
        // an ending was cut, not only an attached particle or the article ("بالأحمر")
        return MeuSearchNormalizer::hasArabic($raw) && !str_ends_with($raw, $text);
    }

    /** Is the capital "I" at element $k the pronoun ("the initials I wrote") and not a letter ("engraved I inside")? */
    private static function isPronounHere(array $E, int $k): bool
    {
        if ($E[$k]['raw'] !== 'i') {
            return false;
        }
        $next = $E[$k + 1] ?? null;
        if ($next === null || $next['t'] === 'brk') {
            return false;
        }
        if ($next['t'] === 'concept') {
            return self::lexicon()['concept'][$next['id']]['class'] === 'mark';     // "I engraved", "I wrote"
        }
        return !($next['t'] === 'stop' && in_array($next['raw'], ['on', 'in', 'at', 'and', 'or', 'with', 'of'], true));
    }

    /** Does a word that announces initials follow element $k directly: "AM engraved", "NG is engraved"? */
    private static function idCueFollows(array $E, int $k): bool
    {
        $lx = self::lexicon();
        $next = $E[$k + 1] ?? null;
        if ($next !== null && $next['t'] === 'stop' && isset($lx['links'][$next['text']])) {
            $next = $E[$k + 2] ?? null;
        }
        return $next !== null && $next['t'] === 'concept' && isset($lx['idCue'][$next['id']]);
    }

    /**
     * Does element $k stand where written text stands: "written X", "مكتوب عليه X",
     * "it says X", "X is written", "X engraved"?
     */
    private static function inTextPlace(array $E, int $k): bool
    {
        $lx = self::lexicon();
        $isMark = static fn(?array $x): bool => $x !== null && $x['t'] === 'concept' && isset($lx['textMark'][$x['id']]);
        $isStop = static fn(?array $x, string $set): bool => $x !== null && $x['t'] === 'stop' && isset($lx[$set][(string)$x['raw']]);
        $prev = $E[$k - 1] ?? null;
        if ($isMark($prev) || $isStop($prev, 'textCue')) {
            return true;
        }
        if ($isStop($prev, 'onIt') && $isMark($E[$k - 2] ?? null)) {
            return true;
        }
        $next = $E[$k + 1] ?? null;
        return $isMark($next) || ($isStop($next, 'links') && $isMark($E[$k + 2] ?? null));
    }

    /**
     * May the filler word at element $k be a name? Yes when it only LOOKS like filler — a
     * particle or an ending was cut off to get there ("ليلى", "لانا") — and when it was
     * written with a capital ("May", "Will"). "علي" is Ali where the preposition cannot
     * stand: at the end of its clause, with nothing for it to be "on".
     */
    private static function mayBeName(array $E, int $k): bool
    {
        $lx = self::lexicon();
        $e = $E[$k];
        $raw = (string)$e['raw'];
        if (isset($lx['cueFollowers'][$raw])) {
            $next = $E[$k + 1] ?? null;
            return $raw === 'علي' && ($next === null || $next['t'] === 'brk' || !empty($next['conj']));
        }
        if ($e['t'] !== 'stop') {
            return !empty($e['capd']) && in_array($e['t'], ['month', 'unit', 'gone'], true);     // "May", "Lost"
        }
        if (!empty($e['capd']) || !empty($e['caps'])) {
            return true;
        }
        return MeuSearchNormalizer::hasArabic($raw) && $raw !== (string)$e['text'];
    }

    /**
     * An Arabic noun that refers back to the thing before it — "سحابها" (its zipper),
     * "بسحاب" (with a zipper), "سحابو" — opens a phrase of its own: what follows describes
     * that noun and not the one before.
     */
    private static function startsOwnPhrase(array $e): bool
    {
        $raw = (string)$e['raw'];
        $text = (string)$e['text'];
        if ($raw === $text || !MeuSearchNormalizer::hasArabic($raw) || $e['i'] !== $e['j']) {
            return false;
        }
        foreach (['ها', 'هم', 'هن', 'ه', 'و'] as $end) {
            if (str_ends_with($raw, $end) && !str_ends_with($text, $end)) {
                return true;
            }
        }
        return str_starts_with($raw, 'ب') && !str_starts_with($text, 'ب');
    }

    /** An Arabic word written with the article: it can end a compound, never continue one. */
    private static function isDefinite(array $e): bool
    {
        $raw = (string)$e['raw'];
        if ($raw === (string)$e['text']) {
            return false;
        }
        foreach (self::AR_ARTICLES as $p) {
            if (str_starts_with($raw, $p)) {
                return true;
            }
        }
        return false;
    }

    /** Are two heads the same thing? The same concept, or two words usage treats as one. */
    private static function sameThing(string $a, string $b): bool
    {
        return $a === $b || isset(self::lexicon()['bridge'][$a][$b]);
    }

    /** "inside the library", "at the back of the hall": where it was, not a side of the item. */
    private static function isWhere(array $E, int $k): bool
    {
        $lx = self::lexicon();
        for ($j = $k + 1, $hops = 0; isset($E[$j]) && $hops < 3; $j++, $hops++) {
            if ($E[$j]['t'] === 'stop') {
                continue;
            }
            return $E[$j]['t'] === 'concept' && $lx['concept'][$E[$j]['id']]['class'] === 'place';
        }
        return false;
    }

    /**
     * The numbered thing a number labels — the edition in "8th edition", "edition 8" and
     * "الطبعة الثامنة" — or null. An ordinal may stand on either side of it; a plain number
     * only after it, because "5 chapters" is a count.
     */
    private static function labelled(array $E, int $k, bool $eitherSide): ?string
    {
        $lx = self::lexicon();
        foreach ($eitherSide ? [$E[$k + 1] ?? null, $E[$k - 1] ?? null] : [$E[$k - 1] ?? null] as $e) {
            if ($e !== null && $e['t'] === 'concept' && isset($lx['numbered'][$e['id']])) {
                return $e['id'];
            }
        }
        return null;
    }

    /**
     * Work out what a number is from what stands beside it.
     *
     * @return array{0: ?array, 1: int} the fact (null when the number says nothing about the
     *                                  item) and how many following elements it consumed
     */
    private static function readNumber(array $E, int $k, ?array $cue, array $listed = []): array
    {
        $lx = self::lexicon();
        $e = $E[$k];
        $v = (string)$e['text'];
        $next = $E[$k + 1] ?? null;
        $prev = $E[$k - 1] ?? null;
        $classOf = static function (?array $x) use ($lx): ?string {
            return ($x !== null && $x['t'] === 'concept') ? $lx['concept'][$x['id']]['class'] : null;
        };
        $isStorage = isset($lx['storage'][$v]);
        $used = 0;
        $role = null;

        // a unit: "256 GB", "256G", "٢٥٦ جيجا", "10000mAh", "6.1 inch"
        if ($next !== null && ($next['t'] === 'unit' || $next['t'] === 'unitglued')) {
            $glued = $next['t'] === 'unitglued';
            $kind = $next['kind'];
            if ($kind === 'g') {
                $kind = $isStorage ? 'gb' : ($glued ? 'g' : null);
            } elseif (!$glued && isset($lx['gluedOnly'][$next['text']])) {
                // "3 pm" is a time; "5 w" and "I am" are not units
                $kind = ($kind === 'time' && $e['t'] === 'num' && (int)$v >= 1 && (int)$v <= 12) ? 'time' : null;
            }
            if ($kind !== null) {
                $role = $kind;
                $used = 1;
                if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $v)) {
                    $v = str_replace('.', '', $v);               // "20.000 mAh"
                }
                // one quantity, whichever unit it was typed in
                if ($role === 'tb' && ctype_digit($v)) {
                    [$role, $v] = ['gb', (string)((int)$v * 1024)];
                } elseif ($role === 'l' && is_numeric($v)) {
                    [$role, $v] = ['ml', (string)(int)round((float)$v * 1000)];
                }
            }
        }
        if ($role === 'gb' || ($role === null && $isStorage && $e['t'] === 'num')) {
            $after = $E[$k + 1 + $used] ?? null;
            if (($after !== null && $after['t'] === 'ram') || ($prev !== null && $prev['t'] === 'ram')) {
                $role = 'ram';
            }
        }
        if ($role !== null) {
            return [isset($lx['chatter'][$role]) ? null : self::numberFact($v, $role), $used];
        }
        if ($e['t'] === 'comp') {
            // a date, a time, a version: kept as one exact token
            $shape = (string)($e['shape'] ?? 'dec');
            if ($shape === 'date' && $prev !== null && isset($lx['storyYear'][(string)$prev['raw']])) {
                return [null, 0];                               // "lost it on 12/5": the story
            }
            return [['shape' => $shape] + self::numberFact($v, 'comp'), 0];
        }
        if ($next !== null && $next['t'] === 'dcue' && isset($lx['digitCount'][(string)$next['raw']])) {
            return [null, 0];                                   // "last 4 digits": how many, not which
        }
        // where it was, not what it is: "floor 2", "gate 1", "room number 204"
        for ($j = $k - 1, $hops = 0; $j >= 0 && $hops < 3; $j--, $hops++) {
            if ($E[$j]['t'] === 'stop' || $E[$j]['t'] === 'dcue') {
                continue;
            }
            if ($E[$j]['t'] === 'concept' && isset($lx['numberedPlace'][$E[$j]['id']])) {
                return [null, 0];
            }
            break;
        }
        $prevRaw = (string)($prev['raw'] ?? '');
        $nextRaw = (string)($next['raw'] ?? '');
        if (($prev !== null && $prev['t'] === 'month') || ($next !== null && $next['t'] === 'month')) {
            return [null, 0];                                   // "14 May", "٥ نيسان": a date
        }
        $afterNumber = $prev !== null && $prev['t'] === 'num';  // "13 12 cracked": a list, not twelve cracks
        $kind = $cue['kind'] ?? '';
        if ($kind === 'size') {
            return [self::numberFact($v, 'size'), 0];
        }
        if ($kind === 'digit' || $kind === 'id') {
            $noun = (!empty($cue['last']) && strlen($v) <= 2 && !$afterNumber) ? self::countedNoun($E, $k) : null;
            if ($noun !== null) {
                return [self::numberFact($v, 'count', $noun), 0];       // "the last 2 pages"
            }
            if (strlen($v) >= 9 && $v[0] === '0' && !isset($listed['item.phone']) && self::writersOwnNumber($E, $k)
                && !self::idCueFollows($E, $k) && !self::inTextPlace($E, $k)) {
                // "my number is 079…", "رقم تلفوني 079…": how to reach the writer. (When the
                // item IS a phone, "my number" is the phone's own and stays an identifier.)
                return [['story' => true] + self::numberFact($v, 'id'), 0];
            }
            return [['req' => true] + self::numberFact($v, 'id'), 0];
        }
        $noun = self::labelled($E, $k, false);
        if ($noun !== null) {
            return [self::numberFact($v, 'label', $noun), 0];           // "chapter 5", "الطبعة 8"
        }
        if ($isStorage) {
            return [self::numberFact($v, 'gb'), 0];             // "256" on its own is still a capacity
        }
        if (in_array($classOf($prev), self::MODEL_CONTEXT, true) || $classOf($next) === 'variant') {
            return [self::numberFact($v, 'model'), 0];          // "iPhone 15", "15 Pro"
        }
        $len = strlen($v);
        if ($len >= 4) {
            if ($len === 4 && $v >= '1900' && $v <= '2099') {
                // "bought in 2021" is the story; "the date 2021 engraved inside" is the item
                $story = $prev !== null && isset($lx['storyYear'][(string)$prev['raw']]);
                return [['story' => $story] + self::numberFact($v, 'year'), 0];
            }
            if ($len >= 9 && $v[0] === '0') {
                // A telephone number is usually how to reach the writer and describes nothing.
                // "0791234567 written on a paper inside" is a number ON the item, as exact as
                // anything engraved. Typed bare it stays quiet: it can confirm a number the
                // clue records, and costs and contradicts nothing when it does not.
                if (self::idCueFollows($E, $k) || self::inTextPlace($E, $k)) {
                    return [['req' => true] + self::numberFact($v, 'id'), 0];
                }
                return [['story' => true] + self::numberFact($v, 'id'), 0];
            }
            return [self::numberFact($v, 'id'), 0];
        }
        $noun = ($len <= 2 && !$afterNumber) ? self::countedNoun($E, $k) : null;
        if ($noun !== null) {
            return [self::numberFact($v, 'count', $noun), 0];
        }
        // The story of the loss, not the item: "around 3", "row 3", "الساعة 3", "3 العصر".
        $clock = $prev !== null && $prev['t'] === 'concept' && $prev['id'] === 'item.watch'
            && MeuSearchNormalizer::hasArabic($prevRaw) && (int)$v >= 1 && (int)$v <= 12;
        if ($clock || isset($lx['storyBefore'][$prevRaw]) || isset($lx['storyAfter'][$nextRaw])) {
            return [null, 0];
        }
        return [self::numberFact($v, 'plain'), 0];
    }

    /**
     * Is the telephone number at element $k introduced as the writer's own: "my number is",
     * "my phone number", "رقمي", "رقم تلفوني"? Looks back over the words of the same clause.
     */
    private static function writersOwnNumber(array $E, int $k): bool
    {
        $lx = self::lexicon();
        for ($j = $k - 1; $j >= 0 && $j >= $k - 5 && $E[$j]['t'] !== 'brk'; $j--) {
            $raw = (string)$E[$j]['raw'];
            if ($E[$j]['t'] === 'stop' && isset($lx['mine'][$raw])) {
                return true;                                    // "my", "our"
            }
            if (MeuSearchNormalizer::hasArabic($raw) && $raw !== (string)$E[$j]['text'] && str_ends_with($raw, 'ي')
                && ($E[$j]['t'] === 'dcue' || ($E[$j]['t'] === 'concept' && $E[$j]['id'] === 'item.phone'))) {
                return true;                                    // "رقمي", "تلفوني", "جوالي"
            }
        }
        return false;
    }

    /** The thing a number counts ("3 small stickers" → sticker), or null. */
    private static function countedNoun(array $E, int $k): ?string
    {
        $lx = self::lexicon();
        $j = $k + 1;
        if (isset($E[$j + 1]) && $E[$j]['t'] === 'alt' && in_array($E[$j + 1]['t'], ['numword', 'num'], true)) {
            $j += 2;                                    // "four or five keys": both count the keys
        }
        $many = (int)($E[$k]['v'] ?? $E[$k]['text']) > 1;
        for ($hops = 0; isset($E[$j]) && $hops <= 2; $j++, $hops++) {
            if ($E[$j]['t'] !== 'concept') {
                return null;
            }
            $class = $lx['concept'][$E[$j]['id']]['class'];
            $raw = (string)$E[$j]['raw'];
            $arabic = MeuSearchNormalizer::hasArabic($raw);
            // "3 torn pages": the pages are counted, not the tears
            $describes = $class === 'mark' && !$arabic && !str_ends_with($raw, 's');
            if (in_array($class, self::COUNTABLE, true) && !$describes) {
                // "14 black cracked screen" counts nothing: several of a thing take the plural
                return ($many && !$arabic && $E[$j]['i'] === $E[$j]['j'] && !str_ends_with($raw, 's') && $hops > 0) ? null : $E[$j]['id'];
            }
            if ($arabic || (!$describes && !in_array($class, self::BEFORE_NOUN, true))) {
                return null;                            // Arabic puts the counted thing first: "3 مفاتيح صغيرة"
            }
        }
        return null;
    }

    /** "Pro", "Max", "Plus" … are variants only inside a model name. */
    private static function inModelName(array $E, int $k, callable $classOf): bool
    {
        $prev = $E[$k - 1] ?? null;
        $next = $E[$k + 1] ?? null;
        return in_array($classOf($prev), self::MODEL_CONTEXT, true)
            || ($prev !== null && ($prev['t'] === 'num' || $prev['t'] === 'code'))
            || $classOf($next) === 'variant';
    }

    /**
     * Is the variant word at element $k part of a model's name? Inside a model name
     * always; anywhere else in a text that names a maker or a model ("iPhone 15, 256GB,
     * Plus") — except where the word plainly does another job: "plus a sticker", "mini
     * tripod".
     */
    private static function isVariantHere(array $E, int $k, callable $classOf, bool $hasModel): bool
    {
        $lx = self::lexicon();
        $next = $E[$k + 1] ?? null;
        if ($E[$k]['raw'] === 'plus' && $next !== null
            && (isset($lx['determiners'][(string)$next['raw']]) || $next['t'] === 'numword')) {
            return false;
        }
        if (self::inModelName($E, $k, $classOf)) {
            return true;
        }
        if (!$hasModel) {
            return false;
        }
        return $next === null
            || !($next['t'] === 'word' || in_array($classOf($next), ['item', 'part', 'design', 'detail', 'mark'], true));
    }

    private static function leftIsVerb(array $E, int $k): bool
    {
        $lx = self::lexicon();
        $prev = $E[$k - 1]['raw'] ?? '';
        $next = $E[$k + 1]['raw'] ?? '';
        return isset($lx['leftAfter'][$prev]) || isset($lx['leftBefore'][$next]);
    }

    /** @return array<string,mixed> */
    private static function numberFact(string $value, string $role, ?string $noun = null): array
    {
        $len = strlen($value);
        $w = match (true) {
            $role === 'id'                       => $len <= 2 ? 2.5 : ($len === 3 ? 3.5 : 4.5),
            in_array($role, ['size', 'count', 'label'], true) => 1.5,
            default                              => 2.0,
        };
        $x = match ($role) {
            'plain', 'count', 'label' => 1.0,
            'year', 'comp'   => 0.5,
            default          => 2.0,
        };
        return ['key' => 'n:' . $role . ($noun !== null ? ':' . $noun : '') . ':' . $value, 'kind' => 'number',
                'class' => 'number', 'group' => null, 'role' => $role, 'noun' => $noun, 'value' => $value,
                'w' => $w, 'x' => $x, 'text' => $value];
    }

    /**
     * A token the lexicon does not know.
     *   word  — an ordinary word: compared literally, with bounded typo tolerance
     *   short — one to three characters: exact
     *   code  — letters and digits together ("a52", "fx991"): exact
     *   ident — engraved or cued initials, a serial fragment: exact and REQUIRED
     *   name  — engraved or written text, a name: exact
     *
     * @return array<string,mixed>
     */
    private static function tokenFact(string $text, string $class, ?string $role = null): array
    {
        $len = mb_strlen($text, 'UTF-8');
        [$w, $x] = match ($class) {
            'ident' => [$len <= 2 ? 3.5 : ($len === 3 ? 4.0 : 4.5), 2.0],
            'name'  => [3.0, 1.5],
            'code'  => [3.0, $role === 'model' ? 3.0 : 1.0],
            'short' => [$len === 1 ? 1.0 : 1.5, $len === 1 ? 0.25 : 0.5],
            default => [1.5, 0.75],
        };
        return ['key' => 't:' . $text, 'kind' => 'token', 'class' => $class, 'group' => null, 'role' => $role,
                'w' => $w, 'x' => $x, 'text' => $text, 'req' => $class === 'ident',
                'script' => MeuSearchNormalizer::hasArabic($text) ? 'ar' : 'la'];
    }

    /**
     * The colour, material, brand or model name a misspelled word was meant to be, or null.
     * One edit, same first letter, and only when exactly one concept is that close.
     */
    private static function nearConcept(string $t): ?string
    {
        $lx = self::lexicon();
        $len = mb_strlen($t, 'UTF-8');
        if ($len < 4 || isset($lx['notTypos'][$t]) || !preg_match('/^\p{L}+$/u', $t)) {
            return null;
        }
        $found = null;
        $sound = self::soundKey($t);
        foreach ($lx['fuzzy'][mb_substr($t, 0, 1, 'UTF-8')] ?? [] as [$term, $id, $tl]) {
            if (max($tl, $len) < 5 || abs($tl - $len) > 2) {
                continue;
            }
            $close = abs($tl - $len) <= 1 && MeuSearchNormalizer::editDistance($t, $term, 1) <= 1;
            if ($close || self::soundKey($term) === $sound) {
                if ($found !== null && $found !== $id) {
                    return null;                    // two candidates: not a correction, a guess
                }
                $found = $id;
            }
        }
        return $found;
    }

    /**
     * The lexicon word an unknown word is one typing slip from — of any class, and the
     * costliest when there are several — or null. Used only to price a list of misspelled
     * guesses; it never turns the word into that concept.
     */
    private static function imitates(string $t): ?string
    {
        $lx = self::lexicon();
        if (isset($lx['notTypos'][$t]) || mb_strlen($t, 'UTF-8') < 4) {
            return null;
        }
        $found = null;
        foreach ($lx['near'][mb_substr($t, 0, 1, 'UTF-8')] ?? [] as [$term, $id]) {
            if (self::typo($t, $term) && ($found === null || $lx['concept'][$id]['x'] > $lx['concept'][$found]['x'])) {
                $found = $id;
            }
        }
        return $found;
    }

    // =====================================================================
    //  Tokens and elements
    // =====================================================================

    /**
     * Fold a text and cut it into classified elements: numbers, codes, lexicon concepts
     * (multi-word phrases first), negators, cues, filler and unknown words.
     *
     * @return list<array<string,mixed>>
     */
    private static function elements(string $text): array
    {
        $lx = self::lexicon();
        $s = self::fold($text);
        // capitals only mean something when the text is not written in capitals throughout
        $capsMatter = preg_match('/\p{Ll}|\p{Arabic}/u', $s) === 1;
        preg_match_all('/' . self::INITIALS_MARK . '\p{L}+|\d+(?:[.:\/]\d+)+|[\p{L}\p{M}\p{N}]+|[,.;!?،؛؟\n]+/u', $s, $m);

        $toks = [];     // [text, hint, how it was capitalised]
        foreach ($m[0] as $raw) {
            if (preg_match('/^[,.;!?،؛؟\n]+$/u', $raw)) {
                $toks[] = ['|', 'brk', 0];
                continue;
            }
            if (str_starts_with($raw, self::INITIALS_MARK)) {
                $letters = str_replace(' ', '', MeuSearchNormalizer::normalize(substr($raw, strlen(self::INITIALS_MARK))));
                if ($letters !== '') {
                    $toks[] = [$letters, 'inits', 0];
                }
                continue;
            }
            if (preg_match('/^\d+(?:[.:\/]\d+)+$/', $raw)) {
                $parts = preg_split('/[.:\/]/', $raw) ?: [];
                $slashed = !str_contains($raw, '.') && !str_contains($raw, ':');
                $values = array_filter($parts, static fn(string $q): bool => strlen($q) >= 3 || isset($lx['storage'][$q]));
                if ($slashed && count($values) === count($parts)) {
                    foreach ($parts as $q) {
                        $toks[] = [$q, 'num', 0];               // "128/256": two values, not a date
                    }
                    continue;
                }
                // a date or a time is one exact token, written the same way however it was typed
                $shape = str_contains($raw, ':') ? 'time' : ((count($parts) >= 3 || $slashed) ? 'date' : 'dec');
                $same = array_map(static fn(string $q): string => ltrim($q, '0') === '' ? '0' : ltrim($q, '0'), $parts);
                $toks[] = [$shape === 'dec' ? str_replace([':', '/'], '.', $raw) : implode('.', $same), 'comp', 0, $shape];
                continue;
            }
            // 2: two or three capitals ("NG"), 1: one capital letter ("A"), 3: a Capitalised word ("Omar")
            $caps = 0;
            if ($capsMatter) {
                $caps = preg_match('/^\p{Lu}{2,3}$/u', $raw) === 1 ? 2
                    : (preg_match('/^\p{Lu}$/u', $raw) === 1 ? 1 : (preg_match('/^\p{Lu}\p{Ll}+$/u', $raw) === 1 ? 3 : 0));
            }
            // "ماء" (water) and "ولاء" (a name) lose their hamza when folded and would then
            // read as the particles "ما" and "ولا": "ترمس ماء عليه ملصق" is not "no sticker".
            if (preg_match('/^(?:وبال|فبال|بال|وال|ولل|لل|ال|[وبلفك])?(ماء|ولاء)$/u', (string)preg_replace('/[\p{M}ـ]+/u', '', $raw), $hm)) {
                $toks[] = $hm[1] === 'ماء' ? ['ماء', 'stop', 0] : ['ولاء', 'word', 0, true];
                continue;
            }
            foreach (explode(' ', MeuSearchNormalizer::normalize($raw)) as $part) {
                if ($part === '') {
                    continue;
                }
                foreach (self::splitToken($part) as [$piece, $hint]) {
                    $toks[] = [$piece, $hint, $caps];
                }
            }
        }

        $E = [];
        $n = count($toks);
        for ($i = 0; $i < $n;) {
            [$t, $hint, $caps] = $toks[$i];
            if ($hint === 'word' && ($toks[$i][3] ?? null) === true) {
                // a word that was settled above and is not looked up again
                $E[] = ['t' => 'word', 'text' => $t, 'i' => $i, 'j' => $i, 'raw' => $t, 'caps' => false];
                $i++;
                continue;
            }
            if ($hint !== 'word') {
                $el = ['t' => $hint, 'text' => $t];
                if ($hint === 'unitglued') {
                    $el['kind'] = $lx['unitKind'][$t];
                }
                if ($hint === 'comp') {
                    $el['shape'] = $toks[$i][3] ?? 'dec';
                }
                $E[] = $el + ['i' => $i, 'j' => $i, 'raw' => $t, 'caps' => false];
                $i++;
                continue;
            }
            $hit = null;
            for ($len = min($lx['maxWords'], $n - $i); $len >= 2; $len--) {
                $hit = self::phraseAt($toks, $i, $len);
                if ($hit !== null) {
                    break;
                }
            }
            if ($hit !== null) {
                $E[] = $hit + ['i' => $i, 'j' => $i + $len - 1, 'raw' => $t, 'caps' => false,
                               'words' => array_map(static fn(array $x): string => (string)$x[0], array_slice($toks, $i, $len))];
                $i += $len;
                continue;
            }
            $E[] = self::classify($t) + ['i' => $i, 'j' => $i, 'raw' => $t, 'caps' => $caps === 2,
                                         'cap1' => $caps === 1, 'capd' => $caps === 3];
            $i++;
        }
        // "كيمياء عضوية" is organic chemistry, although "عضوية" alone is a membership — but
        // not across an "and": "دفتر وسلك" is a notebook and a cable
        foreach ($E as $x => $el) {
            $before = $E[$x - 1] ?? null;
            if ($el['t'] === 'concept' && $before !== null && $before['t'] === 'concept' && empty($el['conj'])
                && isset($lx['readingsAfter'][$el['text']][$before['id']])) {
                $E[$x]['id'] = $lx['readingsAfter'][$el['text']][$before['id']];
            }
        }
        // "جاكيت اسود وسحابه مكسور": the word is a part of a thing named earlier, unless it
        // stands where a motif stands ("ملصق سحابة", "على شكل سحابة", "عليها سحابة")
        $have = [];
        foreach ($E as $x => $el) {
            if ($el['t'] !== 'concept') {
                continue;
            }
            $with = $lx['readingsWith'][$el['text']] ?? null;
            $before = $E[$x - 1] ?? null;
            if ($with !== null && array_intersect_key($with[0], $have) !== []
                && !($before !== null && ($before['t'] === 'pcue'
                    || ($before['t'] === 'stop' && isset($lx['onIt'][(string)$before['raw']]))
                    || ($before['t'] === 'concept' && isset($lx['carrier'][$before['id']]))))) {
                $E[$x]['id'] = $with[1];
                continue;
            }
            $have[$el['id']] = true;
        }
        // "14 May", "3 mar", "٥ نيسان": beside a day of the month these words are months
        foreach ($E as $x => $el) {
            if ($el['i'] !== $el['j'] || !isset($lx['monthBeside'][(string)$el['raw']])) {
                continue;
            }
            foreach ([$E[$x - 1] ?? null, $E[$x + 1] ?? null] as $nb) {
                $day = $nb !== null && in_array($nb['t'], ['num', 'ordinal'], true) && strlen((string)$nb['text']) <= 2
                    && (int)$nb['text'] >= 1 && (int)$nb['text'] <= 31;
                if ($day || ($nb !== null && $nb === ($E[$x - 1] ?? null) && in_array($nb['raw'], ['شهر', 'month'], true))) {
                    unset($el['id']);
                    $E[$x] = ['t' => 'month', 'text' => (string)$el['raw']] + $el;
                    break;
                }
            }
        }
        return self::numberWords($E);
    }

    /**
     * Spelled-out numbers. "twenty five", "خمسة عشر" and "خمسة وعشرين" become one number,
     * and a spelled-out number is read as digits wherever digits would be a detail of the
     * item: before a unit ("twenty dinar", "عشرين دينار") and inside a model name
     * ("iPhone fifteen Pro"). Everywhere else it stays a number word, which read() takes
     * as a count of things or as filler.
     *
     * @param  list<array<string,mixed>> $E
     * @return list<array<string,mixed>>
     */
    private static function numberWords(array $E): array
    {
        $lx = self::lexicon();
        $out = [];
        for ($i = 0, $n = count($E); $i < $n; $i++) {
            $e = $E[$i];
            $next = $E[$i + 1] ?? null;
            if ($e['t'] === 'numword' && $next !== null && $next['t'] === 'numword') {
                $a = (int)$e['v'];
                $b = (int)$next['v'];
                $tens = static fn(int $v): bool => $v >= 20 && $v <= 90 && $v % 10 === 0;
                $joined = MeuSearchNormalizer::hasArabic((string)$e['raw'])
                    ? ($a <= 9 && ($b === 10 || ($tens($b) && !empty($next['conj']))))     // خمسة عشر, خمسة وعشرين
                    : ($tens($a) && $b <= 9);                                               // twenty five
                if ($joined) {
                    $e['v'] = $a + $b;
                    $e['j'] = $next['j'];
                    $e['words'] = array_merge($e['words'] ?? [(string)$e['raw']], $next['words'] ?? [(string)$next['raw']]);
                    $i++;
                }
            }
            $out[] = $e;
        }
        $classOf = static fn(?array $x): ?string => ($x !== null && $x['t'] === 'concept') ? $lx['concept'][$x['id']]['class'] : null;
        foreach ($out as $i => $e) {
            if ($e['t'] !== 'numword') {
                continue;
            }
            $prev = $out[$i - 1] ?? null;
            $next = $out[$i + 1] ?? null;
            $unit = $next !== null && $next['t'] === 'unit' && !isset($lx['chatter'][$next['kind']]);
            $cued = $prev !== null && ($prev['t'] === 'dcue' || $prev['t'] === 'scue');      // "number twelve"
            if ($unit || $cued || $classOf($prev) === 'family' || $classOf($next) === 'variant') {
                $out[$i]['t'] = 'num';
                $out[$i]['text'] = (string)$e['v'];
            }
        }
        return $out;
    }

    /** Unicode and punctuation folding that must happen before the text is cut into tokens. */
    private static function fold(string $text): string
    {
        $s = $text;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');     // a broken byte sequence becomes "?", a break
        }
        // Compatibility forms (ligatures, presentation forms, full-width letters). This is
        // PHP intl's own Normalizer when the extension is loaded; this project never
        // declares a class of that name.
        if (function_exists('normalizer_normalize') && class_exists('Normalizer', false)) {
            $nf = normalizer_normalize($s, \Normalizer::FORM_KC);
            if (is_string($nf) && $nf !== '') {
                $s = $nf;
            }
        }
        // Full-width forms are folded here too, so they read the same on a PHP without intl.
        // (Ligatures and Arabic presentation forms — text pasted from a PDF — are folded
        // only by intl; typed text never contains them.)
        $s = (string)preg_replace_callback(
            '/[\x{FF01}-\x{FF5E}]/u',
            static fn(array $m): string => mb_chr(mb_ord($m[0], 'UTF-8') - 0xFEE0, 'UTF-8'),
            $s
        );
        $s = strtr($s, self::DIGITS);
        // every other script's digits too (Devanagari, Bengali, Thai, …): a block of ten
        // always starts at its zero, so the place in the block is the digit
        $s = (string)preg_replace_callback('/[^\x00-\x7F]/u', static function (array $m): string {
            if (preg_match('/^\p{Nd}$/u', $m[0]) !== 1) {
                return $m[0];
            }
            $cp = mb_ord($m[0], 'UTF-8');
            $start = $cp;
            // back to where the run of digits begins: one block of ten, or several blocks
            // end to end (the mathematical digits) — each of them starts at its zero
            while ($cp - $start < 60 && preg_match('/^\p{Nd}$/u', (string)mb_chr($start - 1, 'UTF-8')) === 1) {
                $start--;
            }
            return (string)(($cp - $start) % 10);
        }, $s);
        $s = str_replace(['٫', "\u{3000}", self::INITIALS_MARK], ['.', ' ', ''], $s);
        $s = (string)preg_replace('/\p{Cf}+/u', '', $s);                                    // zero-width and direction marks
        $s = (string)preg_replace('/(?<=\p{L})[\'’ʼ`´]s(?![\p{L}\p{N}])/iu', '', $s);       // sara's → sara
        // I'd → I, we'll → we: otherwise "I'd" reads as an ID card and "we'll" as a well
        $s = (string)preg_replace('/(?<![\p{L}\p{N}])(i|you|we|they|he|she|it|that|there|who|what)[\'’ʼ`´](?:d|ll|re|ve|m)(?![\p{L}\p{N}])/iu', '$1', $s);
        $s = (string)preg_replace('/(?<=\p{L})[\'’ʼ`´](?=\p{L})/u', '', $s);                // don't → dont
        // 10,000 → 10000 — but "iphone 15,256gb,red" is a list, and so is "s21,128gb"
        $storage = self::lexicon()['storage'];
        $s = (string)preg_replace_callback(
            '/(?<![\p{L}\d.,٬])(\d{1,3})((?:[,٬]\d{3})+)(?![\d])/u',
            static function (array $m) use ($storage): string {
                $groups = preg_split('/[,٬]/u', $m[2], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count($groups) === 1 && isset($storage[$groups[0]])) {
                    return $m[0];
                }
                return $m[1] . implode('', $groups);
            },
            $s
        );
        $s = (string)preg_replace('/(?<=\d),(?=\d{1,2}[ \t]?(?:inch|in\b|cm|mm|kg|ml|gb|tb|l\b|lit|انش|إنش|بوصة|سم|ملم|لتر))/iu', '.', $s);   // 15,6 inch
        $s = (string)preg_replace('/(?<=\d)[ \t]?%/u', ' percent ', $s);                     // 20% → 20 percent
        $s = (string)preg_replace('/(?<!\d)(\d{1,2})-(\d{1,2})-(\d{2,4})(?!\d)/u', '$1/$2/$3', $s);   // 12-6-2019: a date
        // "ب٤٨٢١", "بـ4821", "ال15", "و256 جيجا": Arabic writes its particles against the number
        $s = (string)preg_replace('/(?<![\p{L}\p{N}])(?:وبال|فبال|بال|وال|ولل|لل|ال|وب|ول|[وبلفك])ـ?(?=\d)/u', ' ', $s);
        // a telephone number typed in groups is one number: "079 555 1234", "+962 79 555 1234"
        $s = (string)preg_replace_callback(
            '/(?<![\d.\p{L}])(?:(?:\+|00)?962[ \-]?7|07)\d(?:[ \-]?\d){7}(?!\d)/u',
            static fn(array $m): string => (string)preg_replace('/^(?:00)?962/', '0', (string)preg_replace('/\D+/', '', $m[0])),
            $s
        );
        $s = (string)preg_replace('/(?<=[a-z])-(?=\d)/iu', '', $s);                         // fx-991 → fx991
        $s = (string)preg_replace('/(?<=\d)[ \t]?([ap])\.m\.?(?![\p{L}\p{N}])/iu', '$1m', $s);  // 9 a.m. → 9am

        // Letters written with dots between them are initials by their very notation —
        // "N.G.", "R. K.", "م.ع" — and are kept as one exact token. Without this the
        // Arabic pair "م.ع" would read as the word "مع" (with) and vanish.
        $dotted = self::lexicon()['dottedWords'];
        $s = (string)preg_replace_callback(
            '/(?<![\p{L}\p{N}.])\p{L}(?:\.\p{L})+\.?(?![\p{L}\p{N}])|(?<![\p{L}\p{N}.])\p{L}\.(?:[ \t]\p{L}\.)+(?![\p{L}\p{N}])/u',
            static function (array $m) use ($dotted): string {
                $letters = (string)preg_replace('/[^\p{L}]+/u', '', $m[0]);
                $end = str_ends_with($m[0], '.') ? '. ' : ' ';
                if (isset($dotted[MeuSearchNormalizer::normalize($letters)])) {
                    return $letters . $end;                     // "e.g.", "i.e.": a word, not initials
                }
                return ' ' . self::INITIALS_MARK . $letters . $end;
            },
            $s
        );
        return $s;
    }

    /**
     * Separate what was typed without a space: "256gb", "15pro", "iphone15", "promax".
     * Anything else that mixes letters and digits is a code and stays whole.
     *
     * @return list<array{0:string,1:string}> [text, hint]
     */
    private static function splitToken(string $t): array
    {
        $lx = self::lexicon();
        $words = static fn(array $parts): array => array_map(static fn(string $p): array => [$p, 'word'], $parts);
        if (isset($lx['expand'][$t])) {
            return $words($lx['expand'][$t]);
        }
        if (preg_match('/^\d+$/', $t)) {
            return [[$t, 'num']];
        }
        if (!preg_match('/\d/', $t) || isset($lx['word'][$t])) {
            return [[$t, 'word']];
        }
        $modelWord = static function (string $w) use ($lx): bool {
            $hit = $lx['word'][$w] ?? null;
            return $hit !== null && $hit['t'] === 'concept'
                && in_array($lx['concept'][$hit['id']]['class'], ['family', 'brand', 'variant', 'item'], true);
        };
        if (preg_match('/^(\d+)(\p{L}+)$/u', $t, $m)) {
            if (in_array($m[2], ['st', 'nd', 'rd', 'th'], true)) {
                return [[$m[1], 'ordinal']];
            }
            if (isset($lx['unitKind'][$m[2]])) {
                return [[$m[1], 'num'], [$m[2], 'unitglued']];
            }
            if (isset($lx['expand'][$m[2]])) {
                return array_merge([[$m[1], 'num']], $words($lx['expand'][$m[2]]));
            }
            if ($modelWord($m[2])) {
                return [[$m[1], 'num'], [$m[2], 'word']];
            }
        } elseif (preg_match('/^(\p{L}+)(\d+)$/u', $t, $m) && $modelWord($m[1])) {
            return [[$m[1], 'word'], [$m[2], 'num']];
        } elseif (preg_match('/^(\p{L}{1,3}\d{1,4})(\p{L}{2,})$/u', $t, $m)) {
            $hit = $lx['word'][$m[2]] ?? null;
            if ($hit !== null && $hit['t'] === 'concept' && $lx['concept'][$hit['id']]['class'] === 'variant') {
                return [[$m[1], 'code'], [$m[2], 'word']];          // "s23ultra": the code and its variant
            }
        }
        return [[$t, 'code']];
    }

    /** A lexicon phrase of $len tokens starting at $i, or null. */
    private static function phraseAt(array $toks, int $i, int $len): ?array
    {
        $lx = self::lexicon();
        $combos = [[]];
        for ($d = 0; $d < $len; $d++) {
            [$t, $hint] = $toks[$i + $d];
            if ($hint !== 'word' || ($toks[$i + $d][3] ?? null) === true) {
                return null;
            }
            $forms = [$t];
            if (preg_match('/^\p{Arabic}+$/u', $t)) {
                // "بشنطة ظهر", "ميدالية المفاتيح": particles and the article may be attached
                foreach ($d === 0 ? self::AR_PREFIXES : ['ال'] as $p) {
                    if (str_starts_with($t, $p) && mb_strlen($t, 'UTF-8') - mb_strlen($p, 'UTF-8') >= 2) {
                        $forms[] = mb_substr($t, mb_strlen($p, 'UTF-8'), null, 'UTF-8');
                    }
                }
            }
            $next = [];
            foreach ($combos as $c) {
                foreach ($forms as $f) {
                    $next[] = array_merge($c, [$f]);
                }
            }
            $combos = array_slice($next, 0, 96);
        }
        foreach ($combos as $c) {
            $key = implode(' ', $c);
            if (isset($lx['phrase'][$key])) {
                return $lx['phrase'][$key] + ['text' => $key, 'conj' => self::opensNewPart((string)$toks[$i][0], (string)$c[0])];
            }
        }
        return null;
    }

    /** What a single word is: a lexicon entry, an inflected form of one, or an unknown word. */
    private static function classify(string $t): array
    {
        $lx = self::lexicon();
        if (isset($lx['word'][$t])) {
            return $lx['word'][$t] + ['text' => $t];
        }
        foreach (self::inflections($t) as $v) {
            if (isset($lx['word'][$v])) {
                // only "and" is written against a negator: "ومش", "وبدون" — "كمو" is a sleeve
                if ($lx['word'][$v]['t'] === 'neg' && $t !== 'و' . $v && $t !== 'ف' . $v) {
                    continue;
                }
                return $lx['word'][$v] + ['text' => $v, 'conj' => self::opensNewPart($t, $v)];
            }
        }
        if (preg_match('/^\p{Arabic}+$/u', $t)) {
            $core = self::arabicCore($t);
            return ['t' => 'word', 'text' => $core, 'conj' => self::opensNewPart($t, $core)];
        }
        return ['t' => 'word', 'text' => $t];
    }

    /** "وسير بني" is "and a brown strap": the word opens a new part of the sentence. */
    private static function opensNewPart(string $typed, string $read): bool
    {
        return str_starts_with($typed, 'و') && !str_starts_with($read, 'و');
    }

    /**
     * An Arabic word the lexicon does not know, without the articles and particles written
     * attached to it, so that "الكالكولس", "بالكالكولس" and "كالكولس" are one word. The
     * result need not be a dictionary form — it only has to come out the same for the clue
     * and for the answer, which it does because the stripping is repeated until nothing
     * is left to strip.
     */
    private static function arabicCore(string $t): string
    {
        for ($round = 0; $round < 6; $round++) {
            $len = mb_strlen($t, 'UTF-8');
            $cut = 0;
            foreach (self::AR_ARTICLES as $p) {
                $pl = mb_strlen($p, 'UTF-8');
                if ($len - $pl >= 3 && str_starts_with($t, $p)) {
                    $cut = $pl;
                    break;
                }
            }
            if ($cut === 0 && $len >= 4 && in_array(mb_substr($t, 0, 1, 'UTF-8'), self::AR_PARTICLES, true)) {
                $cut = 1;
            }
            if ($cut === 0) {
                break;
            }
            $t = mb_substr($t, $cut, null, 'UTF-8');
        }
        return $t;
    }

    /**
     * Other forms a word may be listed under: Arabic particles and endings stripped,
     * English plurals and past participles reduced. A form counts only if the lexicon
     * knows it, so stripping can never invent a meaning.
     *
     * @return list<string>
     */
    private static function inflections(string $t): array
    {
        $out = [];
        if (preg_match('/^\p{Arabic}+$/u', $t)) {
            $len = mb_strlen($t, 'UTF-8');
            // An ending is tried before a particle in front: "كفرو" is "his cover" (كفر),
            // not "like fur" (فرو).
            $stems = [$t];
            $front = [];
            foreach (self::AR_PREFIXES as $p) {
                $pl = mb_strlen($p, 'UTF-8');
                if (str_starts_with($t, $p) && $len - $pl >= 2) {
                    $stems[] = $front[] = mb_substr($t, $pl, null, 'UTF-8');
                }
            }
            $ended = [[], []];                              // endings of the word itself, then of its stems
            foreach ($stems as $at => $stem) {
                $sl = mb_strlen($stem, 'UTF-8');
                foreach (self::AR_SUFFIXES as $suf) {
                    $ul = mb_strlen($suf, 'UTF-8');
                    // "كمو", "يده": a two-letter word keeps its meaning under "his" and "her"
                    $least = in_array($suf, ['و', 'ه', 'ها'], true) ? 2 : 3;
                    if ($sl - $ul < $least || !str_ends_with($stem, $suf)) {
                        continue;
                    }
                    $base = mb_substr($stem, 0, $sl - $ul, 'UTF-8');
                    $forms = [$base, $base . 'ه'];                                  // شنطتين → شنطه
                    if (str_ends_with($base, 'ت')) {
                        $forms[] = mb_substr($base, 0, -1, 'UTF-8') . 'ه';          // شاشته → شاشه
                    }
                    if (preg_match('/ا[وي]$/u', $base) === 1) {
                        // "غطاؤها", "غطائه": the hamza changes its seat before an ending
                        $forms[] = mb_substr($base, 0, -1, 'UTF-8');
                        $forms[] = mb_substr($base, 0, -1, 'UTF-8') . 'ء';
                    }
                    $ended[$at === 0 ? 0 : 1] = array_merge($ended[$at === 0 ? 0 : 1], $forms);
                }
            }
            return array_merge($ended[0], $front, $ended[1]);
        }
        if (preg_match('/^[a-z]{4,}$/', $t)) {
            if (str_ends_with($t, 'ies')) {
                $out[] = substr($t, 0, -3) . 'y';
            }
            if (str_ends_with($t, 'es')) {
                $out[] = substr($t, 0, -2);
            }
            if (str_ends_with($t, 's')) {
                $out[] = substr($t, 0, -1);
            }
            if (str_ends_with($t, 'ed')) {
                $out[] = substr($t, 0, -2);
                $out[] = substr($t, 0, -1);
            }
        }
        return $out;
    }

    // =====================================================================
    //  The lexicon, compiled once per process
    // =====================================================================

    /** @return array<string,mixed> */
    private static function lexicon(): array
    {
        if (self::$lexicon !== null) {
            return self::$lexicon;
        }
        $raw = require __DIR__ . '/clue_lexicon.php';
        $norm = static fn(string $s): string => MeuSearchNormalizer::normalize($s);
        $set = static function (string $piped) use ($norm): array {
            $out = [];
            foreach (explode('|', $piped) as $w) {
                $w = $norm($w);
                if ($w !== '') {
                    $out[$w] = true;
                }
            }
            return $out;
        };

        $lx = ['word' => [], 'phrase' => [], 'concept' => [], 'maxWords' => 1, 'fuzzy' => [], 'unitKind' => []];
        $problems = [];
        $label = static fn(array $e): string => $e['t'] . (isset($e['id']) ? ' ' . $e['id'] : '') . (isset($e['kind']) ? ' ' . $e['kind'] : '');
        $claim = static function (string $term, array $entry) use (&$lx, &$problems, $label): void {
            $table = str_contains($term, ' ') ? 'phrase' : 'word';
            if (isset($lx[$table][$term])) {
                if ($lx[$table][$term] != $entry) {
                    $problems[] = "\"{$term}\" is listed as " . $label($lx[$table][$term]) . ' and as ' . $label($entry);
                }
                return;
            }
            $lx[$table][$term] = $entry;
            if ($table === 'phrase') {
                $lx['maxWords'] = max($lx['maxWords'], substr_count($term, ' ') + 1);
            }
        };

        foreach ($raw['concepts'] as $id => $def) {
            $class = (string)$def[0];
            if (!isset($raw['classes'][$class])) {
                $problems[] = "concept {$id} has unknown class {$class}";
                continue;
            }
            [$cw, $cx, $cg] = $raw['classes'][$class];
            $w = isset($def[2]) ? (float)$def[2] : (float)$cw;
            $lx['concept'][$id] = ['class' => $class, 'w' => $w, 'x' => min((float)$cx, $w),
                                   'group' => $def[3] ?? $cg, 'terms' => []];
            foreach (array_keys($set((string)$def[1])) as $term) {
                $claim($term, ['t' => 'concept', 'id' => $id]);
                $lx['concept'][$id]['terms'][] = $term;
            }
        }
        foreach (array_keys($set($raw['negators'])) as $w)     { $claim($w, ['t' => 'neg']); }
        foreach (array_keys($set($raw['alternators'])) as $w)  { $claim($w, ['t' => 'alt']); }
        foreach (array_keys($set($raw['soft_alternators'])) as $w) { $claim($w, ['t' => 'alt', 'soft' => true]); }
        foreach (array_keys($set($raw['digit_cues'])) as $w)   { $claim($w, ['t' => 'dcue']); }
        foreach (array_keys($set($raw['size_cues'])) as $w)    { $claim($w, ['t' => 'scue']); }
        foreach (array_keys($set($raw['shape_cues'])) as $w)   { $claim($w, ['t' => 'pcue']); }
        foreach (array_keys($set($raw['gone_words'])) as $w)   { $claim($w, ['t' => 'gone']); }
        foreach ($raw['ordinal_words'] as $word => $value) {
            $claim($norm((string)$word), ['t' => 'ordword', 'v' => (int)$value]);
        }
        foreach ($raw['units'] as $unit => $kind) {
            $u = $norm((string)$unit);
            $claim($u, ['t' => 'unit', 'kind' => $kind]);
            if (!str_contains($u, ' ')) {
                $lx['unitKind'][$u] = $kind;
            }
        }
        foreach ($raw['number_words'] as $word => $value) {
            $claim($norm((string)$word), ['t' => 'numword', 'v' => (int)$value]);
        }
        foreach (array_keys($set($raw['months'])) as $w)       { $claim($w, ['t' => 'month']); }
        foreach (array_keys($set($raw['ram_words'])) as $w)    { $claim($w, ['t' => 'ram']); }
        foreach (array_keys($set($raw['stop'])) as $w)         { $claim($w, ['t' => 'stop']); }

        $lx['dottedWords'] = $set($raw['dotted_words']);
        $lx['negSubject'] = $set($raw['subject_negators']);
        $lx['negExist']   = $set($raw['existence_negators']);
        $lx['someOf']     = $set($raw['some_of']);
        $lx['determiners'] = $set($raw['determiners']);
        $lx['storyYear']  = $set($raw['story_before_year']);
        $lx['storyBefore'] = $set($raw['story_before_number']);
        $lx['storyAfter'] = $set($raw['story_after_number']);
        $lx['digitCount'] = $set($raw['digit_count_words']);
        $lx['lastWords']  = $set($raw['last_words']);
        $lx['postNeg']    = $set($raw['post_negators']);
        $lx['findVerbs']  = $set($raw['find_verbs']);
        $lx['monthBeside'] = $set($raw['months_beside_a_day']);
        $lx['mine']       = $set($raw['possessives']);
        $lx['darkShade']  = $set($raw['dark_shades']);
        $lx['lightShade'] = $set($raw['light_shades']);
        $lx['tones']      = $raw['tones'];
        $lx['carrier']    = array_fill_keys($raw['motif_carriers'], true);
        $lx['accessory']  = array_fill_keys($raw['accessories'], true);
        $lx['forWords']   = $set($raw['for_words']);
        $lx['cueFollowers'] = $set($raw['cue_followers']);
        $lx['oneLetter']  = $set($raw['one_letter_words']);
        $lx['textCue']    = $set($raw['text_cues']);
        $lx['onIt']       = $set($raw['on_it_words']);
        $lx['textMark']   = array_fill_keys($raw['text_marks'], true);
        $lx['presence']   = $set($raw['presence_words']);
        $lx['readingsAfter'] = [];
        foreach ($raw['readings_after'] as [$word, $after, $as]) {
            $lx['readingsAfter'][$norm((string)$word)][$after] = $as;
        }
        $lx['readingsWith'] = [];
        foreach ($raw['readings_with'] as [$word, $havers, $as]) {
            $lx['readingsWith'][$norm((string)$word)] = [array_fill_keys($havers, true), $as];
        }
        $lx['negExempt']  = $set($raw['negation_exempt']);
        $lx['negCancel']  = $set($raw['negation_cancel']);
        $lx['notTypos']   = $set($raw['not_typos']);
        $lx['leftAfter']  = $set($raw['left_after']);
        $lx['leftBefore'] = $set($raw['left_before']);
        $lx['gluedOnly']  = array_fill_keys($raw['glued_only'], true);
        $lx['chatter']    = array_fill_keys($raw['chatter_units'], true);
        $lx['storage']    = array_fill_keys(array_map('strval', $raw['storage_sizes']), true);
        $lx['idCue']      = array_fill_keys($raw['id_cues'], true);
        $lx['nameCue']    = array_fill_keys($raw['name_cues'], true);
        $lx['links']      = $set($raw['links']);
        $lx['backAfter']  = $set($raw['back_after']);
        $lx['numbered']   = array_fill_keys($raw['numbered'], true);
        $lx['numberedPlace'] = array_fill_keys($raw['numbered_places'], true);
        $lx['headsExtra'] = array_fill_keys($raw['heads_extra'], true);
        $lx['bridge'] = [];
        foreach ($raw['same_as'] as [$a, $b]) {
            $lx['bridge'][$a][$b] = true;
            $lx['bridge'][$b][$a] = true;
        }

        $lx['cuedSizes'] = [];
        foreach ($raw['cued_sizes'] as $word => $id) {
            $lx['cuedSizes'][$norm((string)$word)] = $id;
        }
        $lx['expand'] = [];
        foreach ($raw['expand'] as $from => $to) {
            $lx['expand'][$norm((string)$from)] = explode(' ', $norm((string)$to));
        }
        $lx['implies'] = $raw['implies'];
        $lx['kindOf'] = $raw['kind_of'];
        $lx['compatible'] = [];
        foreach ($raw['compatible'] as [$a, $b]) {
            $lx['compatible'][$a][$b] = true;
            $lx['compatible'][$b][$a] = true;
        }

        // every id the rules refer to must exist
        $refs = array_merge(array_keys($raw['implies']), array_values($raw['implies']),
            array_keys($raw['kind_of']), array_values($raw['kind_of']), $raw['id_cues'],
            $raw['name_cues'], array_values($raw['cued_sizes']), array_keys($lx['compatible']),
            $raw['numbered'], $raw['numbered_places'], $raw['heads_extra'], array_keys($lx['bridge']), ['mark.missing'], $raw['text_marks'],
            $raw['motif_carriers'], $raw['accessories'], array_keys($raw['tones']),
            array_column($raw['readings_after'], 1), array_column($raw['readings_after'], 2),
            array_column($raw['readings_with'], 2), ...array_column($raw['readings_with'], 1));
        foreach (array_unique($refs) as $id) {
            if (!isset($lx['concept'][$id])) {
                $problems[] = "a rule refers to the unknown concept {$id}";
            }
        }
        foreach ($raw['fuzzy_classes'] as $class) {
            if (!isset($raw['classes'][$class])) {
                $problems[] = "fuzzy_classes names the unknown class {$class}";
            }
        }

        // words a misspelling may be corrected to, by first letter — and, for pricing a
        // list of misspelled guesses, every word of the lexicon ('near')
        $fuzzyClass = array_fill_keys($raw['fuzzy_classes'], true);
        $lx['near'] = [];
        foreach ($lx['concept'] as $id => $c) {
            foreach ($c['terms'] as $term) {
                $tl = mb_strlen($term, 'UTF-8');
                if ($tl >= 4 && !str_contains($term, ' ') && preg_match('/^\p{L}+$/u', $term)) {
                    $lx['near'][mb_substr($term, 0, 1, 'UTF-8')][] = [$term, $id];
                    if (isset($fuzzyClass[$c['class']])) {
                        $lx['fuzzy'][mb_substr($term, 0, 1, 'UTF-8')][] = [$term, $id, $tl];
                    }
                }
            }
        }

        self::$problems = $problems;
        return self::$lexicon = $lx;
    }
}
