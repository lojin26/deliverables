<?php
/**
 * Bilingual interface (English / Arabic) and right-to-left support.
 *
 * These assertions guard the parts of the feature that fail *silently*: a missing
 * translation key renders as the raw key on the page, a physical `left`/`right` in the
 * stylesheet looks right in English and wrong in Arabic, and a missing RTL stylesheet
 * turns every Arabic page into a left-to-right one. None of that throws an error, so
 * only a test catches it.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== Bilingual interface ==\n";

$ROOT  = dirname(__DIR__);
$EN    = require $ROOT . '/src/lang/en.php';
$AR    = require $ROOT . '/src/lang/ar.php';

/** Restore the pinned test language after a case changes it. */
$useLang = static function (string $code): void {
    $_SESSION['lang'] = $code;
    lang_reset();
};

// ---------------------------------------------------------------------------
// 1. The two catalogues must stay in step. A key present in one and missing from
//    the other is the classic way a translation rots.
// ---------------------------------------------------------------------------
T::check('1 English catalogue is substantial', count($EN) >= 250, 'keys=' . count($EN));
T::eq('1b every English key exists in Arabic', [], array_values(array_diff(array_keys($EN), array_keys($AR))));
T::eq('1c no Arabic key is missing from English', [], array_values(array_diff(array_keys($AR), array_keys($EN))));

$emptyEn = array_keys(array_filter($EN, static fn($v) => trim((string)$v) === ''));
$emptyAr = array_keys(array_filter($AR, static fn($v) => trim((string)$v) === ''));
T::eq('1d no empty English value', [], $emptyEn);
T::eq('1e no empty Arabic value', [], $emptyAr);

// A placeholder that exists in one language but not the other produces a literal
// ":name" on the page in the language that lost it.
$placeholderMismatch = [];
foreach ($EN as $k => $v) {
    preg_match_all('/:[a-z_]+/', (string)$v, $a);
    preg_match_all('/:[a-z_]+/', (string)($AR[$k] ?? ''), $b);
    $x = array_unique($a[0]); sort($x);
    $y = array_unique($b[0]); sort($y);
    if ($x !== $y) {
        $placeholderMismatch[] = $k;
    }
}
T::eq('1f placeholders match in both languages', [], $placeholderMismatch);

// Arabic values should actually be Arabic. A handful are deliberately Latin
// (the language names themselves), so check the proportion rather than every row.
$arabicLooking = 0;
foreach ($AR as $v) {
    if (preg_match('/\p{Arabic}/u', (string)$v)) {
        $arabicLooking++;
    }
}
T::check('1g the Arabic catalogue is really Arabic',
    $arabicLooking > count($AR) * 0.9, $arabicLooking . ' of ' . count($AR) . ' contain Arabic script');

// ---------------------------------------------------------------------------
// 2. Language resolution: session, then cookie, then browser, then English.
// ---------------------------------------------------------------------------
$savedCookie = $_COOKIE;
$savedServer = $_SERVER;

$_SESSION = []; $_COOKIE = []; unset($_SERVER['HTTP_ACCEPT_LANGUAGE']); lang_reset();
T::eq('2 default language is English', 'en', lang());
T::eq('2b default direction is ltr', 'ltr', text_dir());
T::check('2c default is not right to left', !is_rtl());

$useLang('ar');
T::eq('2d session choice wins', 'ar', lang());
T::eq('2e Arabic is right to left', 'rtl', text_dir());
T::check('2f is_rtl() true for Arabic', is_rtl());

$_SESSION = []; $_COOKIE = ['clf_lang' => 'ar']; lang_reset();
T::eq('2g cookie is used when the session is empty', 'ar', lang());

$_SESSION = []; $_COOKIE = []; $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'ar-JO,ar;q=0.9,en;q=0.8'; lang_reset();
T::eq('2h Accept-Language is honoured', 'ar', lang());

$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr-FR,fr;q=0.9'; lang_reset();
T::eq('2i an unsupported browser language falls back to English', 'en', lang());

$_SESSION = ['lang' => 'zz']; lang_reset();
T::eq('2j an unknown code is ignored', 'en', lang());

T::check('2k only en and ar are offered', array_keys(languages()) === ['en', 'ar']);
T::check('2l is_supported_lang accepts ar', is_supported_lang('ar'));
T::check('2m is_supported_lang rejects nonsense', !is_supported_lang('../etc/passwd'));

$_COOKIE = $savedCookie; $_SERVER = $savedServer;

// ---------------------------------------------------------------------------
// 3. t() — translation, placeholders and the English fallback.
// ---------------------------------------------------------------------------
$useLang('en');
T::eq('3 English lookup', $EN['nav.search'], t('nav.search'));
$useLang('ar');
T::eq('3b Arabic lookup', $AR['nav.search'], t('nav.search'));
T::check('3c Arabic differs from English', t('nav.search') !== $EN['nav.search']);

$useLang('en');
T::eq('3d placeholder is substituted', 'Welcome, Lina', t('dash.welcome', ['name' => 'Lina']));
$useLang('ar');
T::check('3e placeholder is substituted in Arabic too',
    str_contains(t('dash.welcome', ['name' => 'لينا']), 'لينا'));
T::check('3f no un-substituted placeholder remains',
    !str_contains(t('dash.welcome', ['name' => 'X']), ':name'));

T::eq('3g an unknown key returns the key itself', 'no.such.key.exists', t('no.such.key.exists'));
T::check('3h has_translation finds a real key', has_translation('nav.search', 'ar'));
T::check('3i has_translation rejects a missing key', !has_translation('no.such.key', 'ar'));

// ---------------------------------------------------------------------------
// 4. Reference data: the Arabic column is used, and it falls back cleanly.
// ---------------------------------------------------------------------------
$db = fresh_db();
$cats = $db->query('SELECT * FROM categories ORDER BY Category_ID')->fetchAll();
$locs = $db->query('SELECT * FROM locations ORDER BY Location_ID')->fetchAll();
T::eq('4 categories seeded', 8, count($cats));
$canonLocs = require dirname(__DIR__) . '/src/search/locations.php';
// Derived from src/search/locations.php rather than typed here, so changing the approved
// list for another campus does not mean hunting for a hard-coded 16 in the test suite.
T::eq('4b every approved location is seeded', count($canonLocs), count($locs));
T::check('4b0 every seeded location carries a stable Code', (function (array $locs): bool {
    foreach ($locs as $l) {
        if (trim((string)($l['Code'] ?? '')) === '') {
            return false;
        }
    }
    return true;
})($locs));

// The Arabic must survive the trip through the database BYTE FOR BYTE. This is the
// assertion that catches a mis-encoded load: the `mysql` client often defaults to
// latin1, and loading a UTF-8 seed through it double-encodes every Arabic character.
// The damage is invisible from that same client — it reads its own mistake back
// correctly — and only shows up as mojibake ("Ø¥Ù„ÙƒØª…") once PDO reads it.
// seed.sql guards against it with /*!40101 SET NAMES utf8mb4 */.
$electronics = null;
foreach ($cats as $c) {
    if ($c['Name'] === 'Electronics') {
        $electronics = $c;
    }
}
T::check('4b1 the seeded Electronics row exists', $electronics !== null);
T::eq('4b2 its Arabic name survived the database round trip byte for byte',
    'إلكترونيات', (string)($electronics['Name_Ar'] ?? ''));
T::check('4b3 every Arabic reference name is valid UTF-8', (function (array $cats, array $locs): bool {
    foreach (array_merge($cats, $locs) as $row) {
        foreach (['Name_Ar', 'Campus_Area_Ar'] as $col) {
            $v = $row[$col] ?? null;
            if ($v !== null && $v !== '' && !mb_check_encoding((string)$v, 'UTF-8')) {
                return false;
            }
        }
    }
    return true;
})($cats, $locs));
T::check('4b4 no Arabic reference name is double-encoded', (function (array $cats, array $locs): bool {
    // A double-encoded Arabic string is made of characters in the Latin-1 Supplement
    // block (Ã, Ø, Ù …) and contains no Arabic script at all.
    foreach (array_merge($cats, $locs) as $row) {
        foreach (['Name_Ar', 'Campus_Area_Ar'] as $col) {
            $v = (string)($row[$col] ?? '');
            if ($v !== '' && !preg_match('/\p{Arabic}/u', $v)) {
                return false;
            }
        }
    }
    return true;
})($cats, $locs));

$missingCat = array_filter($cats, static fn($c) => trim((string)($c['Name_Ar'] ?? '')) === '');
$missingLoc = array_filter($locs, static fn($l) => trim((string)($l['Name_Ar'] ?? '')) === ''
                                               || trim((string)($l['Campus_Area_Ar'] ?? '')) === '');
T::eq('4c every category has an Arabic name', 0, count($missingCat));
T::eq('4d every location has Arabic name and area', 0, count($missingLoc));

$useLang('ar');
T::eq('4e ref_name returns the Arabic name', $cats[0]['Name_Ar'], ref_name($cats[0]));
T::eq('4f ref_name handles a second column', $locs[0]['Campus_Area_Ar'], ref_name($locs[0], 'Campus_Area'));
T::eq('4g ref_name falls back when the Arabic column is empty',
    'Electronics', ref_name(['Name' => 'Electronics', 'Name_Ar' => '']));
T::eq('4h ref_name falls back when the column is absent',
    'Electronics', ref_name(['Name' => 'Electronics']));
$useLang('en');
T::eq('4i English keeps the English name', $cats[0]['Name'], ref_name($cats[0]));

// The lists must be sorted by the name the visitor actually reads. Sorting always by the
// English column left the Arabic list in English alphabetical order, which looks
// arbitrary to an Arabic reader.
require_once dirname(__DIR__) . '/src/controllers/reports_ctl.php';
$useLang('en');
T::eq('4l English sorts by the English column', 'Name', ref_order_expr());
$useLang('ar');
T::check('4m Arabic sorts by the Arabic column', str_contains(ref_order_expr(), 'Name_Ar'), ref_order_expr());
$sortedAr = $db->query('SELECT Name_Ar FROM categories ORDER BY ' . ref_order_expr())->fetchAll(PDO::FETCH_COLUMN);
$expectAr = $sortedAr;
sort($expectAr, SORT_STRING);
T::eq('4n the Arabic list really comes back in Arabic order', $expectAr, $sortedAr);
$useLang('en');

// Statuses and roles are stored in English and translated only for display.
$storedStatuses = $db->query('SELECT DISTINCT Status FROM reports')->fetchAll(PDO::FETCH_COLUMN);
$nonEnglish = array_filter($storedStatuses, static fn($s) => preg_match('/\p{Arabic}/u', (string)$s));
T::eq('4j no Arabic text is stored in reports.Status', [], array_values($nonEnglish));
$useLang('ar');
T::check('4k but a status displays in Arabic', (bool)preg_match('/\p{Arabic}/u', t('status.Active')));
$useLang('en');

// ---------------------------------------------------------------------------
// 5. Every key the application actually uses must exist in BOTH catalogues.
//    A missing key renders as the raw key on the page and nothing else complains.
// ---------------------------------------------------------------------------
$used = [];
$dirs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/src'));
foreach ($dirs as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $src = (string)file_get_contents($file->getPathname());
    // Strip comments first: a doc-comment example is not a real call site.
    $src = (string)preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $src);
    // t('literal.key'). A key written as a prefix for concatenation — t('status.' . $x) —
    // ends in a dot and is not a key in its own right; those families are checked by 5d.
    if (preg_match_all("/\bt\(\s*'([a-zA-Z0-9_.]+)'/", $src, $m)) {
        foreach ($m[1] as $k) {
            if (str_ends_with($k, '.')) {
                continue;
            }
            $used[$k] = basename((string)$file->getPathname());
        }
    }
}
T::check('5 the application really uses the catalogue', count($used) >= 100, 'distinct keys used: ' . count($used));

$missingEn = [];
$missingAr = [];
foreach ($used as $k => $where) {
    if (!array_key_exists($k, $EN)) { $missingEn[] = "$k ($where)"; }
    if (!array_key_exists($k, $AR)) { $missingAr[] = "$k ($where)"; }
}
T::eq('5b every key used exists in English', [], $missingEn);
T::eq('5c every key used exists in Arabic', [], $missingAr);

/**
 * Every status value the schema allows, read out of the SQLite DDL's CHECK constraints
 * and the MySQL DDL's ENUMs. Derived rather than listed so a status added to the schema
 * without a translation fails this suite instead of reaching a user as a raw key.
 */
function schema_sql(): string
{
    $root = dirname(__DIR__);
    return (string)file_get_contents($root . '/sql/schema.sqlite.sql')
         . "\n" . (string)file_get_contents($root . '/sql/schema.mysql.sql');
}

/**
 * The CREATE TABLE body for one table, from both schema files.
 *
 * Needed because a vocabulary belongs to a TABLE, not to the schema as a whole. The
 * custody workflow introduced a second column called Status whose values are translated
 * under their own `custody.` prefix; scraping every `Status IN (…)` in the file at once
 * would demand a `status.Received` key that should not exist, and — worse — would let a
 * genuinely missing key hide behind a key written for a different table.
 */
function table_ddl(string $table): string
{
    $out = '';
    if (preg_match_all('/CREATE TABLE\s+`?' . preg_quote($table, '/') . '`?\s*\((.*?)\n\)/is', schema_sql(), $m)) {
        $out = implode("\n", $m[1]);
    }
    return $out;
}

/** Every value a named column of a named table may hold, from its CHECK or its ENUM. */
function enum_values(string $table, string $column): array
{
    $ddl = table_ddl($table);
    $out = [];
    $patterns = [
        '/' . preg_quote($column, '/') . '\s+ENUM\s*\(([^)]*)\)/i',
        '/' . preg_quote($column, '/') . '\s+IN\s*\(([^)]*)\)/i',
    ];
    foreach ($patterns as $re) {
        if (preg_match_all($re, $ddl, $m)) {
            foreach ($m[1] as $list) {
                if (preg_match_all("/'([A-Za-z_]+)'/", $list, $vals)) {
                    foreach ($vals[1] as $v) {
                        $out[$v] = true;
                    }
                }
            }
        }
    }
    ksort($out);
    return array_keys($out);
}

/**
 * The vocabulary translated under the `status.` prefix: every Status column EXCEPT
 * custody's, which has its own prefix, plus Account_Status.
 */
function status_values_from_schema(): array
{
    $out = [];
    foreach (['reports', 'matches_', 'handover_attempts', 'disputes'] as $table) {
        foreach (enum_values($table, 'Status') as $v) {
            $out[$v] = true;
        }
    }
    foreach (enum_values('users', 'Account_Status') as $v) {
        $out[$v] = true;
    }
    ksort($out);
    return array_keys($out);
}

// The dynamic families: t('status.' . $v), t('role.' . $v), t('type.' . $v).
// Every value the database can hold must have a key.
$dynamic = [
    // NOTE: this list is derived from the schema below, not written by hand. An earlier
    // hand-written version omitted 'Resolved' and therefore failed to notice that
    // status.Resolved was missing from both catalogues, which rendered the raw key on a
    // resolved dispute. Deriving it from the DDL means a new status cannot slip through.
    'status.' => status_values_from_schema(),
    // Derived from the schema for the same reason the status list is. It used to be
    // written by hand as ['Student','Staff','Admin'], and when the Campus Security role
    // was added that hand-written list would have kept passing while role.Security was
    // missing — the precise failure this suite already exists to prevent.
    'role.'   => enum_values('users', 'Role'),
    'type.'   => enum_values('reports', 'Report_Type'),
    // The physical custody vocabulary has its own prefix, because it answers a different
    // question (where the item IS) from reports.Status (what the listing is).
    'custody.' => enum_values('custody', 'Status'),
    'handover.label.' => ['none','Awaiting_First','Awaiting_Second','Completed','Expired'],
];
$missingDynamic = [];
foreach ($dynamic as $prefix => $values) {
    foreach ($values as $v) {
        foreach (['en' => $EN, 'ar' => $AR] as $code => $table) {
            if (!array_key_exists($prefix . $v, $table)) {
                $missingDynamic[] = $prefix . $v . " ($code)";
            }
        }
    }
}
T::eq('5d every database value has a display key in both languages', [], $missingDynamic);

// ---------------------------------------------------------------------------
// 6. The stylesheet must be direction-neutral, and both Bootstrap builds present.
// ---------------------------------------------------------------------------
$css = (string)file_get_contents($ROOT . '/public/assets/css/styles.css');
$cssNoComments = (string)preg_replace('#/\*.*?\*/#s', '', $css);
$physical = [];
foreach (['margin-left', 'margin-right', 'padding-left', 'padding-right',
          'border-left', 'border-right', 'text-align: left', 'text-align: right',
          'left:', 'right:', 'float: left', 'float: right'] as $prop) {
    if (stripos($cssNoComments, $prop) !== false) {
        $physical[] = $prop;
    }
}
T::eq('6 the theme uses no physical left/right properties', [], $physical);
T::check('6b the theme uses logical properties instead',
    str_contains($cssNoComments, 'inline-start') || str_contains($cssNoComments, 'inline-end'));

foreach (['bootstrap.min.css' => 'LTR', 'bootstrap.rtl.min.css' => 'RTL',
          'bootstrap.bundle.min.js' => 'JS'] as $f => $what) {
    $path = $ROOT . '/public/assets/vendor/bootstrap/' . $f;
    T::check('6c vendored Bootstrap ' . $what . ' is present',
        is_file($path) && filesize($path) > 50000, $f);
}

$layout = (string)file_get_contents($ROOT . '/src/views/layout.php');
T::check('6d the layout serves the RTL build for Arabic', str_contains($layout, 'bootstrap.rtl.min.css'));
T::check('6e the layout sets lang and dir on <html>',
    str_contains($layout, 'dir="<?= e($dir) ?>"') || str_contains($layout, 'dir='));
T::check('6f no stylesheet is fetched from a CDN',
    !str_contains($layout, 'cdn.jsdelivr.net'),
    'an offline demonstration must still be styled');

// ---------------------------------------------------------------------------
// 7. The language switcher cannot be turned into an open redirect.
// ---------------------------------------------------------------------------
$_SERVER['SCRIPT_NAME'] = '/index.php';
$hostile = ['https://evil.example.com', '//evil.example.com', 'javascript:alert(1)',
            '../../etc/passwd', 'not-a-route', '', 'http://evil.example.com/x'];
$leaks = [];
foreach ($hostile as $h) {
    $u = safe_internal_url($h, 'home');
    if (!str_starts_with($u, '/index.php?r=home')) {
        $leaks[] = $h . ' -> ' . $u;
    }
}
T::eq('7 a hostile return path always falls back to a known route', [], $leaks);
T::eq('7b a legitimate route survives', '/index.php?r=search', safe_internal_url('search', 'home'));
T::check('7c a legitimate route keeps its parameters',
    str_contains(safe_internal_url('reports/view?id=502', 'home'), 'id=502'));
T::check('7d every route in the table is accepted', (function (): bool {
    foreach (known_routes() as $r) {
        if (safe_internal_url($r, 'home') === '/index.php?r=home' && $r !== 'home') {
            return false;
        }
    }
    return true;
})());
T::check('7e the language route exists', in_array('lang', known_routes(), true));

$useLang('en');

// --- 8. Placeholder substitution is prefix-safe ---------------------------------
// `:page` is a prefix of `:pages`. Substituting the short name first consumes part of
// the long one and renders "1s" instead of the number — which is exactly what the search
// pager printed before this was fixed. t() substitutes longest-first.
T::eq('8.1 a placeholder that is a prefix of another still substitutes',
    'Page 1 of 7.', t('search.page_of', ['page' => 1, 'pages' => 7]));
T::eq('8.2 and the order the caller passes them makes no difference',
    'Page 1 of 7.', t('search.page_of', ['pages' => 7, 'page' => 1]));
// The strict form: every placeholder the catalogues use is substituted when supplied.
$unsub = [];
foreach (['en', 'ar'] as $code) {
    set_lang($code);
    foreach (translations($code) as $key => $text) {
        preg_match_all('/:([a-z_]+)/', $text, $m);
        if (!$m[1]) {
            continue;
        }
        $vars = [];
        foreach ($m[1] as $i => $nm) {
            $vars[$nm] = 'V' . $i;
        }
        $out = t($key, $vars);
        if (preg_match('/:[a-z_]+/', $out)) {
            $unsub[] = "$code:$key (placeholder left in place)";
            continue;
        }
        // Every supplied value must actually appear. Checking only for a leftover
        // ":name" is not enough: when one placeholder name is a prefix of another, the
        // short substitution consumes the long one and its value never appears at all,
        // leaving no ":name" behind to find.
        foreach ($vars as $nm => $val) {
            if (!str_contains($out, $val)) {
                $unsub[] = "$code:$key (:$nm was swallowed)";
            }
        }
    }
}
set_lang('en');
T::eq('8.3 every placeholder in every catalogue entry substitutes cleanly', [], $unsub);

T::summary('i18n');
exit(T::$fail === 0 ? 0 : 1);
