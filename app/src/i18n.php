<?php
/**
 * Bilingual interface support (English / Arabic) with right-to-left handling.
 *
 * Design notes
 * ------------
 * - Translations are plain PHP arrays in `src/lang/<code>.php`, keyed by a dotted string
 *   such as `nav.search`. No external library and no build step, so the project stays
 *   maintainable by the team.
 * - English is the FALLBACK language. If an Arabic key is missing the English text is
 *   shown rather than an empty space or a raw key, so a partial translation can never
 *   blank out part of a page.
 * - Database values are never translated in storage. Statuses, roles and report types are
 *   stored in English (`Active`, `Verified`, `Student`, …) exactly as Table 5.2 defines
 *   them, and are translated only for display through `t('status.Active')` and friends.
 *   The seeded reference data (categories, campus locations) is the one exception: it is
 *   user-visible content rather than a code value, so it carries an Arabic column in the
 *   database — see `categories.Name_Ar` and `locations.Name_Ar` in Table 5.2.
 */
declare(strict_types=1);

/** The languages the interface is offered in: code => [native name, text direction]. */
function languages(): array
{
    return [
        'en' => ['label' => 'English', 'dir' => 'ltr', 'html_lang' => 'en'],
        'ar' => ['label' => 'العربية', 'dir' => 'rtl', 'html_lang' => 'ar'],
    ];
}

/** True when $code is a language this application offers. */
function is_supported_lang(string $code): bool
{
    return array_key_exists($code, languages());
}

/**
 * The language for this request.
 *
 * Order of preference: an explicit choice stored in the session, then a returning
 * visitor's cookie, then the browser's Accept-Language header, then English.
 */
function lang(): string
{
    static $resolved = null;
    if ($resolved !== null && empty($GLOBALS['__clf_lang_dirty'])) {
        return $resolved;
    }
    unset($GLOBALS['__clf_lang_dirty']);
    $candidates = [
        $_SESSION['lang'] ?? null,
        $_COOKIE['clf_lang'] ?? null,
        preferred_browser_lang(),
    ];
    foreach ($candidates as $c) {
        if (is_string($c) && is_supported_lang($c)) {
            return $resolved = $c;
        }
    }
    return $resolved = 'en';
}

/** The first supported language in the browser's Accept-Language header, or null. */
function preferred_browser_lang(): ?string
{
    $header = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    if ($header === '') {
        return null;
    }
    foreach (explode(',', $header) as $part) {
        $code = strtolower(trim(explode(';', $part)[0]));
        $code = substr($code, 0, 2);          // "ar-JO" -> "ar"
        if (is_supported_lang($code)) {
            return $code;
        }
    }
    return null;
}

/**
 * Choose a language for this session. Remembered for a year in a cookie so the choice
 * survives logging out, which is where a visitor usually switches it.
 */
function set_lang(string $code): void
{
    if (!is_supported_lang($code)) {
        return;
    }
    $_SESSION['lang'] = $code;
    if (!headers_sent()) {
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie('clf_lang', $code, [
            'expires'  => time() + 31536000,
            'path'     => base_path(),
            'httponly' => false,   // read only by the server; not secret
            'secure'   => $https,
            'samesite' => 'Lax',
        ]);
    }
    // a later call to lang() in the same request must see the new value
    lang_reset();
}

/**
 * Forget the resolved language so the next call to lang() re-reads the session, the
 * cookie and the browser header. Used by set_lang() and by the tests.
 */
function lang_reset(): void
{
    $GLOBALS['__clf_lang_dirty'] = true;
}

/** Text direction for the current language: 'ltr' or 'rtl'. */
function text_dir(): string
{
    return languages()[lang()]['dir'];
}

/** True when the current language is written right to left. */
function is_rtl(): bool
{
    return text_dir() === 'rtl';
}

/** Load (once per language) and return the translation table. */
function translations(string $code): array
{
    static $cache = [];
    if (!isset($cache[$code])) {
        $file = __DIR__ . '/lang/' . $code . '.php';
        $cache[$code] = is_file($file) ? (array)require $file : [];
    }
    return $cache[$code];
}

/**
 * Translate a key for the current language.
 *
 * Placeholders are written `:name` and replaced from $vars. Values are inserted as-is;
 * the caller escapes the result for HTML, exactly as it does for any other string.
 *
 *   t('claim.incorrect', ['count' => 3])   ->  "That does not match. Attempts left: 3." 
 */
function t(string $key, array $vars = []): string
{
    $table = translations(lang());
    $text = $table[$key] ?? null;
    if ($text === null && lang() !== 'en') {
        $text = translations('en')[$key] ?? null;   // fall back to English
    }
    if ($text === null) {
        $text = $key;                               // last resort: show the key
    }
    // Substitute the LONGEST placeholder names first. One placeholder name can be a
    // prefix of another — `:page` and `:pages` in the search pager are a real example —
    // and replacing the short one first turns ":pages" into "1s", because its ":page"
    // part has already been consumed. Sorting by length removes the whole class of fault
    // rather than renaming one key away from it.
    if ($vars !== []) {
        $names = array_keys($vars);
        usort($names, static fn($a, $b) => strlen((string)$b) <=> strlen((string)$a));
        foreach ($names as $name) {
            $text = str_replace(':' . $name, (string)$vars[$name], $text);
        }
    }
    return $text;
}

/** True when the key exists in the given language (used by the tests). */
function has_translation(string $key, string $code): bool
{
    return array_key_exists($key, translations($code));
}

/**
 * The display name of a reference row (category or campus location) in the current
 * language, falling back to the English column when the Arabic one is empty.
 */
function ref_name(array $row, string $col = 'Name'): string
{
    if (lang() === 'ar') {
        $ar = trim((string)($row[$col . '_Ar'] ?? ''));
        if ($ar !== '') {
            return $ar;
        }
    }
    return (string)($row[$col] ?? '');
}

/**
 * Format an integer for the current language. Arabic uses Eastern Arabic-Indic digits in
 * running text on many campuses, but the demonstration keeps Western digits because the
 * database values, report ids and timings are read aloud and compared during the viva.
 * Kept as a single function so the team can change that decision in one place.
 */
function num(int|float $n): string
{
    return (string)$n;
}
