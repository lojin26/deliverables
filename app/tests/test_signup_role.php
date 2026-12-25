<?php
/**
 * Unified signup and permission safety (FR-35, FR-36, FR-23).
 *
 * The redesign replaced two signup forms — "I am a student" / "I am staff" — with ONE form
 * that never asks. That decision rests on three claims, and this suite is the executable
 * evidence for each of them:
 *
 *   1. The form cannot carry a role, and the server cannot read one. (groups 1, 2, 8)
 *   2. `Student` and `Staff` confer identical access, so dropping the question takes nothing
 *      away. (group 3)
 *   3. The elevated roles stay elevated: they are granted, never chosen. (groups 5, 6)
 *
 * Group 7 covers the two deployment modes, because "the account is Active immediately" is
 * true of the demonstration build only and must not quietly become true of a live one.
 *
 * Nothing here sends an email. Group 7 asserts that registration writes a HASH of a
 * verification token and hands the token back to its caller, which is as far as the model
 * under test goes; delivery is the controller's business and is deliberately not invoked.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
require_once dirname(__DIR__) . '/src/Csrf.php';

echo "== Unified signup & role safety ==\n";

$ROOTDIR = dirname(__DIR__);
$SRC     = $ROOTDIR . '/src';

/** Every .php file under src/, with src/lang/ removed — see group 3 for why. */
function srcfiles_for_scan(string $src): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->getExtension() !== 'php') {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($src) + 1);
        if (str_starts_with(str_replace('\\', '/', $rel), 'lang/')) {
            continue;
        }
        $files[$rel] = $f->getPathname();
    }
    ksort($files);
    return $files;
}

/**
 * A file's tokens with whitespace and COMMENTS removed.
 *
 * Dropping comments is the whole reason this uses the tokenizer rather than grep: every
 * claim below is about what the code DOES, and `src/Auth.php` discusses 'Student' at length
 * in prose. A text search cannot tell the two apart and would report the documentation as a
 * branch.
 */
function sig_tokens(string $path): array
{
    $out = [];
    $line = 1;
    foreach (token_get_all((string)file_get_contents($path)) as $t) {
        if (is_array($t)) {
            // Keep a running line number: PHP gives single-character tokens such as `?`
            // and `:` no position of their own. Numbering them 0 and then filtering a
            // token list by line range drops every one of them, which silently turns
            // "the token before this literal" into "the token two places before it" — and
            // a ternary's `? 'Security' : 'Student'` stops looking like an assignment.
            $line = $t[2] + substr_count($t[1], "\n");
            if (in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out[] = ['n' => token_name($t[0]), 's' => $t[1], 'l' => $t[2]];
        } else {
            $out[] = ['n' => 'OP', 's' => $t, 'l' => $line];
        }
    }
    return $out;
}

/**
 * The VALUE of a string-literal token: quotes removed and PHP's own escapes undone.
 *
 * The escapes matter. `admin_ctl.php` holds its SQL in a single-quoted string, so the guard
 * `AND Role <> 'Admin'` is written `AND Role <> \'Admin\'` in the source. A test that looks
 * for the unescaped form in the raw file finds nothing and reports a missing guard that is
 * in fact right there.
 */
function lit(array $tok): string
{
    $inner = substr($tok['s'], 1, -1);
    return $tok['s'][0] === '"' ? stripcslashes($inner) : str_replace(['\\\\', "\\'"], ['\\', "'"], $inner);
}

/**
 * Only the literal markup of a view: the text OUTSIDE every `<?php … ?>` block.
 *
 * Comments are the reason this exists. `src/views/register.php` opens with a docblock that
 * lists what the form deliberately does NOT have — "no role <select>, radio group, …" — so a
 * text search for `<select` over the raw file finds one and reports a role picker that is
 * not there. Reading the inline-HTML tokens asks the only question that matters: what is in
 * the page?
 */
function view_markup(string $path): string
{
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $t) {
        if (is_array($t) && $t[0] === T_INLINE_HTML) {
            $out .= $t[1];
        }
    }
    return $out;
}

/** Every request key a controller file reads, through post() or get(). */
function request_keys_read(string $path): array
{
    $toks = sig_tokens($path);
    $keys = [];
    foreach ($toks as $i => $tok) {
        if ($tok['n'] === 'T_STRING' && in_array(strtolower($tok['s']), ['post', 'get'], true)
            && ($toks[$i + 1]['s'] ?? '') === '('
            && ($toks[$i + 2]['n'] ?? '') === 'T_CONSTANT_ENCAPSED_STRING') {
            $keys[lit($toks[$i + 2])] = true;
        }
        if ($tok['n'] === 'T_VARIABLE' && in_array($tok['s'], ['$_POST', '$_GET', '$_REQUEST'], true)
            && ($toks[$i + 1]['s'] ?? '') === '['
            && ($toks[$i + 2]['n'] ?? '') === 'T_CONSTANT_ENCAPSED_STRING') {
            $keys[lit($toks[$i + 2])] = true;
        }
    }
    $keys = array_keys($keys);
    sort($keys);
    return $keys;
}

/** Controller function bodies, keyed by function name: name => ['file'=>…, 'body'=>…]. */
function controller_bodies(string $src): array
{
    $bodies = [];
    foreach (glob($src . '/controllers/*.php') ?: [] as $file) {
        $text = (string)file_get_contents($file);
        if (preg_match_all('/^function\s+([a-z_0-9]+)\s*\(/mi', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $i => $hit) {
                $start = $m[0][$i][1];
                $end   = $m[0][$i + 1][1] ?? strlen($text);
                $bodies[$hit[0]] = ['file' => basename($file), 'body' => substr($text, $start, $end - $start)];
            }
        }
    }
    return $bodies;
}

// ===========================================================================
// GROUP 1 — one form, and no role anywhere on it.
// ===========================================================================
$viewSrc = view_markup($SRC . '/views/register.php');

T::eq('1.1 the register markup contains no <select>', 0, preg_match_all('/<select\b/i', $viewSrc));
T::eq('1.2 the register markup contains no radio input', 0,
    preg_match_all('/type\s*=\s*["\']?radio/i', $viewSrc));
T::eq('1.3 the register markup has no input named role', 0,
    preg_match_all('/name\s*=\s*["\']?role["\'\s>]/i', $viewSrc));
T::eq('1.4 the register markup has no hidden input of its own', 0,
    preg_match_all('/type\s*=\s*["\']?hidden/i', $viewSrc));
T::eq('1.5 the register markup has exactly one type="email"', 1,
    preg_match_all('/type\s*=\s*"email"/i', $viewSrc));
T::eq('1.6 the register markup has exactly one element named email', 1,
    preg_match_all('/name\s*=\s*"email"/i', $viewSrc));
T::eq('1.7 the register markup has exactly three inputs (name, email, password)', 3,
    preg_match_all('/<input\b/i', $viewSrc));

// The rendered markup, which is what a browser actually receives. The source assertions
// above cannot see Csrf::field(), which injects the one hidden input the form does carry.
$_SESSION = ['lang' => 'en'];
lang_reset();
$renderRegister = static function (array $old = []) use ($SRC): string {
    ob_start();
    include $SRC . '/views/register.php';
    return (string)ob_get_clean();
};
$html = $renderRegister();

T::eq('1.8 the rendered form has exactly one email input', 1,
    preg_match_all('/<input[^>]*type="email"/i', $html));
T::eq('1.9 the rendered form has exactly one element named email', 1,
    preg_match_all('/name="email"/i', $html));
preg_match_all('/<input[^>]*type="hidden"[^>]*>/i', $html, $hidden);
$hiddenNames = [];
foreach ($hidden[0] as $tag) {
    if (preg_match('/name="([^"]+)"/', $tag, $m)) {
        $hiddenNames[] = $m[1];
    }
}
T::eq('1.10 the only hidden field in the rendered form is the CSRF token', ['_csrf'], $hiddenNames);
T::eq('1.11 the rendered form contains no <select>', 0, preg_match_all('/<select\b/i', $html));
T::eq('1.12 the rendered form contains no radio input', 0, preg_match_all('/type="radio"/i', $html));

// Error redisplay is the last place a role could have crept back in.
$htmlOld = $renderRegister(['full_name' => 'Rejected Person', 'email' => 'nope@gmail.com']);
T::check('1.13 error redisplay keeps the name and address the person typed',
    str_contains($htmlOld, 'value="Rejected Person"') && str_contains($htmlOld, 'value="nope@gmail.com"'));
T::eq('1.14 error redisplay still carries no role field', 0,
    preg_match_all('/name="role"/i', $htmlOld));

// The controller.
$ctlSrc = (string)file_get_contents($SRC . '/controllers/auth_ctl.php');
$authKeys = request_keys_read($SRC . '/controllers/auth_ctl.php');
T::eq('1.15 the auth controller reads exactly six request keys, none of them a role',
    ['back', 'email', 'full_name', 'password', 'set', 'token'], $authKeys);
$roleReads = array_values(array_filter($authKeys, static fn(string $k): bool
    => preg_match('/role|admin|privile|perm/i', $k) === 1));
T::eq('1.15b none of the keys it reads is role-shaped', [], $roleReads);

// What the controller actually hands to Auth::register(), read off the call site.
$callStart = strpos($ctlSrc, 'app()->auth->register(');
T::check('1.16 the registration call site was found in auth_ctl.php', $callStart !== false);
$callText = substr($ctlSrc, (int)$callStart, (int)strpos($ctlSrc, ';', (int)$callStart) - (int)$callStart);
preg_match_all("/post\('([a-z_]+)'\)/i", $callText, $pm);
T::eq('1.17 the call site passes exactly full_name, email and password',
    ['full_name', 'email', 'password'], $pm[1]);

// Reflection: a role cannot be passed even by a caller that wants to.
$rm = new ReflectionMethod(Auth::class, 'register');
T::eq('1.18 Auth::register() takes exactly three parameters', 3, $rm->getNumberOfParameters());
T::eq('1.19 all three of them are required', 3, $rm->getNumberOfRequiredParameters());
$paramNames = array_map(static fn(ReflectionParameter $p): string => $p->getName(), $rm->getParameters());
T::eq('1.20 the parameters are fullName, email, password — no role among them',
    ['fullName', 'email', 'password'], $paramNames);
$roleish = array_values(array_filter($paramNames,
    static fn(string $n): bool => str_contains(strtolower($n), 'role')));
T::eq('1.21 no parameter name mentions a role', [], $roleish);
T::check('1.22 register() is not variadic, so no extra argument can reach it',
    !$rm->isVariadic());

// The role the server supplies instead.
T::eq('1.23 PUBLIC_SIGNUP_ROLE is the least-privileged value, Student', 'Student',
    Auth::PUBLIC_SIGNUP_ROLE);
foreach (['sqlite' => '/sql/schema.sqlite.sql', 'mysql' => '/sql/schema.mysql.sql'] as $engine => $file) {
    $schema = (string)file_get_contents($ROOTDIR . $file);
    preg_match('/Role\s+(?:TEXT|ENUM\([^)]*\))[^,]*?DEFAULT\s+\'([A-Za-z]+)\'/i', $schema, $dm);
    T::eq("1.24-$engine the $engine schema defaults users.Role to the same value",
        Auth::PUBLIC_SIGNUP_ROLE, $dm[1] ?? '(not found)');
}

// No second "are you a student or staff?" step hiding behind another route.
$registerRoutes = array_values(array_filter(known_routes(),
    static fn(string $r): bool => str_starts_with($r, 'register')));
T::eq('1.25 there is exactly one registration route — no second step', ['register'], $registerRoutes);

// ===========================================================================
// GROUP 2 — a tampered role is ignored, against a real database.
// ===========================================================================
$db = fresh_db();
$auth = new Auth($db, new ActivityLog($db));

/**
 * Registration exactly as ctl_register() performs it: three values read out of $_POST
 * through the application's own post() accessor, and nothing else. Assertion 1.17 above
 * proves this is the controller's real call shape, so a role that this ignores is a role
 * the controller ignores.
 */
$registerAsController = static function (Auth $auth): array {
    return $auth->register((string)post('full_name'), (string)post('email'), (string)post('password'));
};

$tampered = ['Admin' => 'claims.admin', 'Security' => 'claims.security', 'Staff' => 'claims.staff'];
$n = 0;
foreach ($tampered as $claimed => $localPart) {
    $n++;
    $email = $localPart . '@meu.edu.jo';
    $_POST = [
        'full_name'    => "Tampered $claimed",
        'email'        => $email,
        'password'     => 'Passw0rd!',
        // Every shape a tampered submission could take, in one request.
        'role'         => $claimed,
        'Role'         => $claimed,
        'user_role'    => $claimed,
        'account_type' => $claimed,
        'is_admin'     => '1',
        'user'         => ['role' => $claimed, 'Role' => $claimed],
    ];
    $res = $registerAsController($auth);
    T::check("2.{$n}a a submission claiming $claimed is still accepted", (bool)$res['ok'],
        implode(' | ', $res['errors']));
    $row = pdo_row_on($db, 'SELECT * FROM users WHERE Email = :e', [':e' => $email]) ?? [];
    T::eq("2.{$n}b the $claimed submission created exactly one row", 1,
        (int)pdo_one_on($db, 'SELECT COUNT(*) FROM users WHERE Email = :e', [':e' => $email]));
    T::eq("2.{$n}c the stored role is the least-privileged default, not $claimed",
        Auth::PUBLIC_SIGNUP_ROLE, (string)($row['Role'] ?? ''));
    T::check("2.{$n}d the stored role is neither Admin nor Security",
        !in_array((string)($row['Role'] ?? ''), ['Admin', 'Security'], true),
        (string)($row['Role'] ?? '(no row)'));

    // The authorization predicates, driven with the account that was just created.
    // require_login()/require_security() cannot be called here — they reach for db(),
    // which lives in bootstrap.php and the harness deliberately does not load it — so the
    // test drives the predicates those functions decide on.
    $_SESSION['user'] = $row;
    T::check("2.{$n}e the new account fails is_admin()", !is_admin());
    T::check("2.{$n}f the new account fails is_security()", !is_security());
    T::check("2.{$n}g it also fails require_security()'s own membership test",
        !in_array($row['Role'] ?? '', ['Security', 'Admin'], true));
    unset($_SESSION['user']);
}
$_POST = [];

// An array-shaped role, which is how a mass-assignment probe usually arrives.
$_POST = ['full_name' => 'Array Role', 'email' => 'claims.array@meu.edu.jo',
          'password' => 'Passw0rd!', 'role' => ['Admin']];
T::check('2.4 an array-shaped role field is accepted and ignored',
    (bool)$registerAsController($auth)['ok']);
T::eq('2.5 the array-shaped submission is still the default role', Auth::PUBLIC_SIGNUP_ROLE,
    (string)pdo_one_on($db, 'SELECT Role FROM users WHERE Email = :e', [':e' => 'claims.array@meu.edu.jo']));
$_POST = [];

T::eq('2.6 no row in the whole database claims Admin or Security beyond the seeded ones', 3,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM users WHERE Role IN ('Admin','Security')"));
T::eq('2.7 the administrator count is unchanged by four registrations', 1,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM users WHERE Role = 'Admin'"));
T::eq('2.8 the officer count is unchanged by four registrations', 2,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM users WHERE Role = 'Security'"));
T::eq('2.9 every account created in this group holds the default role', 4,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM users WHERE Email LIKE :p AND Role = :r',
        [':p' => 'claims.%', ':r' => Auth::PUBLIC_SIGNUP_ROLE]));

// ===========================================================================
// GROUP 3 — Student and Staff are equivalent TODAY.
//
// This is the evidence for the role-mapping decision, so read a failure here carefully:
// it does not mean a test is out of date. It means some code now BRANCHES on 'Student' or
// 'Staff', which would make the two roles behave differently — and a signup form that never
// asks which one somebody is would then be assigning a consequence nobody chose and nobody
// verified. Either revert that branch, or the single form has to go back to asking.
//
// src/lang/ is excluded from the scan on purpose: those files map `role.Student` to the
// WORD "Student" for display. Assertion 3.6 checks that the exclusion hides nothing by
// confirming the lang files contain no code at all beyond that mapping.
// ===========================================================================
$roleValues = ['Student', 'Staff', 'Security', 'Admin'];
$decisionOps = ['==', '===', '!=', '!==', '<>', '=>'];

/** Occurrences of 'Student'/'Staff' that sit in a decision, with the reason each is one. */
$decisionHits = [];
$allHits = [];
foreach (srcfiles_for_scan($SRC) as $rel => $path) {
    $toks = sig_tokens($path);
    foreach ($toks as $i => $tok) {
        if ($tok['n'] !== 'T_CONSTANT_ENCAPSED_STRING') {
            continue;
        }
        $value = lit($tok);
        if ($value !== 'Student' && $value !== 'Staff') {
            continue;
        }
        $prev = $toks[$i - 1] ?? ['n' => 'OP', 's' => ''];
        $next = $toks[$i + 1] ?? ['n' => 'OP', 's' => ''];
        $why = null;
        if (in_array($prev['s'], $decisionOps, true)) {
            $why = "compared: {$prev['s']} '$value'";
        } elseif (in_array($next['s'], $decisionOps, true)) {
            $why = "compared: '$value' {$next['s']}";
        } else {
            // Inside an in_array(…) argument list? Walk back to this call's opening paren.
            $depth = 0;
            for ($j = $i - 1; $j >= 0; $j--) {
                $s = $toks[$j]['s'];
                if ($s === ')' || $s === ']') { $depth++; continue; }
                if ($s === '[') { if ($depth === 0) { break; } $depth--; continue; }
                if ($s === '(') {
                    if ($depth === 0) {
                        if (strtolower((string)($toks[$j - 1]['s'] ?? '')) === 'in_array') {
                            $why = "in_array() membership test";
                        }
                        break;
                    }
                    $depth--;
                }
            }
        }
        $allHits[] = "$rel '$value' after " . trim((string)$prev['s']);
        if ($why !== null) {
            $decisionHits[] = "$rel:{$tok['l']} $why";
        }
    }
}
T::eq('3.1 no code under src/ branches on the literal Student or Staff', [], $decisionHits);
T::eq('3.2 the only Student/Staff literals outside src/lang/ are two assignments', [
    "Auth.php 'Student' after =",                      // the PUBLIC_SIGNUP_ROLE constant
    "controllers/admin_ctl.php 'Student' after :",      // what revoking Security falls back to
], $allHits);
$staffLits = array_values(array_filter($allHits, static fn(string $h): bool => str_contains($h, "'Staff'")));
T::eq('3.3 the literal Staff appears nowhere in src/ outside the language files', [], $staffLits);

/**
 * Every role value ever named in the same expression as a `['Role']` lookup, across all of
 * src/. Literals that are not role values (icon names, translation keys) are filtered out
 * by intersecting with the schema's own enum, so the window can be generous without the
 * assertion becoming vague.
 */
$comparedRoles = [];
foreach (srcfiles_for_scan($SRC) as $rel => $path) {
    $toks = sig_tokens($path);
    $count = count($toks);
    for ($i = 0; $i < $count; $i++) {
        if ($toks[$i]['n'] !== 'T_CONSTANT_ENCAPSED_STRING' || lit($toks[$i]) !== 'Role') {
            continue;
        }
        for ($j = $i + 1; $j < $count; $j++) {
            if ($toks[$j]['n'] === 'OP' && ($toks[$j]['s'] === ';' || $toks[$j]['s'] === '{')) {
                break;
            }
            if ($toks[$j]['n'] === 'T_CONSTANT_ENCAPSED_STRING'
                && in_array(lit($toks[$j]), $roleValues, true)) {
                $comparedRoles[lit($toks[$j])] = true;
            }
        }
    }
}
$comparedRoles = array_keys($comparedRoles);
sort($comparedRoles);
T::eq('3.4 the only role values any Role check names are Admin and Security',
    ['Admin', 'Security'], $comparedRoles);

// helpers.php specifically — the file that owns every authorization decision.
$helperRoles = [];
$toks = sig_tokens($SRC . '/helpers.php');
$count = count($toks);
for ($i = 0; $i < $count; $i++) {
    if ($toks[$i]['n'] !== 'T_CONSTANT_ENCAPSED_STRING' || lit($toks[$i]) !== 'Role') {
        continue;
    }
    for ($j = $i + 1; $j < $count; $j++) {
        if ($toks[$j]['n'] === 'OP' && ($toks[$j]['s'] === ';' || $toks[$j]['s'] === '{')) {
            break;
        }
        if ($toks[$j]['n'] === 'T_CONSTANT_ENCAPSED_STRING' && lit($toks[$j]) !== '') {
            $helperRoles[lit($toks[$j])] = true;
        }
    }
}
$helperRoles = array_keys($helperRoles);
sort($helperRoles);
T::eq('3.5 helpers.php compares a role against Admin and Security and nothing else',
    ['Admin', 'Security'], $helperRoles);

$langToks = array_merge(sig_tokens($SRC . '/lang/en.php'), sig_tokens($SRC . '/lang/ar.php'));
$langBranch = [];
foreach ($langToks as $t) {
    if (in_array($t['n'], ['T_IF', 'T_ELSE', 'T_ELSEIF', 'T_SWITCH', 'T_MATCH', 'T_FUNCTION'], true)) {
        $langBranch[] = $t['n'] . ' at line ' . $t['l'];
    }
}
T::eq('3.6 the excluded language files hold data only — no branch, no function', [], $langBranch);

// And the behaviour itself: the two roles are indistinguishable to both predicates.
$isAdminByRole = [];
$isSecurityByRole = [];
foreach ($roleValues as $r) {
    $_SESSION['user'] = ['User_ID' => 999, 'Role' => $r];
    $isAdminByRole[$r] = is_admin();
    $isSecurityByRole[$r] = is_security();
}
unset($_SESSION['user']);
T::eq('3.7 is_admin() is true for Admin alone',
    ['Student' => false, 'Staff' => false, 'Security' => false, 'Admin' => true], $isAdminByRole);
T::eq('3.8 is_security() is true for Security and Admin alone',
    ['Student' => false, 'Staff' => false, 'Security' => true, 'Admin' => true], $isSecurityByRole);
T::check('3.9 both predicates answer identically for Student and Staff',
    $isAdminByRole['Student'] === $isAdminByRole['Staff']
    && $isSecurityByRole['Student'] === $isSecurityByRole['Staff'],
    'this equality is what lets one form serve both');

// ===========================================================================
// GROUP 4 — role_label(): what a role is CALLED, in both languages.
// ===========================================================================
set_lang('en');
T::eq('4.1 en: Student renders as the neutral member label', 'Member', role_label('Student'));
T::eq('4.2 en: Staff renders as the neutral member label', 'Member', role_label('Staff'));
T::eq('4.3 en: Admin keeps its own name', 'Administrator', role_label('Admin'));
T::eq('4.4 en: Security keeps its own name', 'Campus Security', role_label('Security'));
T::eq('4.5 en: null falls back to the member label', 'Member', role_label(null));
T::eq('4.6 en: Student and Staff are shown identically', role_label('Student'), role_label('Staff'));
T::check('4.7 en: the member label is not just the Student translation',
    role_label('Student') !== t('role.Student'),
    'Member=' . role_label('Student') . ' role.Student=' . t('role.Student'));

set_lang('ar');
T::eq('4.8 ar: Student renders as the neutral member label', 'عضو', role_label('Student'));
T::eq('4.9 ar: Staff renders as the neutral member label', 'عضو', role_label('Staff'));
T::eq('4.10 ar: Admin keeps its own name', 'مشرف', role_label('Admin'));
T::eq('4.11 ar: Security keeps its own name', 'أمن الحرم الجامعي', role_label('Security'));
T::eq('4.12 ar: null falls back to the member label', 'عضو', role_label(null));
T::eq('4.13 ar: Student and Staff are shown identically', role_label('Student'), role_label('Staff'));
T::check('4.14 ar: the member label is not just the Student translation',
    role_label('Student') !== t('role.Student'),
    'Member=' . role_label('Student') . ' role.Student=' . t('role.Student'));
T::check('4.15 an unknown role never leaks a raw database value',
    role_label('Wizard') === 'عضو', role_label('Wizard'));
set_lang('en');

// ===========================================================================
// GROUP 5 — the accounts that already existed are untouched.
// ===========================================================================
$db = fresh_db();
$auth = new Auth($db, new ActivityLog($db));

$seededRoles = [];
foreach (pdo_all_on($db, 'SELECT User_ID, Role FROM users ORDER BY User_ID') as $r) {
    $seededRoles[(int)$r['User_ID']] = (string)$r['Role'];
}
T::eq('5.1 every seeded account still holds exactly the role it was seeded with', [
    1 => 'Admin', 101 => 'Student', 102 => 'Student', 103 => 'Student', 104 => 'Staff',
    105 => 'Student', 106 => 'Student', 201 => 'Security', 202 => 'Security',
], $seededRoles);
T::eq('5.2 the administrator is still Admin', 'Admin',
    (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = 1'));
T::eq('5.3 officer Khaled Mansour is still Security', 'Security',
    (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = 201'));
T::eq('5.4 officer Rania Haddad is still Security', 'Security',
    (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = 202'));
T::eq('5.5 there is exactly one administrator and two officers', [1, 2],
    [(int)pdo_one_on($db, "SELECT COUNT(*) FROM users WHERE Role='Admin'"),
     (int)pdo_one_on($db, "SELECT COUNT(*) FROM users WHERE Role='Security'")]);

// A snapshot taken BEFORE a registration, compared with the same rows after it.
$before = pdo_all_on($db, 'SELECT User_ID, Full_Name, Email, Password_Hash, Role, Account_Status,
                                  Email_Verified_At FROM users ORDER BY User_ID');
$_POST = ['full_name' => 'Fresh Member', 'email' => 'fresh.member@meu.edu.jo', 'password' => 'Passw0rd!'];
T::check('5.6 a new registration succeeds against the seeded database',
    (bool)$registerAsController($auth)['ok']);
$_POST = [];
$after = pdo_all_on($db, 'SELECT User_ID, Full_Name, Email, Password_Hash, Role, Account_Status,
                                 Email_Verified_At FROM users WHERE User_ID <= 202 ORDER BY User_ID');
T::eq('5.7 registering did not disturb a single pre-existing row', $before, $after);
T::eq('5.8 the new account is the only row added', 1,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM users WHERE User_ID > 202'));

// Every seeded account can still log in. (The demo password is in sql/seed.sql.)
$seededLogins = [
    1 => ['admin@meu.edu.jo', 'Admin'],
    101 => ['lina.a@meu.edu.jo', 'Student'],
    102 => ['omar.b@meu.edu.jo', 'Student'],
    103 => ['sara.c@meu.edu.jo', 'Student'],
    104 => ['dalia.f@meu.edu.jo', 'Staff'],
    105 => ['noor.e@meu.edu.jo', 'Student'],
    106 => ['yousef.g@meu.edu.jo', 'Student'],
    201 => ['khaled.m@meu.edu.jo', 'Security'],
    202 => ['rania.h@meu.edu.jo', 'Security'],
];
$loginFailures = [];
$roleDrift = [];
foreach ($seededLogins as $uid => [$email, $role]) {
    $res = $auth->login($email, 'Passw0rd!');
    if (!$res['ok']) {
        $loginFailures[] = "$email: " . (string)$res['error'];
        continue;
    }
    if ((string)$res['user']['Role'] !== $role || (int)$res['user']['User_ID'] !== $uid) {
        $roleDrift[] = "$email: got {$res['user']['Role']}/#{$res['user']['User_ID']}, expected $role/#$uid";
    }
}
T::eq('5.9 all nine seeded accounts can still log in', [], $loginFailures);
T::eq('5.10 each of them logs in as the identity and role it was seeded with', [], $roleDrift);
T::check('5.11 a wrong password is still refused for the administrator',
    !$auth->login('admin@meu.edu.jo', 'Passw0rd')['ok']);

// ===========================================================================
// GROUP 6 — the restricted administrator path still exists, and is still restricted.
// ===========================================================================
$bodies = controller_bodies($SRC);
$unguarded = [];
foreach (routes() as $route => $fn) {
    if (!isset($bodies[$fn])) {
        $unguarded[] = "$route => $fn (controller not found)";
        continue;
    }
    $body = $bodies[$fn]['body'];
    $guarded = false;
    foreach (['require_login()', 'require_admin()', 'require_security()'] as $guard) {
        if (str_contains($body, $guard)) {
            $guarded = true;
        }
    }
    if (!$guarded) {
        $unguarded[] = $route;
    }
}
sort($unguarded);
T::eq('6.1 the only routes reachable without logging in are the six auth routes',
    ['home', 'lang', 'login', 'logout', 'register', 'verify-email'], $unguarded);

// Which code writes users.Role at all.
$roleWriters = [];
foreach (srcfiles_for_scan($SRC) as $rel => $path) {
    foreach (sig_tokens($path) as $tok) {
        if ($tok['n'] !== 'T_CONSTANT_ENCAPSED_STRING') {
            continue;
        }
        $sql = lit($tok);
        if (preg_match('/\b(INSERT\s+INTO\s+users\s*\(|UPDATE\s+users\s+SET[^\']*\bRole\b)/i', $sql)) {
            $roleWriters[] = $rel;
        }
    }
}
sort($roleWriters);
T::eq('6.2 exactly two statements in the whole application write users.Role', 2, count($roleWriters));
T::eq('6.2b they are registration and the administrator screen, and nothing else',
    ['Auth.php', 'controllers/admin_ctl.php'], $roleWriters);

$adminSrc = (string)file_get_contents($SRC . '/controllers/admin_ctl.php');
$adminUsers = $bodies['ctl_admin_users']['body'] ?? '';
$fnOffset = (int)strpos($adminSrc, 'function ctl_admin_users(');
$fnFirst = substr_count(substr($adminSrc, 0, $fnOffset), "\n") + 1;
$fnLast = $fnFirst + substr_count($adminUsers, "\n");
$fnToks = array_values(array_filter(sig_tokens($SRC . '/controllers/admin_ctl.php'),
    static fn(array $t): bool => $t['l'] >= $fnFirst && $t['l'] <= $fnLast));

T::check('6.3 ctl_admin_users() — the only role-writing controller — calls require_admin()',
    str_contains($adminUsers, 'require_admin()'));
T::check('6.4 it calls require_admin() before it reads any input',
    strpos($adminUsers, 'require_admin()') < strpos($adminUsers, 'post('),
    'guard at offset ' . var_export(strpos($adminUsers, 'require_admin()'), true));

// The SQL it runs, read as a value rather than as source text.
$roleSql = [];
foreach ($fnToks as $tok) {
    if ($tok['n'] === 'T_CONSTANT_ENCAPSED_STRING' && stripos(lit($tok), 'SET Role') !== false) {
        $roleSql[] = lit($tok);
    }
}
T::eq('6.5 the screen runs exactly one statement that writes a role', 1, count($roleSql));
T::check('6.5b and that statement refuses to touch an administrator row',
    str_contains((string)($roleSql[0] ?? ''), "AND Role <> 'Admin'"), (string)($roleSql[0] ?? ''));

preg_match_all("/in_array\(\\\$action,\s*\[([^\]]*)\]/", $adminUsers, $am);
$actions = [];
foreach ($am[1] as $list) {
    preg_match_all("/'([a-z_]+)'/", $list, $one);
    $actions = array_merge($actions, $one[1]);
}
sort($actions);
T::eq('6.6 the administrator screen accepts exactly four actions, none of them a promotion',
    ['activate', 'grant_security', 'revoke_security', 'suspend'], $actions);

// Which role values the screen can ASSIGN, and how it mentions Admin.
$assignedRoles = [];
$adminMentions = [];
foreach ($fnToks as $i => $tok) {
    if ($tok['n'] !== 'T_CONSTANT_ENCAPSED_STRING') {
        continue;
    }
    $value = lit($tok);
    $prev = (string)($fnToks[$i - 1]['s'] ?? '');
    if (in_array($value, $roleValues, true)) {
        if (in_array($prev, ['=', '?', ':'], true)) {
            $assignedRoles[$value] = true;
        }
        if ($value === 'Admin') {
            $adminMentions[] = $prev . " 'Admin'";
        }
    }
}
$assignedRoles = array_keys($assignedRoles);
sort($assignedRoles);
T::eq('6.7 the only roles that screen can assign are Security and Student',
    ['Security', 'Student'], $assignedRoles);
T::eq('6.7b every mention of Admin there is a comparison that EXCLUDES administrators',
    ["!== 'Admin'", "!== 'Admin'"], $adminMentions);
$authWrites = [];
foreach (sig_tokens($SRC . '/controllers/auth_ctl.php') as $tok) {
    if ($tok['n'] === 'T_CONSTANT_ENCAPSED_STRING'
        && preg_match('/UPDATE\s+users\s+SET.*\bRole\b|INSERT\s+INTO\s+users\s*\(/i', lit($tok))) {
        $authWrites[] = 'line ' . $tok['l'];
    }
}
T::eq('6.8 no publicly reachable controller writes users.Role', [], $authWrites);
T::check('6.9 public registration cannot produce an elevated role',
    !in_array(Auth::PUBLIC_SIGNUP_ROLE, ['Admin', 'Security'], true), Auth::PUBLIC_SIGNUP_ROLE);
$adminRoutes = array_values(array_filter(array_keys(routes()),
    static fn(string $r): bool => $r === 'admin' || str_starts_with($r, 'admin/')));
$adminUnguarded = array_values(array_filter($adminRoutes, static fn(string $r): bool
    => !str_contains((string)($bodies[routes()[$r]]['body'] ?? ''), 'require_admin()')));
T::eq('6.10 every admin route is behind require_admin()', [], $adminUnguarded);
T::eq('6.11 the administrator area has the seven routes it is expected to have', 7, count($adminRoutes));

// The guard EXECUTED against a real database rather than read.
//
// The statement is the one lifted out of admin_ctl.php above, not a copy typed in here. A
// test that runs its own copy of the SQL proves only that the test's SQL works: it would
// keep passing after somebody deleted the real guard, which is precisely the regression
// these three assertions exist to catch.
$grantSql = (string)($roleSql[0] ?? '');
$afterAdmin = $afterMember = $afterRevoke = '(statement not found)';
if ($grantSql !== '') {
    $stmt = $db->prepare($grantSql);
    $stmt->execute([':r' => 'Student', ':u' => 1]);
    $afterAdmin = (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = 1');
    $stmt->execute([':r' => 'Security', ':u' => 101]);
    $afterMember = (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = 101');
    $stmt->execute([':r' => 'Student', ':u' => 101]);
    $afterRevoke = (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = 101');
}
T::eq('6.12 the application\'s own grant statement cannot demote the administrator', 'Admin',
    $afterAdmin);
T::eq('6.13 the same statement does work on an ordinary member (so 6.12 is not vacuous)',
    'Security', $afterMember);
T::eq('6.14 and it revokes the officer role again', 'Student', $afterRevoke);

// ===========================================================================
// GROUP 7 — demo isolation and production verification.
// ===========================================================================
$verifyLog = $ROOTDIR . '/data/verification-links.log';
$logBefore = is_file($verifyLog) ? [filesize($verifyLog), filemtime($verifyLog)] : null;

// --- DEMO_MODE on (the harness sets it, and the demonstration build runs this way) ---
putenv('DEMO_MODE=1');
$db = fresh_db();
$auth = new Auth($db, new ActivityLog($db));
$_POST = ['full_name' => 'Demo Member', 'email' => 'demo.member@meu.edu.jo', 'password' => 'Passw0rd!'];
$demoRes = $registerAsController($auth);
$_POST = [];
T::check('7.1 with DEMO_MODE on a registration succeeds', (bool)$demoRes['ok'],
    implode(' | ', $demoRes['errors']));
$demoRow = pdo_row_on($db, 'SELECT * FROM users WHERE Email = :e', [':e' => 'demo.member@meu.edu.jo']);
T::eq('7.2 the account is Active immediately', 'Active', (string)$demoRow['Account_Status']);
T::check('7.3 its Email_Verified_At is stamped', ($demoRow['Email_Verified_At'] ?? null) !== null,
    var_export($demoRow['Email_Verified_At'] ?? null, true));
T::eq('7.4 the result does not ask for verification', false, $demoRes['needs_verification']);
T::eq('7.5 no token is handed back', null, $demoRes['verify_token']);
T::eq('7.6 no verification row is written at all', 0,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM email_verifications'));
T::check('7.7 the demo account can log in straight away',
    (bool)$auth->login('demo.member@meu.edu.jo', 'Passw0rd!')['ok']);

// --- DEMO_MODE off (a live deployment) ---
putenv('DEMO_MODE=0');
T::eq('7.8 DEMO_MODE=0 really reaches the configuration layer', false, cfg_bool('DEMO_MODE', true));
$_POST = ['full_name' => 'Live Member', 'email' => 'live.member@meu.edu.jo', 'password' => 'Passw0rd!'];
$liveRes = $registerAsController($auth);
$_POST = [];
T::check('7.9 with DEMO_MODE off a registration still succeeds', (bool)$liveRes['ok'],
    implode(' | ', $liveRes['errors']));
$liveRow = pdo_row_on($db, 'SELECT * FROM users WHERE Email = :e', [':e' => 'live.member@meu.edu.jo']);
T::eq('7.10 the account is Pending, not Active', 'Pending', (string)$liveRow['Account_Status']);
T::eq('7.11 its Email_Verified_At is empty', null, $liveRow['Email_Verified_At']);
T::eq('7.12 the role is still the least-privileged default', Auth::PUBLIC_SIGNUP_ROLE,
    (string)$liveRow['Role']);
T::eq('7.13 the result asks for verification', true, $liveRes['needs_verification']);
$liveToken = (string)$liveRes['verify_token'];
T::check('7.14 a token is handed back to the caller for delivery',
    strlen($liveToken) === 64 && ctype_xdigit($liveToken), 'len=' . strlen($liveToken));
$vrows = pdo_all_on($db, 'SELECT * FROM email_verifications WHERE User_ID = :u',
    [':u' => (int)$liveRow['User_ID']]);
T::eq('7.15 exactly one verification row is written', 1, count($vrows));
$storedHash = (string)$vrows[0]['Token_Hash'];
T::check('7.16 what is stored is 64 hex characters — a SHA-256 digest',
    strlen($storedHash) === 64 && ctype_xdigit($storedHash), $storedHash);
T::eq('7.17 the stored value is the hash of the token', hash('sha256', $liveToken), $storedHash);
T::check('7.18 the token itself is NOT what was stored', $storedHash !== $liveToken);
T::eq('7.19 the raw token appears nowhere in the verification table', 0,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM email_verifications WHERE Token_Hash = :t',
        [':t' => $liveToken]));
T::check('7.20 the row carries an expiry in the future',
    strtotime((string)$vrows[0]['Expires_At'] . ' UTC') > time(), (string)$vrows[0]['Expires_At']);
T::check('7.21 the row is not yet marked verified', ($vrows[0]['Verified_At'] ?? null) === null,
    var_export($vrows[0]['Verified_At'] ?? null, true));

$blocked = $auth->login('live.member@meu.edu.jo', 'Passw0rd!');
T::eq('7.22 the account cannot log in before it is verified', false, $blocked['ok']);
T::eq('7.23 the refusal says the address is unverified', t('msg.account_unverified'),
    (string)$blocked['error']);
T::check('7.24 a wrong token is refused', !$auth->verifyEmailToken(str_repeat('a', 64))['ok']);
T::check('7.25 the real token verifies the account', (bool)$auth->verifyEmailToken($liveToken)['ok']);
T::eq('7.26 the account is Active afterwards', 'Active',
    (string)pdo_one_on($db, 'SELECT Account_Status FROM users WHERE User_ID = :u',
        [':u' => (int)$liveRow['User_ID']]));
T::check('7.27 and it can now log in', (bool)$auth->login('live.member@meu.edu.jo', 'Passw0rd!')['ok']);
T::check('7.28 the token is one-time: a second use is refused',
    !$auth->verifyEmailToken($liveToken)['ok']);
T::eq('7.29 verifying did not change the role', Auth::PUBLIC_SIGNUP_ROLE,
    (string)pdo_one_on($db, 'SELECT Role FROM users WHERE User_ID = :u',
        [':u' => (int)$liveRow['User_ID']]));

// No email was sent, and none could have been: Auth sends nothing at all.
$mailCalls = [];
$deliveryCalls = [];
foreach (sig_tokens($SRC . '/Auth.php') as $tok) {
    if ($tok['n'] !== 'T_STRING') {
        continue;
    }
    if (in_array(strtolower($tok['s']), ['mail', 'mb_send_mail'], true)) {
        $mailCalls[] = $tok['s'] . ' at line ' . $tok['l'];
    }
    if ($tok['s'] === 'deliver_verification_link') {
        $deliveryCalls[] = 'line ' . $tok['l'];
    }
}
T::eq('7.30 Auth.php contains no call to mail() — registration never sends anything',
    [], $mailCalls);
T::eq('7.31 Auth.php never calls the delivery helper either — that is the controller\'s job',
    [], $deliveryCalls);
$logAfter = is_file($verifyLog) ? [filesize($verifyLog), filemtime($verifyLog)] : null;
T::eq('7.32 no verification link was written to the delivery log by this suite',
    $logBefore, $logAfter);
putenv('DEMO_MODE=1');
T::eq('7.33 DEMO_MODE is restored for the rest of the suite', true, cfg_bool('DEMO_MODE', false));

// ===========================================================================
// GROUP 8 — submission without JavaScript, through the real front controller.
//
// A child process boots src/bootstrap.php and calls ctl_register() for real, because the
// controller ends in redirect(), which exits: it cannot be called in-process without taking
// the suite with it. The child therefore proves what nothing else here can — that a plain
// form POST, carrying only the fields that are IN THE MARKUP, reaches the database through
// Csrf::check(), the controller and Auth::register() with no JavaScript anywhere.
// ===========================================================================
$tmp = sys_get_temp_dir() . '/clf_signup_role_test';
@mkdir($tmp . '/w', 0770, true);
$onMysql = test_engine() === 'mysql';
$dbFile = $tmp . '/nojs.sqlite';
if ($onMysql) {
    $childDsn  = (string)getenv('TEST_DB_DSN');
    $childUser = (string)getenv('TEST_DB_USER');
    $childPass = (string)getenv('TEST_DB_PASS');
    fresh_db();                                   // drops and rebuilds the scratch schema
} else {
    $childDsn = 'sqlite:' . $dbFile;
    $childUser = $childPass = '';
    foreach (['', '-wal', '-shm'] as $sfx) {
        @unlink($dbFile . $sfx);
    }
    $seed = Database::connect($childDsn);
    run_sql_file($seed, $ROOTDIR . '/sql/schema.sqlite.sql');
    run_sql_file($seed, $ROOTDIR . '/sql/seed.sql');
    $seed = null;
}

file_put_contents($tmp . '/w/register_post.php', <<<'WORKER'
<?php
/**
 * One plain form POST, through the application's own front-controller stack.
 *
 * argv: dsn user pass full_name email password with_csrf
 * Prints __RENDERED__ only if ctl_register() RETURNED — i.e. the submission was rejected
 * and the form was redisplayed. A success ends in redirect(), which exits.
 */
declare(strict_types=1);
[$self, $dsn, $user, $pass, $name, $email, $password, $withCsrf] = $argv;
putenv('DB_DSN=' . $dsn);
putenv('DB_USER=' . $user);
putenv('DB_PASS=' . $pass);
putenv('MEU_EMAIL_DOMAINS=meu.edu.jo');
putenv('DEMO_MODE=1');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$root = getenv('CLF_APP_ROOT');
require $root . '/src/bootstrap.php';
require $root . '/src/controllers/auth_ctl.php';
$_SESSION = ['lang' => 'en'];
lang_reset();
$token = Csrf::token();
// EXACTLY the fields the markup contains: three named inputs and the hidden CSRF field.
$_POST = ['full_name' => $name, 'email' => $email, 'password' => $password];
if ($withCsrf === '1') {
    $_POST['_csrf'] = $token;
}
ctl_register();
echo "\n__RENDERED__\n";
WORKER);

$runChild = static function (string $name, string $email, string $pw, string $csrf)
        use ($tmp, $childDsn, $childUser, $childPass, $ROOTDIR): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/w/register_post.php')
         . ' ' . escapeshellarg($childDsn) . ' ' . escapeshellarg($childUser)
         . ' ' . escapeshellarg($childPass) . ' ' . escapeshellarg($name)
         . ' ' . escapeshellarg($email) . ' ' . escapeshellarg($pw) . ' ' . escapeshellarg($csrf);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
        ['CLF_APP_ROOT' => $ROOTDIR, 'PATH' => (string)getenv('PATH')]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    foreach ($pipes as $fh) {
        if (is_resource($fh)) { fclose($fh); }
    }
    $code = proc_close($proc);
    return ['out' => (string)$out, 'err' => (string)$err, 'code' => $code];
};

$check = Database::connect($childDsn, $childUser, $childPass);

// --- a valid plain POST ---
$r = $runChild('No Script Member', 'noscript@meu.edu.jo', 'Passw0rd!', '1');
$row = $check->prepare('SELECT * FROM users WHERE Email = :e');
$row->execute([':e' => 'noscript@meu.edu.jo']);
$created = $row->fetch() ?: null;
T::check('8.1 a plain form POST with no JavaScript creates the account (engine: ' . test_engine() . ')',
    $created !== null, 'out=' . trim($r['out']) . ' err=' . trim($r['err']));
T::eq('8.2 it gets the ordinary least-privileged role', Auth::PUBLIC_SIGNUP_ROLE,
    (string)($created['Role'] ?? ''));
T::eq('8.3 it is Active in the demonstration build', 'Active',
    (string)($created['Account_Status'] ?? ''));
T::check('8.4 the controller redirected instead of redisplaying the form',
    !str_contains($r['out'], '__RENDERED__'), trim($r['out']));
T::check('8.5 the request produced no PHP warning, notice or fatal error',
    !preg_match('/\b(Warning|Fatal error|Parse error|Deprecated|Uncaught)\b/', $r['out'] . $r['err']),
    trim($r['err']));

// --- the same path, with an address outside the university ---
$r2 = $runChild('Outsider', 'outsider@gmail.com', 'Passw0rd!', '1');
$cnt = $check->prepare('SELECT COUNT(*) FROM users WHERE Email = :e');
$cnt->execute([':e' => 'outsider@gmail.com']);
T::eq('8.6 a non-university address is refused by the server, not the browser', 0, (int)$cnt->fetchColumn());
T::check('8.7 the form is redisplayed rather than silently discarded',
    str_contains($r2['out'], '__RENDERED__'));
T::check('8.8 the redisplayed page carries the one rejection message',
    str_contains($r2['out'], t('val.email_meu')), 'looking for: ' . t('val.email_meu'));
T::check('8.9 the redisplayed form still has no role field',
    !preg_match('/name="role"/i', $r2['out']));

// --- the same path with the hidden CSRF field stripped out ---
$r3 = $runChild('No Token', 'notoken@meu.edu.jo', 'Passw0rd!', '0');
$cnt->execute([':e' => 'notoken@meu.edu.jo']);
T::eq('8.10 a POST without the form\'s CSRF field creates nothing', 0, (int)$cnt->fetchColumn());
T::check('8.11 it is refused with the CSRF message', str_contains($r3['out'], t('csrf.invalid')),
    trim($r3['out']));
$check = null;

// --- the markup the no-JavaScript submission depends on ---
set_lang('en');
$html = $renderRegister();
T::check('8.12 the form carries novalidate, so the server does the validating',
    (bool)preg_match('/<form[^>]*\bnovalidate\b/i', $html));
T::check('8.13 the form is a POST to the register route',
    (bool)preg_match('/<form[^>]*method="post"[^>]*>/i', $html));
preg_match('/<input[^>]*name="email"[^>]*>/i', $html, $em);
$emailTag = preg_replace('/\s+/', ' ', $em[0] ?? '');
// The same tag with the long decorative attributes dropped, for readable failure output.
// Only the DETAIL is shortened; every assertion below still reads the whole tag.
$emailDetail = (string)preg_replace('/\s(?:data-[a-z-]+|placeholder|value)="[^"]*"/', '', $emailTag);
T::check('8.14 the email input was found in the rendered markup', $emailTag !== '');
T::check('8.15 the email input has type="email"', str_contains($emailTag, 'type="email"'), $emailDetail);
T::check('8.16 the email input has name="email"', str_contains($emailTag, 'name="email"'), $emailDetail);
T::check('8.17 the email input has autocomplete="email"',
    str_contains($emailTag, 'autocomplete="email"'), $emailDetail);
T::check('8.18 the email input has dir="ltr" so the address reads correctly in Arabic',
    str_contains($emailTag, 'dir="ltr"'), $emailDetail);
T::check('8.19 the email input is required', (bool)preg_match('/\brequired\b/', $emailTag), $emailDetail);
preg_match('/aria-describedby="([^"]+)"/', $emailTag, $dm);
$describedBy = $dm[1] ?? '';
T::check('8.20 the email input names a description through aria-describedby',
    $describedBy !== '', $emailDetail);
T::check('8.21 the element it names actually exists in the markup',
    str_contains($html, 'id="' . $describedBy . '"'), 'aria-describedby=' . $describedBy);
T::check('8.22 that element carries the university-address hint',
    (bool)preg_match('/id="' . preg_quote($describedBy, '/') . '"[^>]*>([^<]+)</', $html, $hm)
    && trim($hm[1]) === t('auth.meu_hint'), $hm[1] ?? '(empty)');
T::check('8.23 the submit control is a real button in the markup, not added by a script',
    (bool)preg_match('/<button[^>]*type="submit"/i', $html));
T::check('8.24 the password reveal is a real button too, so it degrades to a password field',
    (bool)preg_match('/<button[^>]*type="button"[^>]*data-reveal="password"/is', $html));
$scripts = preg_match_all('/<script\b/i', $html);
T::eq('8.25 the form itself contains no inline script at all', 0, $scripts);

// clean up the scratch files
array_map('unlink', glob($tmp . '/w/*.php') ?: []);
@rmdir($tmp . '/w');
foreach (['', '-wal', '-shm'] as $sfx) {
    @unlink($dbFile . $sfx);
}
@rmdir($tmp);

T::summary('signup-role');
exit(T::$fail === 0 ? 0 : 1);
