<?php
/**
 * Bilingual keyword search with relevance ranking.
 *
 * ============================================================================
 *  HOW IT WORKS, IN ONE PARAGRAPH
 * ============================================================================
 *  The query and every report's public text are put through the same normaliser, so
 *  spelling differences disappear. The query is then split into CONCEPTS rather than
 *  words: "ساعة ابل" and "Apple Watch" both become the two concepts {device.watch,
 *  brand.apple}, because the dictionary lists the Arabic and the English wording of each
 *  under one name. A report matches when EVERY concept in the query is satisfied by
 *  something in its title or description — in any order, with any number of words in
 *  between, in either language. Each match is then scored, and the scores decide the
 *  order. Ranking happens over the whole candidate set BEFORE the page is cut, so a
 *  relevant report can never be pushed off the first page by an arbitrary limit.
 *
 * ============================================================================
 *  WHAT IT SEARCHES — AND WHAT IT MUST NEVER SEARCH
 * ============================================================================
 *  Only `reports.Title` and `reports.Description`, which are the two fields the
 *  application already shows to every signed-in user on the report page, plus the
 *  category and campus-location names, which are a fixed public vocabulary.
 *
 *  It never reads `found_item_security` (the secret ownership clue and its prompt),
 *  `messages`, `report_images`, `users` or anything else. The ownership-verification
 *  rule in MatchingService is a completely separate piece of code and is not touched by
 *  anything here: this file contains no comparison against a secret clue, and the two
 *  are never used together. `tests/test_search.php` asserts both facts.
 *
 * ============================================================================
 *  RANKING TIERS (highest first)
 * ============================================================================
 *   6  the normalised query is exactly the normalised title
 *   5  every concept is matched in the TITLE, by its own word or a translation
 *   4  the whole query appears as a phrase inside the title
 *   3  every concept is matched somewhere (title or description)
 *   2  every concept is matched, but at least one only as part of a longer word
 *   1  every concept is matched, but at least one only after correcting a typo
 *   0  a relaxed match: not every concept could be satisfied (only ever returned when
 *      the strict pass found nothing at all, and the interface says so)
 *
 *  Within a tier, a numeric score orders results by how much of the match was in the
 *  title rather than the description. Ties are broken by newest first, then by report id,
 *  so the order is stable and repeatable.
 */
declare(strict_types=1);

require_once __DIR__ . '/Normalizer.php';

final class SearchEngine
{
    /** Weight of a match found in the title versus one found in the description. */
    private const W_TITLE = 3.0;
    private const W_DESC  = 1.0;

    /** Quality of each kind of match, before the field weight is applied. */
    private const Q_EXACT   = 1.00;   // the same word
    private const Q_SYNONYM = 0.95;   // a translation or synonym of the same concept
    private const Q_PREFIX  = 0.80;   // the document word starts with the query word
    private const Q_PARTIAL = 0.65;   // the query word appears inside a longer word
    private const Q_FUZZY   = 0.45;   // matched only after correcting a typo

    /** Tier constants, documented in the class comment above. */
    public const T_EXACT_TITLE = 6;
    public const T_ALL_TITLE   = 5;   // "exact translated match": same concepts, other language
    public const T_PHRASE      = 4;
    public const T_ALL         = 3;
    public const T_PARTIAL     = 2;
    public const T_FUZZY       = 1;
    public const T_RELAXED     = 0;

    /** The dictionary, loaded once. */
    private static ?array $concepts = null;

    /** normalised term => list of concept ids that term belongs to. */
    private static ?array $termIndex = null;

    /** The longest number of words in any dictionary term, for the greedy matcher. */
    private static int $maxTermWords = 1;

    /** Single-word dictionary terms bucketed by character length, for the fuzzy lookup. */
    private static ?array $termsByLength = null;

    /** Concept ids that name a campus location; these match the location field only. */
    private static ?array $locationConcepts = null;

    /** Bare building designators ("a", "m1", "اي") => the location concept they mean. */
    private static ?array $designators = null;

    // ---------------------------------------------------------------- dictionary

    private static function load(): void
    {
        if (self::$concepts !== null) {
            return;
        }
        /** @var array<string,string[]> $raw */
        $raw = require __DIR__ . '/dictionary.php';

        // The campus locations join the same concept space, under their own `loc.`
        // namespace. Keeping them in a separate FILE matters (they are facts about one
        // campus, the dictionary is general vocabulary); keeping them in a separate
        // NAMESPACE matters more, because a location concept is matched differently:
        // see matchUnit(), where it is compared only against the report's location and
        // never against its description. That is what stops a search for "Building A"
        // from matching the word "building" in a description.
        $locations = require __DIR__ . '/locations.php';
        $locConcepts = [];
        $designators = [];
        foreach ($locations as $code => $loc) {
            $id = 'loc.' . $code;
            $terms = $loc['terms'];
            $terms[] = $loc['en'];
            $terms[] = $loc['ar'];
            $raw[$id] = $terms;
            $locConcepts[$id] = true;
            // A bare designator — "A", "M1", "اي" — is the remainder of a term once its
            // leading building word is removed. Derived rather than listed, so it stays
            // in step with the terms automatically.
            foreach ($terms as $term) {
                $n = MeuSearchNormalizer::normalize($term);
                foreach (['building ', 'bldg ', 'block ', 'مبنى ', 'مبني ', 'عماره ', 'عمارة '] as $prefix) {
                    $np = MeuSearchNormalizer::normalize($prefix);
                    if ($np !== '' && str_starts_with($n, $np . ' ')) {
                        $rest = trim(substr($n, strlen($np) + 1));
                        if ($rest !== '') {
                            $designators[$rest] = $id;
                        }
                    }
                }
            }
        }
        self::$locationConcepts = $locConcepts;
        self::$designators = $designators;

        $concepts = [];
        $index = [];
        $maxWords = 1;
        foreach ($raw as $id => $terms) {
            $norm = [];
            foreach ($terms as $term) {
                $n = MeuSearchNormalizer::normalize($term);
                if ($n === '') {
                    continue;
                }
                $norm[$n] = true;
                $index[$n][$id] = true;
                $maxWords = max($maxWords, count(explode(' ', $n)));
            }
            $concepts[$id] = array_keys($norm);
        }
        self::$concepts = $concepts;
        self::$termIndex = array_map('array_keys', $index);
        self::$maxTermWords = $maxWords;
        $byLen = [];
        foreach (array_keys($index) as $term) {
            if (!str_contains($term, ' ')) {
                $byLen[mb_strlen($term, 'UTF-8')][] = $term;
            }
        }
        self::$termsByLength = $byLen;
    }

    /** Every surface form of a concept, normalised. Public so the tests can read it. */
    public static function conceptTerms(string $id): array
    {
        self::load();
        return self::$concepts[$id] ?? [];
    }

    /** All concept ids. */
    public static function conceptIds(): array
    {
        self::load();
        return array_keys(self::$concepts);
    }

    /**
     * Find the dictionary term a misspelled word was probably meant to be.
     *
     * This is what makes a typo still work ACROSS languages. Without it, "Aple Watch"
     * could only ever be corrected against the English words sitting in the documents,
     * so it would find the English Apple Watch records and miss "ساعة ابل" entirely —
     * the misspelled word never reached the dictionary, so it never learned that it had
     * an Arabic twin. Correcting the word to a dictionary term first means the whole
     * concept, in both languages, is then searched for.
     *
     * Only whole words are corrected, only within the length-based budget, and only
     * against terms of a similar length, so short words are never "corrected" into
     * something unrelated.
     *
     * @return array{term:string,ids:string[]}|null
     */
    private static function resolveFuzzyTerm(string $word): ?array
    {
        $budget = MeuSearchNormalizer::fuzzyBudget($word);
        if ($budget === 0) {
            return null;
        }
        $len = mb_strlen($word, 'UTF-8');
        $first = mb_substr($word, 0, 1, 'UTF-8');
        $best = null;
        $bestDist = $budget + 1;
        for ($l = $len - $budget; $l <= $len + $budget; $l++) {
            foreach (self::$termsByLength[$l] ?? [] as $term) {
                // The first letter must agree — see Normalizer::isTypoOf for why. Checking
                // it here as well keeps this loop cheap over the whole dictionary.
                if (mb_substr($term, 0, 1, 'UTF-8') !== $first) {
                    continue;
                }
                $d = MeuSearchNormalizer::editDistance($word, $term, $bestDist - 1);
                if ($d < $bestDist) {
                    $bestDist = $d;
                    $best = $term;
                    if ($d === 1) {
                        break 2;    // a single edit is as good as it needs to be
                    }
                }
            }
        }
        if ($best === null) {
            return null;
        }
        return ['term' => $best, 'ids' => self::$termIndex[$best]];
    }

    // ------------------------------------------------------------------- parsing

    /**
     * Split a query into units.
     *
     * Each unit is either a dictionary concept (then `terms` holds every way of writing
     * it, in both languages) or a plain word the dictionary does not know (then `terms`
     * holds just that word). Multi-word dictionary entries are matched first and greedily,
     * so "lap top" and "smart watch" become one unit rather than two.
     *
     * @return array<int,array{label:string,concept:?string,terms:string[]}>
     */
    public static function parse(string $query): array
    {
        self::load();
        $words = MeuSearchNormalizer::tokens($query);

        // CONTEXT-AWARE BUILDING DESIGNATORS.
        //
        // "A" typed on its own means Building A. "a" inside "a black wallet" is the
        // English article and means nothing at all — and in a corpus of English
        // descriptions it is in almost every row, so treating it as a building would
        // return the entire database. The discriminator is context: a bare designator is
        // a building only when it is the WHOLE query.
        //
        // The same rule rescues the Arabic rendering (اي) and the two-character ones
        // (M1, M2) without any special case for them.
        if (count($words) === 1 && isset(self::$designators[$words[0]])) {
            $id = self::$designators[$words[0]];
            return [[
                'label'   => $words[0],
                'concept' => $id,
                'terms'   => self::$concepts[$id],
            ]];
        }

        $units = [];
        $i = 0;
        $n = count($words);
        while ($i < $n) {
            $matched = false;
            // longest dictionary phrase first
            for ($len = min(self::$maxTermWords, $n - $i); $len >= 1; $len--) {
                $phrase = implode(' ', array_slice($words, $i, $len));
                if (isset(self::$termIndex[$phrase])) {
                    $ids = self::$termIndex[$phrase];
                    $terms = [];
                    foreach ($ids as $id) {
                        foreach (self::$concepts[$id] as $t) {
                            $terms[$t] = true;
                        }
                    }
                    $units[] = [
                        'label'   => $phrase,
                        'concept' => $ids[0],
                        'terms'   => array_keys($terms),
                    ];
                    $i += $len;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $word = $words[$i];
                // A single character that did not form part of a dictionary phrase carries
                // no information — it is the English article in "a black wallet", or the
                // stray letter left over once "Building A" has already been consumed as
                // one term. Requiring it to match would return every row or none.
                // The whole-query case ("A" by itself) was handled above, before this loop.
                if (mb_strlen($word, 'UTF-8') <= 1) {
                    $i++;
                    continue;
                }
                $fuzzy = self::resolveFuzzyTerm($word);
                if ($fuzzy !== null) {
                    $terms = [$word => true];      // keep the word the user typed as well
                    foreach ($fuzzy['ids'] as $id) {
                        foreach (self::$concepts[$id] as $t) {
                            $terms[$t] = true;
                        }
                    }
                    $units[] = [
                        'label'      => $word,
                        'concept'    => $fuzzy['ids'][0],
                        'terms'      => array_keys($terms),
                        'corrected'  => $fuzzy['term'],
                    ];
                } else {
                    $units[] = ['label' => $word, 'concept' => null, 'terms' => [$word]];
                }
                $i++;
            }
        }
        return $units;
    }

    /**
     * The sequence of concepts (and unknown literals) in a piece of normalised text,
     * using exact dictionary lookups only — no typo correction.
     *
     * Two texts with the same signature say the same thing in possibly different
     * languages: "apple watch" and "ساعه ابل" both reduce to
     * ['brand.apple', 'device.watch']. That is what the "exact translated match" tier
     * is, and it is why a search typed in Arabic puts the English report that means
     * exactly the same thing at the top.
     */
    public static function conceptSignature(string $normText): array
    {
        self::load();
        $words = $normText === '' ? [] : explode(' ', $normText);
        $sig = [];
        $i = 0;
        $n = count($words);
        while ($i < $n) {
            $hit = false;
            for ($len = min(self::$maxTermWords, $n - $i); $len >= 1; $len--) {
                $phrase = implode(' ', array_slice($words, $i, $len));
                if (isset(self::$termIndex[$phrase])) {
                    $sig[] = self::$termIndex[$phrase][0];
                    $i += $len;
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                $sig[] = '#' . $words[$i];     // an unknown word stands for itself
                $i++;
            }
        }
        sort($sig);
        return $sig;
    }

    // ------------------------------------------------------------------ matching

    /**
     * Decide how well one unit is satisfied by one field.
     *
     * @return array{q:float,kind:string} q is 0.0 when the unit is not satisfied at all.
     */
    /**
     * @param bool $exactOnly When true, only a whole-word or whole-phrase match counts:
     *   no prefix, no typo correction. Used for campus locations, where a near miss is a
     *   wrong building rather than a helpful guess — "m1" must never soften into "m2",
     *   and "gate 1" must never soften into "gate 2".
     */
    private static function matchUnit(array $unit, string $fieldNorm, array $fieldTokens, bool $exactOnly = false): array
    {
        $best = ['q' => 0.0, 'kind' => 'none'];
        $isOwnWord = false;
        foreach ($unit['terms'] as $term) {
            $termWords = explode(' ', $term);
            if (count($termWords) > 1) {
                // multi-word term: look for the phrase
                if (str_contains(' ' . $fieldNorm . ' ', ' ' . $term . ' ')) {
                    $q = ($term === $unit['label']) ? self::Q_EXACT : self::Q_SYNONYM;
                    if ($q > $best['q']) {
                        $best = ['q' => $q, 'kind' => $term === $unit['label'] ? 'exact' : 'synonym'];
                    }
                }
                continue;
            }
            if (in_array($term, $fieldTokens, true)) {
                $isOwnWord = $term === $unit['label'];
                $q = $isOwnWord ? self::Q_EXACT : self::Q_SYNONYM;
                if ($q > $best['q']) {
                    $best = ['q' => $q, 'kind' => $isOwnWord ? 'exact' : 'synonym'];
                }
            }
        }
        if ($best['q'] >= self::Q_SYNONYM) {
            return $best;
        }
        // Not a whole word anywhere. Allow a partial word, but only as a PREFIX and only
        // of the word the user actually typed — never of a dictionary synonym.
        //
        // Both restrictions are there to stop unrelated results, which is a real risk:
        // matching a synonym anywhere inside a word made a search for "شاحن" (charger)
        // return every Apple Watch, because the charger concept lists the synonym "cord"
        // and the word "record" contains it. Searching only for a prefix of what the user
        // typed keeps the useful behaviour — "charg" still finds "charger" — without that
        // class of accident. A whole-word synonym match is of course still exact, and is
        // handled above.
        if ($exactOnly) {
            return $best;          // a location is an exact match or it is a different place
        }
        $label = $unit['label'];
        if (mb_strlen($label, 'UTF-8') >= 3) {
            foreach ($fieldTokens as $tok) {
                if ($tok !== $label && str_starts_with($tok, $label)) {
                    if (self::Q_PREFIX > $best['q']) {
                        $best = ['q' => self::Q_PREFIX, 'kind' => 'prefix'];
                    }
                    break;
                }
            }
        }
        if ($best['q'] > 0.0) {
            return $best;
        }
        // last resort: a typo. Only on the words the user actually typed, never on a
        // dictionary synonym, and never on a short word.
        foreach ($fieldTokens as $tok) {
            if (MeuSearchNormalizer::isTypoOf($unit['label'], $tok)) {
                return ['q' => self::Q_FUZZY, 'kind' => 'fuzzy'];
            }
        }
        return $best;
    }

    /**
     * Score one document against the parsed query.
     *
     * @param array{title:string,text:string} $doc normalised title and full searchable text
     * @return array{tier:int,score:float,matched:int,kinds:string[]}|null null when the
     *         document does not satisfy the query at all.
     */
    public static function scoreDocument(array $units, array $doc, bool $relaxed = false): ?array
    {
        if ($units === []) {
            return ['tier' => self::T_ALL, 'score' => 0.0, 'matched' => 0, 'kinds' => []];
        }
        $titleNorm = $doc['title'];
        $textNorm  = $doc['text'];
        $titleTok  = $titleNorm === '' ? [] : explode(' ', $titleNorm);
        $textTok   = $textNorm === '' ? [] : explode(' ', $textNorm);

        $score = 0.0;
        $matched = 0;
        $kinds = [];
        $allInTitle = true;
        $worst = 'exact';
        $rank = ['exact' => 4, 'synonym' => 3, 'prefix' => 2, 'partial' => 2, 'fuzzy' => 1, 'none' => 0];

        $locNorm = $doc['loc'] ?? '';
        $locTok  = $locNorm === '' ? [] : explode(' ', $locNorm);

        foreach ($units as $unit) {
            $corrected = isset($unit['corrected']);

            // A campus location is matched against the report's LOCATION FIELD only.
            //
            // Two things follow from that, and both are requirements rather than
            // refinements. "Building A" cannot match a description that merely contains
            // the word "building"; and Building M1 cannot be reached by a search for
            // Building M2, because the location field holds one of them and the exact
            // token "m1" is not the exact token "m2" (two characters, so the fuzzy rule
            // gives them no edit budget and cannot bridge them either).
            if (self::isLocationConcept($unit['concept'] ?? null)) {
                $hit = self::matchUnit($unit, $locNorm, $locTok, true);
                if ($hit['q'] <= 0.0) {
                    $allInTitle = false;
                    $kinds[] = 'none';
                    $worst = 'none';
                    continue;
                }
                // A location match counts as a title-strength match: the place is part of
                // what identifies a report, not incidental prose.
                $score += $hit['q'] * self::W_TITLE;
                $matched++;
                $kind = $corrected ? 'fuzzy' : $hit['kind'];
                $kinds[] = $kind;
                if ($rank[$kind] < $rank[$worst]) {
                    $worst = $kind;
                }
                continue;
            }

            $inTitle = self::matchUnit($unit, $titleNorm, $titleTok);
            $inText  = self::matchUnit($unit, $textNorm, $textTok);
            $t = $inTitle['q'] * self::W_TITLE;
            $d = $inText['q'] * self::W_DESC;
            if ($t <= 0.0 && $d <= 0.0) {
                $allInTitle = false;
                $kinds[] = 'none';
                $worst = 'none';
                continue;
            }
            $matched++;
            if ($t >= $d) {
                $score += $t;
                $kind = $corrected ? 'fuzzy' : $inTitle['kind'];
                $kinds[] = $kind;
                if ($rank[$kind] < $rank[$worst]) {
                    $worst = $kind;
                }
            } else {
                $score += $d;
                $allInTitle = false;
                $kind = $corrected ? 'fuzzy' : $inText['kind'];
                $kinds[] = $kind;
                if ($rank[$kind] < $rank[$worst]) {
                    $worst = $kind;
                }
            }
        }

        $total = count($units);
        if ($matched === 0) {
            return null;
        }
        if ($matched < $total) {
            if (!$relaxed) {
                return null;     // strict pass: every concept must be satisfied
            }
            return ['tier' => self::T_RELAXED,
                    'score' => $score * ($matched / $total),
                    'matched' => $matched, 'kinds' => $kinds];
        }

        // Every concept satisfied. The tier follows the priority the brief sets out:
        //   exact > exact-translated > full phrase > all keywords > partial > typo.
        // The weakest single match decides, so one typo-corrected word puts the whole
        // result in the typo tier no matter how well the other words matched.
        $queryNorm = implode(' ', array_map(static fn($u) => $u['label'], $units));
        if ($worst === 'fuzzy') {
            $tier = self::T_FUZZY;
        } elseif ($worst === 'prefix' || $worst === 'partial') {
            $tier = self::T_PARTIAL;
        } elseif ($titleNorm === $queryNorm) {
            $tier = self::T_EXACT_TITLE;
        } elseif (self::conceptSignature($titleNorm) === self::conceptSignature($queryNorm)) {
            // the title says exactly the same thing, in either language
            $tier = self::T_ALL_TITLE;
        } elseif (str_contains(' ' . $titleNorm . ' ', ' ' . $queryNorm . ' ')) {
            $tier = self::T_PHRASE;
        } else {
            $tier = self::T_ALL;
        }
        // Prefer a title the query covers most of. "Laptop charger" is a better answer to
        // "charger" than "Spare charger number 139", even though both contain the word
        // exactly once. The factor is deliberately gentle (at most a 25% uplift) so it
        // nudges the order within a tier and never overrides the tier itself.
        $titleWords = $titleNorm === '' ? 0 : count($titleTok);
        if ($titleWords > 0) {
            $coverage = min(1.0, count($units) / $titleWords);
            $score *= 1.0 + 0.25 * $coverage;
        }
        return ['tier' => $tier, 'score' => $score, 'matched' => $matched, 'kinds' => $kinds];
    }

    /**
     * Rank a candidate set against a query.
     *
     * $rows must each carry Report_ID, Title, Description and (optionally) Search_Text,
     * Category/Category_Ar and Location/Location_Ar. Nothing else is read, so a caller
     * cannot accidentally expose a protected column through this function.
     *
     * @return array{rows:array,relaxed:bool} rows carry two extra keys, _tier and _score
     */
    public static function rank(array $rows, string $query): array
    {
        $units = self::parse($query);
        if ($units === []) {
            return ['rows' => $rows, 'relaxed' => false];
        }
        $docs = [];
        foreach ($rows as $i => $r) {
            $docs[$i] = [
                'title' => MeuSearchNormalizer::normalize((string)($r['Title'] ?? '')),
                'text'  => self::searchableText($r),
                // The location on its own. A location concept is matched against THIS and
                // nothing else, which is what keeps "Building A" out of every description
                // containing the word "building", and keeps the designator "A" from
                // matching the English article in "a black wallet".
                'loc'   => self::locationText($r),
            ];
        }
        foreach ([false, true] as $relaxed) {
            $hits = [];
            foreach ($rows as $i => $r) {
                $s = self::scoreDocument($units, $docs[$i], $relaxed);
                if ($s === null) {
                    continue;
                }
                $r['_tier'] = $s['tier'];
                $r['_score'] = $s['score'];
                $hits[] = $r;
            }
            if ($hits !== []) {
                usort($hits, static function (array $a, array $b): int {
                    return [$b['_tier'], $b['_score'], (string)($b['Created_At'] ?? ''), (int)$b['Report_ID']]
                       <=> [$a['_tier'], $a['_score'], (string)($a['Created_At'] ?? ''), (int)$a['Report_ID']];
                });
                return ['rows' => $hits, 'relaxed' => $relaxed];
            }
            if (count($units) < 2) {
                break;   // nothing to relax when there is only one concept
            }
        }
        return ['rows' => [], 'relaxed' => false];
    }

    /**
     * The normalised text of a report that search is allowed to look at.
     *
     * Title + Description + the category and campus-location names. Deliberately nothing
     * else — see the note at the top of this file. `Search_Text` is the same thing
     * precomputed at write time; it is used when present purely to save work.
     */
    /** Just the report's location, normalised, in both languages. */
    public static function locationText(array $row): string
    {
        $parts = [];
        foreach (['Location', 'Location_Ar'] as $k) {
            if (isset($row[$k]) && $row[$k] !== null && $row[$k] !== '') {
                $parts[] = MeuSearchNormalizer::normalize((string)$row[$k]);
            }
        }
        return trim(implode(' ', $parts));
    }

    /** Is this concept id a campus location? */
    public static function isLocationConcept(?string $id): bool
    {
        if ($id === null) {
            return false;
        }
        self::load();
        return isset(self::$locationConcepts[$id]);
    }

    public static function searchableText(array $row): string
    {
        $parts = [];
        if (isset($row['Search_Text']) && trim((string)$row['Search_Text']) !== '') {
            $parts[] = (string)$row['Search_Text'];
        } else {
            $parts[] = MeuSearchNormalizer::normalize((string)($row['Title'] ?? ''));
            $parts[] = MeuSearchNormalizer::normalize((string)($row['Description'] ?? ''));
        }
        foreach (['Category', 'Category_Ar', 'Location', 'Location_Ar'] as $k) {
            if (isset($row[$k]) && $row[$k] !== null && $row[$k] !== '') {
                $parts[] = MeuSearchNormalizer::normalize((string)$row[$k]);
            }
        }
        return trim(implode(' ', array_filter($parts, static fn($p) => $p !== '')));
    }

    /**
     * The value stored in `reports.Search_Text` — built from the two public fields only.
     * Keeping this in one function is what makes the "no secret clue is ever indexed"
     * guarantee checkable.
     */
    public static function indexValue(string $title, string $description): string
    {
        return trim(MeuSearchNormalizer::normalize($title) . ' ' . MeuSearchNormalizer::normalize($description));
    }

    /**
     * Every normalised word that should be highlighted for this query, so the view can
     * mark them in the public text. Dictionary synonyms are included, which is why a
     * search in Arabic highlights the English words it actually matched.
     */
    public static function highlightTerms(string $query): array
    {
        $terms = [];
        foreach (self::parse($query) as $unit) {
            foreach ($unit['terms'] as $t) {
                if (mb_strlen($t, 'UTF-8') >= 2) {
                    $terms[$t] = true;
                }
            }
        }
        $out = array_keys($terms);
        usort($out, static fn($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
        return $out;
    }

    /**
     * A short, human explanation of how the query was understood, for the interface.
     * Returns the concept labels so the user can see that "ساعة" was read as "watch".
     */
    public static function explain(string $query): array
    {
        $out = [];
        foreach (self::parse($query) as $unit) {
            $out[] = ['label' => $unit['label'], 'concept' => $unit['concept'],
                      'corrected' => $unit['corrected'] ?? null];
        }
        return $out;
    }
}
