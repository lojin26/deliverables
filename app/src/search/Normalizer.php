<?php
/**
 * Text normalisation for the bilingual search (Arabic + English).
 *
 * The job of this class is to reduce two pieces of text that a person would call "the
 * same" to one identical string, so that comparing them is a plain equality test. It
 * touches ONLY the copy used for searching — the stored Title and Description are never
 * modified and are always displayed exactly as the reporter typed them.
 *
 * What it does, and why each step is needed for Arabic:
 *
 *   - Diacritics (harakat) are optional in written Arabic. "سَاعَة" and "ساعة" are the
 *     same word, so the marks are removed.
 *   - Tatweel (ـ) is a typographic stretch with no meaning: "ســاعة" → "ساعة".
 *   - The alef forms أ إ آ ٱ ٲ ٳ are routinely written as a bare ا. "أبل" and "ابل" are
 *     the same brand, so they all fold to ا. This single rule is why "ساعة آبل" could
 *     never be found by a search for "ساعة ابل" before.
 *   - Alef maqsura ى is frequently typed as ي (and the reverse), so they fold together.
 *   - Teh marbuta ة is frequently typed as ه at the end of a word: "محفظة" / "محفظه".
 *   - Hamza carriers ؤ ئ fold to و ي, and the standalone ء is dropped.
 *   - Arabic-Indic digits ٠١٢ and the extended Persian forms ۰۱۲ fold to 0 1 2.
 *   - Latin text is lower-cased and common accents are folded (café → cafe).
 *   - Every punctuation mark, Arabic or Latin, becomes a space, and runs of whitespace
 *     collapse to one. This also makes "Apple-Watch", "Apple_Watch" and "Apple Watch"
 *     identical.
 *
 * A deliberate limitation, recorded honestly: folding ى→ي and ة→ه merges a small number
 * of genuinely different Arabic words (for example على "on" and علي a name). For a
 * lost-property search that trade is worth it, because the alternative is failing to find
 * an item because of a spelling most people do not think about. The same folding is
 * applied to the stored text and to the query, so the two always agree.
 */
declare(strict_types=1);

final class MeuSearchNormalizer
{
    /** Arabic diacritics (harakat, shadda, sukun, superscript alef) and tatweel. */
    private const STRIP = '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u';

    /** Letter foldings applied after the marks above are removed. */
    private const FOLD = [
        // alef family -> bare alef
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ٲ' => 'ا', 'ٳ' => 'ا', 'ٵ' => 'ا',
        // ya family
        'ى' => 'ي', 'ئ' => 'ي', 'ٸ' => 'ي', 'ۍ' => 'ي', 'ې' => 'ي', 'ی' => 'ي',
        // waw family
        'ؤ' => 'و', 'ٶ' => 'و', 'ۇ' => 'و', 'ۋ' => 'و',
        // teh marbuta -> heh
        'ة' => 'ه',
        // standalone hamza carries no sound people reliably type
        'ء' => '',
        // Persian/Urdu letters people sometimes use for Arabic sounds
        'ک' => 'ك', 'گ' => 'ك', 'پ' => 'ب', 'چ' => 'ج', 'ژ' => 'ز', 'ۀ' => 'ه', 'ہ' => 'ه',
    ];

    /** Arabic-Indic and extended Arabic-Indic digits -> ASCII. */
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** Common Latin accents -> plain ASCII. */
    private const LATIN = [
        'á'=>'a','à'=>'a','â'=>'a','ä'=>'a','ã'=>'a','å'=>'a','ā'=>'a',
        'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','ē'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ī'=>'i',
        'ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','ø'=>'o','ō'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ū'=>'u',
        'ñ'=>'n','ç'=>'c','ß'=>'ss','œ'=>'oe','æ'=>'ae',
    ];

    /**
     * Normalise a string for searching. Idempotent: normalise(normalise($s)) === normalise($s).
     */
    public static function normalize(?string $text): string
    {
        $s = (string)$text;
        if ($s === '') {
            return '';
        }
        // Compose/decompose differences (e.g. a + combining acute vs á) before anything else.
        if (class_exists('Normalizer', false) === false && function_exists('normalizer_normalize')) {
            $s = (string)normalizer_normalize($s, \Normalizer::FORM_KC);
        }
        $s = mb_strtolower($s, 'UTF-8');
        $s = (string)preg_replace(self::STRIP, '', $s);
        $s = strtr($s, self::FOLD);
        $s = strtr($s, self::DIGITS);
        $s = strtr($s, self::LATIN);
        // Anything that is not a letter or a digit becomes a separator. \p{L} keeps Arabic
        // and Latin letters alike; this is what turns "Apple-Watch" into "apple watch".
        $s = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }

    /** Normalise and split into tokens. Empty string gives an empty array. */
    public static function tokens(?string $text): array
    {
        $n = self::normalize($text);
        return $n === '' ? [] : explode(' ', $n);
    }

    /** True when the string contains Arabic script. */
    public static function hasArabic(?string $text): bool
    {
        return (bool)preg_match('/\p{Arabic}/u', (string)$text);
    }

    /**
     * Edit distance that is safe for Arabic and counts a transposition as ONE edit.
     *
     * Two reasons this is not PHP's built-in levenshtein():
     *
     *  1. levenshtein() counts BYTES. Every Arabic letter is two bytes, so it reports
     *     roughly double the real distance — measured on this project's own vocabulary,
     *     "ساعات"/"ساعه" comes back as 4 instead of 2. A budget of 2 edits would
     *     silently become a budget of one Arabic letter.
     *  2. It has no transposition rule, so swapping two adjacent letters costs 2. But
     *     swapping adjacent letters is one of the commonest typing mistakes:
     *     "wacth" for "watch" is a single slip of the fingers, and a plain Levenshtein
     *     budget of 1 would refuse to correct it.
     *
     * This is the optimal string alignment (Damerau-Levenshtein) distance over
     * CHARACTERS. It short-circuits as soon as the distance cannot come under $max,
     * which keeps the fuzzy pass cheap.
     */
    public static function editDistance(string $a, string $b, int $max = 2): int
    {
        if ($a === $b) {
            return 0;
        }
        $x = mb_str_split($a, 1, 'UTF-8');
        $y = mb_str_split($b, 1, 'UTF-8');
        $la = count($x);
        $lb = count($y);
        if (abs($la - $lb) > $max) {
            return $max + 1;
        }
        if ($la === 0 || $lb === 0) {
            return max($la, $lb);
        }
        $prev2 = null;                 // row i-2, needed for the transposition rule
        $prev = range(0, $lb);
        for ($i = 1; $i <= $la; $i++) {
            $cur = [$i];
            $best = $i;
            for ($j = 1; $j <= $lb; $j++) {
                $cost = $x[$i - 1] === $y[$j - 1] ? 0 : 1;
                $d = min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + $cost);
                // adjacent transposition: "watch" -> "wacth" is one edit, not two
                if ($i > 1 && $j > 1 && $x[$i - 1] === $y[$j - 2] && $x[$i - 2] === $y[$j - 1]) {
                    $d = min($d, $prev2[$j - 2] + 1);
                }
                $cur[$j] = $d;
                $best = min($best, $d);
            }
            if ($best > $max) {
                return $max + 1;   // no cell in this row can still lead to <= $max
            }
            $prev2 = $prev;
            $prev = $cur;
        }
        return $prev[$lb];
    }

    /**
     * Is $candidate plausibly what the user meant when they typed $word?
     *
     * Edit distance alone is not enough, because short words crowd together. Arabic shows
     * it most sharply: ساعة (watch) and قاعة (hall) are one edit apart and mean entirely
     * different things, so a bare one-edit budget made a search for "ساعة" return a
     * report about a lecture hall.
     *
     * The extra condition is that the FIRST letter must agree. People mistype the middle
     * and the end of a word — a doubled letter, a swapped pair, a dropped vowel — far more
     * often than its first letter, and every example in the brief keeps its first letter:
     * Aple, Wacth, Iphne, Samsng, Labtop. Requiring it costs nothing real and removes a
     * whole family of wrong matches. Search engines call this a fuzzy prefix length.
     */
    public static function isTypoOf(string $word, string $candidate): bool
    {
        if ($word === '' || $candidate === '' || $word === $candidate) {
            return false;
        }
        $budget = self::fuzzyBudget($word);
        if ($budget === 0) {
            return false;
        }
        if (mb_substr($word, 0, 1, 'UTF-8') !== mb_substr($candidate, 0, 1, 'UTF-8')) {
            return false;
        }
        if (abs(mb_strlen($word, 'UTF-8') - mb_strlen($candidate, 'UTF-8')) > $budget) {
            return false;
        }
        return self::editDistance($word, $candidate, $budget) <= $budget;
    }

    /**
     * How many edits to tolerate for a token of this length.
     * Short tokens get none: allowing one edit on a three-letter word matches far too
     * much, which is exactly the "excessive unrelated matches" the brief warns against.
     */
    public static function fuzzyBudget(string $token): int
    {
        $len = mb_strlen($token, 'UTF-8');
        if ($len <= 3) {
            return 0;
        }
        if ($len <= 5) {
            return 1;
        }
        return 2;
    }
}
