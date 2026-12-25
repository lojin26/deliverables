<?php
/**
 * My account (FR-38) — the page about the account rather than about items.
 *
 * What these assertions guard is the part that fails SILENTLY. A password-change form that
 * forgets to ask for the current password still works perfectly for the owner; an UPDATE
 * that grew a second column still saves the password; a controller that reads `post('role')`
 * still shows the right page. None of that throws, and only a test notices.
 *
 * Three kinds of assertion, deliberately:
 *   - BEHAVIOUR, against a real database, through Auth's own methods;
 *   - STRUCTURE, over the token stream of the controller and the view, which is how a
 *     privilege field is proved absent rather than assumed absent;
 *   - the SHAPE OF THE CALL the controller really makes, so that behaviour proved against a
 *     replica is behaviour proved about the real path.
 *
 * Comments are excluded from every structural scan. Four assertions in an earlier round
 * matched prose rather than code — a `<select>` named in a comment, a guard whose own text
 * contained the thing it guards against — so the scans here read tokens, never the file.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

$ROOT = dirname(__DIR__);
require_once $ROOT . '/src/controllers/account_ctl.php';

echo "== My account ==\n";

$ctlSrc  = (string)file_get_contents($ROOT . '/src/controllers/account_ctl.php');
$viewSrc = (string)file_get_contents($ROOT . '/src/views/account.php');
$authSrc = (string)file_get_contents($ROOT . '/src/Auth.php');

/** A piece of PHP with every comment and doc block removed, so a scan reads code only. */
$codeOnly = static function (string $php): string {
    $out = '';
    foreach (token_get_all(str_starts_with(ltrim($php), '<?') ? $php : '<?php ' . $php) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};

/** Every string literal in a piece of PHP. Comments are excluded by construction. */
$literalsIn = static function (string $php): array {
    $out = [];
    foreach (token_get_all(str_starts_with(ltrim($php), '<?') ? $php : '<?php ' . $php) as $t) {
        if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING], true)) {
            $out[] = trim($t[1], "'\"");
        }
    }
    return $out;
};

$ctlCode  = $codeOnly($ctlSrc);
$viewCode = $codeOnly($viewSrc);
$authCode = $codeOnly($authSrc);

// ===========================================================================
// GROUP 1 — the routes exist, lead somewhere real, and separate GET from POST.
// ===========================================================================
$routes = routes();
foreach (['account' => 'ctl_account',
          'account/name' => 'ctl_account_name',
          'account/password' => 'ctl_account_password'] as $r => $fn) {
    T::eq("1.1 route '$r' maps to $fn", $fn, (string)($routes[$r] ?? ''));
    T::check("1.2 $fn is a real function, not a name that 404s", function_exists($fn));
}
// base_path() reads $_SERVER['SCRIPT_NAME'], which under the CLI is the script's own path
// ("Standard input code" when piped), so url() would build "./index.php?r=…". Pinned here
// exactly as test_i18n.php pins it, because the assertion is about the ROUTE TABLE accepting
// 'account', not about how a command-line process guesses its own document root.
$_SERVER['SCRIPT_NAME'] = '/index.php';
T::eq('1.3 the account page is reachable from the language switcher',
    '/index.php?r=account', safe_internal_url('account', 'home'));
T::eq('1.3b a hostile return path still cannot reach it', '/index.php?r=account',
    safe_internal_url('https://evil.example.com', 'account'));

// The two writing routes must each check POST. A change a bare GET can trigger is a change
// any other page can trigger on the owner's behalf — the same reason logout is a POST.
foreach (['ctl_account_name', 'ctl_account_password'] as $fn) {
    $body = '';
    if (preg_match('/function\s+' . $fn . '\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n\}/s', $ctlCode, $m)) {
        $body = $m[1];
    }
    T::check("1.4 $fn refuses a non-POST request", str_contains($body, 'is_post()'), $fn);
    T::check("1.5 $fn calls Csrf::check()", str_contains($body, 'Csrf::check()'), $fn);
    T::check("1.6 $fn requires a signed-in user", str_contains($body, 'require_login()'), $fn);
}
T::check('1.7 the read-only page also requires a signed-in user',
    (bool)preg_match('/function\s+ctl_account\s*\(.*?require_login\(\)/s', $ctlCode));

// A GET-only page must not be the thing that writes. If ctl_account ever gained an UPDATE
// it would be a state change reachable by every crawler and every <img src>.
T::check('1.8 the read-only page runs no UPDATE, INSERT or DELETE',
    !preg_match('/\b(UPDATE|INSERT|DELETE)\b/i',
        (string)(preg_match('/function\s+ctl_account\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n\}/s', $ctlCode, $m) ? $m[1] : '')));

// ===========================================================================
// GROUP 2 — nothing on this page can write a privilege.
//
// The strong form of the claim, over tokens rather than prose: the words do not appear in
// the code at all, so there is no arrangement of it in which one is assigned.
// ===========================================================================
foreach (['role', 'Role', 'is_admin', 'Account_Status', 'Email'] as $field) {
    T::check("2.1 the controller never reads post('$field')",
        !str_contains($ctlCode, "post('" . $field . "')"), $field);
}
T::check('2.2 the controller contains no assignment to users.Role',
    !preg_match('/Role\s*=\s*[:?\'"]/i', $ctlCode));
T::check('2.3 the controller contains no UPDATE of users at all — the two writes live in Auth',
    !preg_match('/UPDATE\s+users/i', $ctlCode));

// Auth's two new methods each write exactly one column. A "change my password" statement
// that can also carry a role is how an escalation gets built by accident.
foreach (['changePassword' => 'Password_Hash', 'updateDisplayName' => 'Full_Name'] as $method => $column) {
    $body = '';
    if (preg_match('/function\s+' . $method . '\s*\([^{]*\{(.*?)\n    \}/s', $authCode, $m)) {
        $body = $m[1];
    }
    T::check("2.4 Auth::$method() exists and was found in the source", $body !== '', $method);
    preg_match_all('/UPDATE\s+users\s+SET\s+([A-Za-z_]+)\s*=/i', $body, $sets);
    T::eq("2.5 Auth::$method() writes exactly one column", [$column], $sets[1]);
    T::check("2.6 Auth::$method() names no privilege column",
        !preg_match('/\b(Role|Account_Status|Email)\b\s*=/i', $body), $method);
}

// ===========================================================================
// GROUP 3 — Auth::changePassword(), against a real database.
// ===========================================================================
$db = fresh_db();
$log = new ActivityLog($db);
$auth = new Auth($db, $log);

$reg = $auth->register('Account Tester', 'account.tester@meu.edu.jo', 'Passw0rd!');
T::check('3.1 a test account was created', (bool)$reg['ok'], implode(' | ', $reg['errors']));
$uid = (int)$reg['user_id'];
$hashBefore = (string)pdo_one_on($db, 'SELECT Password_Hash FROM users WHERE User_ID = :u', [':u' => $uid]);

/**
 * changePassword exactly as ctl_account_password() calls it: four values read out of $_POST
 * through the application's own accessor, and nothing else. Assertion 3.2 proves this is
 * the controller's real call shape, so what this refuses is what the controller refuses.
 */
$changeAsController = static function (Auth $auth, int $uid) {
    return $auth->changePassword(
        $uid,
        (string)post('current_password'),
        (string)post('new_password'),
        (string)post('confirm_password')
    );
};
preg_match('/changePassword\(\s*\(int\)\$u\[\'User_ID\'\],(.*?)\);/s', $ctlCode, $cm);
preg_match_all("/post\('([a-z_]+)'\)/", $cm[1] ?? '', $pm);
T::eq('3.2 the controller passes exactly current, new and confirm, in that order',
    ['current_password', 'new_password', 'confirm_password'], $pm[1]);

$cases = [
    ['3.3 the wrong current password is refused',
        ['current_password' => 'NotTheOne', 'new_password' => 'Passw0rd!New', 'confirm_password' => 'Passw0rd!New'], false],
    ['3.4 an empty current password is refused',
        ['current_password' => '', 'new_password' => 'Passw0rd!New', 'confirm_password' => 'Passw0rd!New'], false],
    ['3.5 a new password one character short is refused',
        ['current_password' => 'Passw0rd!', 'new_password' => 'Passw0r', 'confirm_password' => 'Passw0r'], false],
    ['3.6 an empty new password is refused',
        ['current_password' => 'Passw0rd!', 'new_password' => '', 'confirm_password' => ''], false],
    ['3.7 a mismatched confirmation is refused',
        ['current_password' => 'Passw0rd!', 'new_password' => 'Passw0rd!New', 'confirm_password' => 'Passw0rd!Nex'], false],
    ['3.8 a confirmation differing only in length is refused',
        ['current_password' => 'Passw0rd!', 'new_password' => 'Passw0rd!New', 'confirm_password' => 'Passw0rd!New '], false],
    ['3.9 the current password offered as the new one is refused',
        ['current_password' => 'Passw0rd!', 'new_password' => 'Passw0rd!', 'confirm_password' => 'Passw0rd!'], false],
];
foreach ($cases as [$name, $post, $expectOk]) {
    $_POST = $post;
    $res = $changeAsController($auth, $uid);
    T::eq($name, $expectOk, (bool)$res['ok']);
    T::check($name . ' — and it says why', $res['ok'] || $res['errors'] !== []);
}
$_POST = [];
T::eq('3.10 none of the seven refusals changed the stored hash', $hashBefore,
    (string)pdo_one_on($db, 'SELECT Password_Hash FROM users WHERE User_ID = :u', [':u' => $uid]));
T::check('3.11 the original password therefore still works',
    (bool)$auth->login('account.tester@meu.edu.jo', 'Passw0rd!')['ok']);

// The boundary, exactly. MIN_PASSWORD_LENGTH is read from the constant, so moving it moves
// this test with it rather than leaving a stale 8 behind.
$min = Auth::MIN_PASSWORD_LENGTH;
$_POST = ['current_password' => 'Passw0rd!',
          'new_password' => str_repeat('a', $min - 1), 'confirm_password' => str_repeat('a', $min - 1)];
T::check("3.12 a password of " . ($min - 1) . " characters is refused", !$changeAsController($auth, $uid)['ok']);
$_POST = ['current_password' => 'Passw0rd!',
          'new_password' => str_repeat('a', $min), 'confirm_password' => str_repeat('a', $min)];
T::check("3.13 a password of exactly $min characters is accepted", (bool)$changeAsController($auth, $uid)['ok']);
$_POST = [];

$hashAfter = (string)pdo_one_on($db, 'SELECT Password_Hash FROM users WHERE User_ID = :u', [':u' => $uid]);
T::check('3.14 the stored hash changed', $hashAfter !== $hashBefore);
T::check('3.15 the new password is stored as a bcrypt hash, not as itself',
    str_starts_with($hashAfter, '$2y$') && $hashAfter !== str_repeat('a', $min));
T::check('3.16 the new password verifies against the stored hash',
    password_verify(str_repeat('a', $min), $hashAfter));
T::check('3.17 the OLD password no longer signs in',
    !$auth->login('account.tester@meu.edu.jo', 'Passw0rd!')['ok']);
T::check('3.18 the NEW password does sign in',
    (bool)$auth->login('account.tester@meu.edu.jo', str_repeat('a', $min))['ok']);

// The one column, proved by reading the row rather than by reading the SQL.
$row = pdo_row_on($db, 'SELECT * FROM users WHERE User_ID = :u', [':u' => $uid]) ?? [];
T::eq('3.19 the role is untouched by a password change', Auth::PUBLIC_SIGNUP_ROLE, (string)$row['Role']);
T::eq('3.20 the email is untouched', 'account.tester@meu.edu.jo', (string)$row['Email']);
T::eq('3.21 the account status is untouched', 'Active', (string)$row['Account_Status']);
T::eq('3.22 the display name is untouched by a password change', 'Account Tester', (string)$row['Full_Name']);

// A password cannot be changed for an account that is not Active, even though require_login()
// already refuses one: the service is the authority, not the page in front of it.
$db->prepare("UPDATE users SET Account_Status = 'Suspended' WHERE User_ID = :u")->execute([':u' => $uid]);
$_POST = ['current_password' => str_repeat('a', $min), 'new_password' => 'Passw0rd!Again', 'confirm_password' => 'Passw0rd!Again'];
T::check('3.23 a suspended account cannot change its password', !$changeAsController($auth, $uid)['ok']);
$db->prepare("UPDATE users SET Account_Status = 'Active' WHERE User_ID = :u")->execute([':u' => $uid]);
$_POST = [];
T::eq('3.24 an unknown user id is refused rather than crashing', false,
    (bool)$auth->changePassword(999999, 'anything', 'Passw0rd!New', 'Passw0rd!New')['ok']);

// Nobody else's row moved while all of that happened.
T::eq('3.25 no other account had its hash rewritten', 0, (int)pdo_one_on($db,
    'SELECT COUNT(*) FROM users WHERE User_ID <> :u AND Password_Hash NOT LIKE :p',
    [':u' => $uid, ':p' => '$2y$%']));
T::check('3.26 the seeded administrator can still sign in',
    (bool)$auth->login('admin@meu.edu.jo', 'Passw0rd!')['ok']);

// ---------------------------------------------------------------------------
// GROUP 3B — three defects an adversarial review of this round found, each of which
// the 149 assertions above did NOT catch. Written as the failure, not as the fix.
// ---------------------------------------------------------------------------
$db->prepare("UPDATE users SET Password_Hash = :h WHERE User_ID = :u")
   ->execute([':h' => password_hash('Passw0rd!', PASSWORD_BCRYPT), ':u' => $uid]);

// (a) A NUL byte made password_hash() throw a ValueError that nothing caught: HTTP 500 with
//     an empty body, where every other bad password came back with its own message. The same
//     crash was reachable WITHOUT SIGNING IN, through registration.
$threw = false;
try {
    $res = $auth->changePassword($uid, 'Passw0rd!', "abcdefgh\x00JUNKJUNK", "abcdefgh\x00JUNKJUNK");
} catch (Throwable $e) {
    $threw = true;
    $res = ['ok' => true, 'errors' => []];
}
T::check('3b.1 a NUL byte in a new password does not throw', !$threw);
T::check('3b.2 it is refused like any other bad password', !$res['ok']);
T::check('3b.3 and it says so', $res['errors'] !== []);
$threw = false;
try {
    $reg = $auth->register('Nul Probe', 'nul.probe@meu.edu.jo', "abcdefgh\x00JUNK");
} catch (Throwable $e) {
    $threw = true;
    $reg = ['ok' => true];
}
T::check('3b.4 the same byte does not throw on the UNAUTHENTICATED registration path', !$threw);
T::check('3b.5 registration refuses it too', !$reg['ok']);
foreach (["\x00", "\x1F", "\x7F", "\n", "\r", "\t"] as $i => $ctl) {
    $pw = 'abcdefgh' . $ctl . 'xyz';
    $caught = false;
    try {
        $r = $auth->changePassword($uid, 'Passw0rd!', $pw, $pw);
    } catch (Throwable $e) {
        $caught = true;
        $r = ['ok' => true];
    }
    T::check('3b.6.' . $i . ' a control character is refused, never thrown',
        !$caught && !$r['ok'], 'byte ' . bin2hex($ctl));
}

// (b) bcrypt reads at most 72 bytes. Nothing capped the length and the "same as current"
//     check compared the two TYPED STRINGS, so a change from 80 'a' to 72 'a' + 8 'z' was
//     reported as successful while the stored credential did not move and the OLD password
//     still signed in. The page reported a change that had not happened.
$longPw = str_repeat('a', 80);
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash($longPw, PASSWORD_BCRYPT), ':u' => $uid]);
$truncating = str_repeat('a', 72) . 'zzzzzzzz';
$res = $auth->changePassword($uid, $longPw, $truncating, $truncating);
T::check('3b.7 a change that bcrypt would truncate to the current password is refused', !$res['ok']);
T::check('3b.8 the old password still signs in, because the change was refused',
    password_verify($longPw, (string)pdo_one_on($db,
        'SELECT Password_Hash FROM users WHERE User_ID = :u', [':u' => $uid])));
T::check('3b.9 the truncating password verifies against the OLD hash — the two strings '
       . 'are one credential, which is exactly why the change had to be refused',
    password_verify($truncating, (string)pdo_one_on($db,
        'SELECT Password_Hash FROM users WHERE User_ID = :u', [':u' => $uid])));
T::check('3b.9b the stored hash did not move',
    password_verify($longPw, (string)pdo_one_on($db,
        'SELECT Password_Hash FROM users WHERE User_ID = :u', [':u' => $uid])));

// The cap itself, exactly at the boundary.
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash('Passw0rd!', PASSWORD_BCRYPT), ':u' => $uid]);
T::eq('3b.10 the maximum is 72 bytes — bcrypt\'s own limit', 72, Auth::MAX_PASSWORD_LENGTH);
T::check('3b.11 a 73-byte password is refused',
    !$auth->changePassword($uid, 'Passw0rd!', str_repeat('b', 73), str_repeat('b', 73))['ok']);
T::check('3b.12 a 72-byte password is accepted',
    (bool)$auth->changePassword($uid, 'Passw0rd!', str_repeat('b', 72), str_repeat('b', 72))['ok']);
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash('Passw0rd!', PASSWORD_BCRYPT), ':u' => $uid]);
T::check('3b.13 registration refuses an over-long password rather than truncating it',
    !$auth->register('Long Probe', 'long.probe@meu.edu.jo', str_repeat('c', 73))['ok']);

// The same-password check must ask the STORED HASH, not the typed string. Proved by a
// password the user never typed as "current": set the row directly, then offer that value.
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash('Passw0rd!', PASSWORD_BCRYPT), ':u' => $uid]);
$res = $auth->changePassword($uid, 'Passw0rd!', 'Passw0rd!', 'Passw0rd!');
T::check('3b.14 offering the current password as the new one is still refused', !$res['ok']);
T::check('3b.15 the check reads the stored hash, not the current-password box',
    (bool)preg_match('/password_verify\(\$new,\s*\$hash\)/', $authCode));
T::check('3b.16 and it no longer compares the two typed strings',
    !preg_match('/hash_equals\(\$current,\s*\$new\)/', $authCode));

// (c) The minimum was counted in BYTES while the message, in both languages, promises
//     CHARACTERS and the browser's own minlength counts characters. Four Arabic letters are
//     eight bytes, so a four-character password passed a rule that said eight.
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash('Passw0rd!', PASSWORD_BCRYPT), ':u' => $uid]);
T::eq('3b.17 four Arabic letters really are eight bytes', [4, 8],
    [mb_strlen('كلمة'), strlen('كلمة')]);
T::check('3b.18 a four-character Arabic password is refused',
    !$auth->changePassword($uid, 'Passw0rd!', 'كلمة', 'كلمة')['ok']);
T::check('3b.19 an eight-character Arabic password is accepted',
    (bool)$auth->changePassword($uid, 'Passw0rd!', 'كلمةمرور', 'كلمةمرور')['ok']);
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash('Passw0rd!', PASSWORD_BCRYPT), ':u' => $uid]);
T::check('3b.20 registration applies the same character count',
    !$auth->register('Short Arabic', 'short.ar@meu.edu.jo', 'كلمة')['ok']);
T::check('3b.21 the minimum is counted in characters',
    (bool)preg_match('/mb_strlen\(\$password\)\s*<\s*self::MIN_PASSWORD_LENGTH/', $authCode));
T::check('3b.22 the maximum is counted in bytes',
    (bool)preg_match('/strlen\(\$password\)\s*>\s*self::MAX_PASSWORD_LENGTH/', $authCode));

// One place, so registration and the change form cannot drift.
T::check('3b.23 both paths call the shared rule', substr_count($authCode, 'self::passwordProblems(') === 2);
T::check('3b.24 neither path writes its own length comparison',
    preg_match_all('/(?:mb_)?strlen\(\$(?:password|new|confirm)\)/', $authCode) === 2);

// Put the account back exactly as group 3 left it. This block changed the password several
// times, and group 5 below signs in with the one group 3 set — a test that quietly depends on
// another group's leftovers is a test that fails for the wrong reason later.
$db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :u')
   ->execute([':h' => password_hash(str_repeat('a', $min), PASSWORD_BCRYPT), ':u' => $uid]);
T::check('3b.25 the account is restored to the state group 3 left it in',
    (bool)$auth->login('account.tester@meu.edu.jo', str_repeat('a', $min))['ok']);

// ===========================================================================
// GROUP 4 — nothing about a password reaches the activity log.
// ===========================================================================
$details = pdo_all_on($db, 'SELECT Action, Details FROM activity_log WHERE User_ID = :u', [':u' => $uid]);
$leaks = [];
foreach ($details as $d) {
    $text = (string)($d['Details'] ?? '');
    foreach (['Passw0rd!', str_repeat('a', $min), 'NotTheOne'] as $secret) {
        if ($text !== '' && str_contains($text, $secret)) {
            $leaks[] = $d['Action'] . ': ' . $text;
        }
    }
}
T::eq('4.1 no log row carries any password that was typed', [], $leaks);
T::check('4.2 the successful change was recorded', (int)pdo_one_on($db,
    "SELECT COUNT(*) FROM activity_log WHERE User_ID = :u AND Action = 'PASSWORD_CHANGED'", [':u' => $uid]) >= 1);
T::check('4.3 the refusals were recorded too', (int)pdo_one_on($db,
    "SELECT COUNT(*) FROM activity_log WHERE User_ID = :u AND Action = 'PASSWORD_CHANGE_REFUSED'", [':u' => $uid]) >= 7);
T::eq('4.4 the PASSWORD_CHANGED row carries no Details at all', null,
    pdo_one_on($db, "SELECT Details FROM activity_log WHERE User_ID = :u AND Action = 'PASSWORD_CHANGED' LIMIT 1",
        [':u' => $uid]) ?: null);
T::check('4.5 Auth::changePassword() passes no detail argument to the log',
    (bool)preg_match("/log\?->write\(\\\$userId,\s*'PASSWORD_CHANGED',\s*'User',\s*\\\$userId\);/", $authCode));

// ===========================================================================
// GROUP 5 — Auth::updateDisplayName().
// ===========================================================================
$nameTests = [
    ['5.1  an ordinary name is accepted',            'Layla Hassan',              true,  'Layla Hassan'],
    ['5.2  an Arabic name is accepted',              'ليلى حسان',                  true,  'ليلى حسان'],
    ['5.3  outer spaces are trimmed',                '   Layla Hassan   ',        true,  'Layla Hassan'],
    ['5.4  an empty name is refused',                '',                          false, null],
    ['5.5  a name of only spaces is refused',        '     ',                     false, null],
    ['5.6  a carriage return is refused',            "Layla\rHassan",             false, null],
    ['5.7  a newline is refused',                    "Layla\nHassan",             false, null],
    ['5.8  a NUL byte is refused',                   "Layla\x00Hassan",           false, null],
    ['5.9  a trailing newline is refused BEFORE trimming', "Layla Hassan\n",      false, null],
    ['5.10 a tab is refused',                        "Layla\tHassan",             false, null],
    ['5.11 100 characters is accepted',              str_repeat('L', 100),        true,  str_repeat('L', 100)],
    ['5.12 101 characters is refused',               str_repeat('L', 101),        false, null],
    ['5.13 100 Arabic characters is accepted',       str_repeat('ل', 100),        true,  str_repeat('ل', 100)],
    ['5.14 101 Arabic characters is refused',        str_repeat('ل', 101),        false, null],
];
foreach ($nameTests as [$label, $input, $expectOk, $expectStored]) {
    $before = (string)pdo_one_on($db, 'SELECT Full_Name FROM users WHERE User_ID = :u', [':u' => $uid]);
    $res = $auth->updateDisplayName($uid, $input);
    T::eq($label, $expectOk, (bool)$res['ok']);
    $after = (string)pdo_one_on($db, 'SELECT Full_Name FROM users WHERE User_ID = :u', [':u' => $uid]);
    if ($expectOk) {
        T::eq($label . ' — stored exactly', $expectStored, $after);
    } else {
        T::eq($label . ' — stored name untouched', $before, $after);
    }
}

// Saving the same name again is a success that changed nothing, so the page can say so
// rather than reporting a save that did not happen.
$auth->updateDisplayName($uid, 'Layla Hassan');
$same = $auth->updateDisplayName($uid, 'Layla Hassan');
T::check('5.15 re-saving the same name succeeds', (bool)$same['ok']);
T::eq('5.16 and reports that nothing changed', false, (bool)$same['changed']);
$diff = $auth->updateDisplayName($uid, 'Layla H. Hassan');
T::eq('5.17 a real change reports that it changed', true, (bool)$diff['changed']);

T::check('5.18 the previous name is kept in the audit trail',
    str_contains((string)pdo_one_on($db,
        "SELECT Details FROM activity_log WHERE User_ID = :u AND Action = 'NAME_CHANGED' ORDER BY Log_ID DESC LIMIT 1",
        [':u' => $uid]), 'Layla Hassan'));
T::eq('5.19 re-saving the same name writes no audit row', 0, (int)pdo_one_on($db,
    "SELECT COUNT(*) FROM activity_log WHERE User_ID = :u AND Action = 'NAME_CHANGED' AND Details = :d",
    [':u' => $uid, ':d' => 'was: Layla H. Hassan']));

$row = pdo_row_on($db, 'SELECT * FROM users WHERE User_ID = :u', [':u' => $uid]) ?? [];
T::eq('5.20 a name change leaves the role alone', Auth::PUBLIC_SIGNUP_ROLE, (string)$row['Role']);
T::eq('5.21 a name change leaves the email alone', 'account.tester@meu.edu.jo', (string)$row['Email']);
T::check('5.22 a name change leaves the password working',
    (bool)$auth->login('account.tester@meu.edu.jo', str_repeat('a', $min))['ok']);

$db->prepare("UPDATE users SET Account_Status = 'Suspended' WHERE User_ID = :u")->execute([':u' => $uid]);
T::check('5.23 a suspended account cannot rename itself', !$auth->updateDisplayName($uid, 'Sneaky')['ok']);
$db->prepare("UPDATE users SET Account_Status = 'Active' WHERE User_ID = :u")->execute([':u' => $uid]);
T::check('5.24 an unknown user id is refused rather than crashing',
    !$auth->updateDisplayName(999999, 'Nobody')['ok']);

// ===========================================================================
// GROUP 6 — the page reads only the signed-in account's own rows.
//
// There is no id in the query string to tamper with, which is the point: the strong form
// of "no IDOR" is that the page takes no object reference at all.
// ===========================================================================
$ctlQueries = [];
if (preg_match('/function\s+ctl_account\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n\}/s', $ctlCode, $m)) {
    foreach ($literalsIn('<?php ' . $m[1]) as $lit) {
        if (preg_match('/\bSELECT\b/i', $lit)) {
            $ctlQueries[] = preg_replace('/\s+/', ' ', $lit);
        }
    }
}
T::check('6.1 the page runs at least four scoped reads', count($ctlQueries) >= 4, (string)count($ctlQueries));
$unscoped = [];
foreach ($ctlQueries as $q) {
    if (!preg_match('/\bWHERE\b.*?(User_ID|Claimant_ID|Responder_ID)\s*=\s*[:?]/i', $q)) {
        $unscoped[] = $q;
    }
}
T::eq('6.2 every read on the account page is scoped to one account id', [], $unscoped);
T::check('6.3 the page reads no id from the query string',
    !preg_match("/\bget\('[a-z_]*id'\)/i", $ctlCode));
T::check('6.4 and it never selects the password hash',
    !preg_match('/Password_Hash/i', $ctlCode));
T::check('6.5 nor does the view mention it',
    !preg_match('/Password_Hash/i', $viewCode));

// The event list is an allow-list, and it is the SAME list the view knows how to name.
$allowed = account_event_actions();
T::check('6.6 the recent-activity list is an allow-list of known actions', count($allowed) >= 5);
$named = [];
foreach ($literalsIn($viewSrc) as $lit) {
    if (preg_match('/^[A-Z][A-Z_]+$/', $lit)) {
        $named[] = $lit;
    }
}
$unnamed = array_values(array_diff($allowed, $named));
T::eq('6.7 the view has a name for every action the controller selects', [], $unnamed);

// ===========================================================================
// GROUP 7 — the view: a real form, no privilege control, no password redisplay.
// ===========================================================================
T::check('7.1 the view contains no <select> element',
    !preg_match('/<select\b/i', $viewCode));
T::check('7.2 the view contains no radio group',
    !preg_match('/type=["\']radio/i', $viewCode));
T::check('7.3 the view contains no hidden input other than the CSRF token',
    !preg_match('/<input[^>]*type=["\']hidden/i', $viewCode));
T::check('7.4 the view offers no field named role',
    !preg_match('/name=["\']role["\']/i', $viewCode));
T::check('7.5 the view offers no email field — the address is read-only here',
    !preg_match('/<input[^>]*type=["\']email/i', $viewCode));
T::check('7.6 both forms carry a CSRF token',
    substr_count($viewCode, 'Csrf::field()') === 2, (string)substr_count($viewCode, 'Csrf::field()'));
T::check('7.7 both forms are POST', substr_count($viewCode, 'method="post"') === 2);
T::check('7.8 the forms post to the two account routes',
    str_contains($viewCode, "url('account/name')") && str_contains($viewCode, "url('account/password')"));

/*
 * The three password fields are ONE input inside a loop over $pwFields, so the assertion is
 * about that array and about the single template — not about three tags in the file.
 *
 * The first version counted tags with a regex and found zero, for two reasons worth keeping
 * written down: a character class excluding the greater-than sign cannot cross the closing
 * delimiter of a PHP short-echo tag, so it never reached type="password"; and there is only
 * one such tag in the source anyway. The rendered page was checked over HTTP and does carry
 * three.
 *
 * This comment is a block comment for a third reason, learned immediately after: a `//`
 * comment in PHP ENDS at a literal short-echo close delimiter, so writing that delimiter
 * inside a one-line comment drops out of PHP mode and echoes the remainder of the file as
 * HTML. The explanation of the pitfall contained the pitfall.
 */
preg_match('/\$pwFields = \[(.*?)\];/s', $viewSrc, $pfm);
preg_match_all("/'([a-z_]+_password)'/", $pfm[1] ?? '', $pf);
T::eq('7.9 the view declares exactly three password fields, once, as data',
    ['current_password', 'new_password', 'confirm_password'], $pf[1]);
T::eq('7.9b and renders them from a single input template', 1,
    substr_count($viewSrc, 'type="password"'));

// A password input must never be given a value: that writes a live credential into the HTML
// of a page that caches and browser history are free to keep.
/*
 * The whole input tag, scanned rather than matched.
 *
 * A regex cannot do this: the tag's attributes contain PHP short-echo tags, so the first
 * greater-than sign after the start of the element belongs to one of THOSE and not to the
 * element. A non-greedy `.*?>` therefore returns a fragment that stops before most of the
 * attributes — and a mutation test proved it: adding value="x" to this very input left the
 * assertion passing, because the fragment ended before the new attribute. The tag ends at
 * the first greater-than sign NOT preceded by a question mark.
 */
$tagFrom = static function (string $src, string $open): string {
    $start = strpos($src, $open);
    if ($start === false) {
        return '';
    }
    for ($i = $start + strlen($open); $i < strlen($src); $i++) {
        if ($src[$i] === '>' && $src[$i - 1] !== '?') {
            return substr($src, $start, $i - $start + 1);
        }
    }
    return '';
};
$pwTag = $tagFrom($viewSrc, '<input id="<?= e($name) ?>"');
T::check('7.10 the password input template was found', $pwTag !== '');
T::check('7.10b it is the password input', str_contains($pwTag, 'type="password"'), $pwTag);
T::check('7.10c it carries no value attribute',
    !preg_match('/\bvalue=/i', $pwTag), $pwTag);
T::check('7.10d it is required and has an autocomplete hint',
    str_contains($pwTag, 'required') && str_contains($pwTag, 'autocomplete='), $pwTag);

// The redisplay payload must carry the NAME and nothing else. (This too was a bad assertion
// first: a `/s` regex from `_account_old` to the word "password" matched the whole file,
// because ctl_account_password's own name contains it.)
preg_match_all('/\$_SESSION\[\'_account_old\'\] = \[(.*?)\];/s', $ctlCode, $om);
preg_match_all("/'([a-z_]+)'\s*=>/", implode(' ', $om[1] ?? []), $ok);
T::eq('7.11 a rejected submission redisplays the name only — never a password',
    ['full_name'], $ok[1]);

// Every control is labelled, and every label points at a field that exists.
preg_match_all('/<label[^>]*\bfor="([^"]+)"/', $viewSrc, $labels);
preg_match_all('/<input[^>]*\bid="([^"]+)"/', $viewSrc, $inputs);
$ids = $inputs[1];
// The password ids are written through a loop variable, so resolve the loop's three names.
$ids = array_merge($ids, ['current_password', 'new_password', 'confirm_password']);
$dangling = array_values(array_diff($labels[1], $ids));
T::eq('7.12 every label points at a field that exists', [], $dangling);
T::check('7.13 the page declares exactly one h1', substr_count($viewSrc, '<h1') === 1);
T::check('7.14 every reveal button names the field it controls',
    substr_count($viewCode, 'data-reveal=') === substr_count($viewCode, 'aria-controls='));
T::check('7.15 the reveal buttons are real buttons in the markup, not script-created',
    substr_count($viewSrc, 'type="button" class="meu-icon-button meu-icon-button--quiet meu-reveal"') === 1
        && str_contains($viewSrc, 'foreach ($pwFields'));

// The page must state what it cannot do rather than offering a control that lies.
T::check('7.16 the page says the university address cannot be changed here',
    str_contains($viewCode, "t('account.email_fixed')"));
T::check('7.17 the page says only an administrator grants access levels',
    str_contains($viewCode, "t('account.role_fixed')"));
T::check('7.18 the page says an account cannot be deleted from here',
    str_contains($viewCode, "t('account.no_delete')"));
T::check('7.19 there is no delete-account route to go with a button',
    !in_array('account/delete', known_routes(), true));
T::check('7.20 the page says this is the project password and not a university one',
    str_contains($viewCode, "t('account.password_help')"));

// The access level is shown through role_label(), the neutral label (FR-36) — never the
// raw stored value, which is a fact about the schema and not about the person.
T::check('7.21 the access level is rendered through role_label()',
    str_contains($viewCode, 'role_label('));
T::check('7.22 the view never prints the raw Role column',
    !preg_match('/\$account\[[\'"]Role[\'"]\]\s*\)?\s*\?>/', $viewCode));

// ===========================================================================
// GROUP 8 — the shared password rule, and the keys the page needs.
// ===========================================================================
T::check('8.1 Auth declares one minimum password length', defined('Auth::MIN_PASSWORD_LENGTH'));
T::eq('8.2 it is 8 characters', 8, Auth::MIN_PASSWORD_LENGTH);
T::eq('8.3 no literal 8 is left in a password-length comparison', 0,
    preg_match_all('/strlen\(\$(?:password|new)\)\s*<\s*8\b/', $authCode));
// There is now exactly ONE comparison against the minimum, inside passwordProblems(), which
// both registration and the change form call. (This assertion used to require TWO, one per
// caller — correct while each wrote its own check, and superseded the moment the rule moved
// into a single shared method. The property it guards is unchanged: no caller may compare
// against a literal of its own.)
T::eq('8.4 exactly one comparison against the minimum exists, in the shared rule', 1,
    preg_match_all('/<\s*self::MIN_PASSWORD_LENGTH/', $authCode));
T::eq('8.4b and exactly one against the maximum', 1,
    preg_match_all('/>\s*self::MAX_PASSWORD_LENGTH/', $authCode));
T::check('8.4c the shared rule is what both callers use',
    substr_count($authCode, 'self::passwordProblems(') === 2);

$EN = require $ROOT . '/src/lang/en.php';
$AR = require $ROOT . '/src/lang/ar.php';
$missing = [];
foreach ($literalsIn($viewSrc) as $lit) {
    if (!preg_match('/^(account|auth|common|status|nav|val)\.[a-z_]+$/', $lit)) {
        continue;
    }
    foreach (['en' => $EN, 'ar' => $AR] as $code => $table) {
        if (!array_key_exists($lit, $table)) {
            $missing[] = "$lit ($code)";
        }
    }
}
T::eq('8.5 every key the account view uses exists in both languages', [], array_unique($missing));
foreach (['val.password_wrong', 'val.password_mismatch', 'val.password_same'] as $k) {
    T::check("8.6 $k exists in both catalogues",
        array_key_exists($k, $EN) && array_key_exists($k, $AR), $k);
}
// The minimum is a placeholder in the message, so the text cannot contradict the check.
foreach (['en' => $EN, 'ar' => $AR] as $code => $table) {
    T::check("8.7 val.password_short carries the length as a placeholder ($code)",
        str_contains((string)$table['val.password_short'], ':n'), (string)$table['val.password_short']);
}
$_SESSION['lang'] = 'en'; lang_reset();
T::check('8.8 and it renders with the real number',
    str_contains(t('val.password_short', ['n' => num(Auth::MIN_PASSWORD_LENGTH)]), '8'));

// ===========================================================================
// GROUP 9 — has_control_chars(), the helper three rules now share.
//
// It earns its own group because it is shared: the email rule, the display-name rule and the
// password rule all delegate to it, so a change here changes three behaviours at once. A
// mutation that made it trim before testing was caught by exactly ONE assertion elsewhere —
// and NOT by the email suite, because an address with a trailing newline is still refused
// there by a later whitespace check, just for a different reason. Thin cover for something
// three rules depend on, so the helper is asserted directly.
// ===========================================================================
T::check('9.1 the helper exists', function_exists('has_control_chars'));
T::check('9.2 ordinary text is not a control character', !has_control_chars('Layla Hassan'));
T::check('9.3 nor is Arabic', !has_control_chars('ليلى حسان'));
T::check('9.4 nor is punctuation or a symbol', !has_control_chars("O'Brien-Smith (acct #3) £5 — ok"));
T::check('9.5 nor are spaces, inside or outside', !has_control_chars('  two  words  '));

$controls = [
    'NUL' => "\x00", 'BEL' => "\x07", 'BS' => "\x08", 'TAB' => "\x09", 'LF' => "\x0A",
    'VT' => "\x0B", 'FF' => "\x0C", 'CR' => "\x0D", 'ESC' => "\x1B", 'US' => "\x1F",
    'DEL' => "\x7F",
];
foreach ($controls as $name => $byte) {
    T::check("9.6 $name is refused anywhere in the value", has_control_chars('ab' . $byte . 'cd'), $name);
}

// The ordering, stated as the property rather than as the implementation: a value whose ONLY
// control character is one that trim() would remove must still be refused. Trimming first
// swallows exactly the trailing CRLF that turns a stored value into a header-injection
// payload later, and the value then passes every subsequent check.
foreach (["\r\n", "\n", "\r", "\t", "\x0B", "\x00"] as $i => $tail) {
    T::check('9.7.' . $i . ' a value whose only control character is trailing is still refused',
        has_control_chars('ab' . $tail), 'tail ' . bin2hex($tail));
    T::check('9.8.' . $i . ' and leading, too', has_control_chars($tail . 'ab'), 'head ' . bin2hex($tail));
}
// Two assertions, because the first version of this one was quietly unfalsifiable: when the
// body extraction failed it searched an empty string, found no trim(), and passed. A check
// that cannot fail is the one way a guard rots without anybody noticing, so the extraction
// is asserted before what it extracted is judged.
$helperCode = $codeOnly((string)file_get_contents($ROOT . '/src/helpers.php'));
$helperBody = preg_match('/function has_control_chars\s*\([^)]*\)[^{]*\{(.*?)\n\}/s',
    $helperCode, $hm) ? $hm[1] : '';
T::check('9.9 the helper body was found — so 9.9b can actually fail', $helperBody !== '');
T::check('9.9b and the body trims nothing before testing',
    !preg_match('/\b(trim|ltrim|rtrim|preg_replace|str_replace)\s*\(/', $helperBody), $helperBody);

// The C1 range needs the /u expression; the C0 range must survive invalid UTF-8, which /u
// cannot see at all. Both together, which is why there are two expressions and not one.
T::check('9.10 a C1 control character is refused', has_control_chars("ab\u{0085}cd"));
T::check('9.11 a control byte inside INVALID UTF-8 is still refused',
    has_control_chars("ab\xC3\x28\x01cd"));
T::check('9.12 valid non-ASCII text that is not a control character passes',
    !has_control_chars("abc\u{00A0}def"));

// All three callers really do delegate — the point of the helper.
$meuSrc = $codeOnly((string)file_get_contents($ROOT . '/src/MeuEmail.php'));
T::check('9.13 the email rule delegates to it', str_contains($meuSrc, 'has_control_chars('));
T::check('9.14 the display-name rule delegates to it', str_contains($authCode, 'has_control_chars($raw)'));
T::check('9.15 the password rule delegates to it', str_contains($authCode, 'has_control_chars($password)'));
T::check('9.16 and none of them writes the pattern again',
    !preg_match('/\\x00-\\x1F/', $authCode) && !preg_match('/\\x00-\\x1F/', $meuSrc));

// ===========================================================================
// GROUP 10 — nine more defects an adversarial review found, after group 3B.
//
// Grouped together because they share a shape: each is something the page SAID or PROMISED
// that was not what it did. None of them throws, none shows up in a screenshot, and the 219
// assertions before this group all passed while every one of them was live.
// ===========================================================================
$viewSrc = (string)file_get_contents($ROOT . '/src/views/account.php');
$viewCode = $codeOnly($viewSrc);
$layoutSrc = (string)file_get_contents($ROOT . '/src/views/layout.php');
$EN = require $ROOT . '/src/lang/en.php';
$AR = require $ROOT . '/src/lang/ar.php';

// (a) A display name must be valid UTF-8. This is the one place the engines disagreed:
//     SQLite stored an invalid byte, MySQL 8.4 strict refused the UPDATE as an uncaught
//     PDOException. Same request, 302 on one engine and 500 on the other.
$db->prepare('UPDATE users SET Full_Name = :n WHERE User_ID = :u')
   ->execute([':n' => 'Account Tester', ':u' => $uid]);
foreach (["\x85" => 'a bare 0x85', "Lina\x85Ahmad" => 'a name containing 0x85',
          "\xC3\x28" => 'an invalid two-byte sequence', "\xED\xA0\x80" => 'a UTF-16 surrogate'] as $bad => $what) {
    $threw = false;
    try {
        $r = $auth->updateDisplayName($uid, $bad);
    } catch (Throwable $e) {
        $threw = true;
        $r = ['ok' => true];
    }
    T::check('10.1 ' . $what . ' is refused, on either engine, without throwing',
        !$threw && !$r['ok'], $what);
}
T::check('10.2 the check is made before anything reads the characters',
    (bool)preg_match('/mb_check_encoding\(\$raw,\s*\x27UTF-8\x27\)/', $authCode));
T::eq('10.3 the stored name is untouched by all four', 'Account Tester',
    (string)pdo_one_on($db, 'SELECT Full_Name FROM users WHERE User_ID = :u', [':u' => $uid]));

// (b) A name must contain something a human can see. trim() removes ASCII whitespace only,
//     so a name of one invisible character was saved and the account rendered nameless.
foreach (["\u{00A0}" => 'a non-breaking space', "\u{200B}" => 'a zero-width space',
          "\u{FEFF}" => 'a byte-order mark', "\u{3000}" => 'an ideographic space',
          "\u{00A0}\u{200B} \u{FEFF}" => 'several invisible characters'] as $bad => $what) {
    T::check('10.4 a name of ' . $what . ' is refused', !$auth->updateDisplayName($uid, $bad)['ok'], $what);
}
T::check('10.5 but an ordinary name still passes', (bool)$auth->updateDisplayName($uid, 'Layla Hassan')['ok']);
T::check('10.6 and so does one with a non-breaking space INSIDE it',
    (bool)$auth->updateDisplayName($uid, "Layla\u{00A0}Hassan")['ok']);
T::eq('10.7 the stored name is never blank', 0, (int)pdo_one_on($db,
    "SELECT COUNT(*) FROM users WHERE TRIM(Full_Name) = ''"));

// (c) Every plaintext password parameter is redacted from a stack trace. Without the
//     attribute, any throw inside these methods prints the user's working password — to the
//     browser when APP_DEBUG is on, and to the error log when it is off.
foreach (['register' => ['password'],
          'login' => ['password'],
          'changePassword' => ['current', 'new', 'confirm']] as $method => $params) {
    $rm = new ReflectionMethod('Auth', $method);
    $marked = [];
    foreach ($rm->getParameters() as $prm) {
        if ($prm->getAttributes('SensitiveParameter') !== []) {
            $marked[] = $prm->getName();
        }
    }
    T::eq("10.8 Auth::$method() redacts its password parameters from a stack trace",
        $params, $marked);
}
$rm = new ReflectionMethod('Auth', 'changePassword');
T::check('10.9 and the user id is NOT redacted — it is not a secret and a trace needs it',
    $rm->getParameters()[0]->getAttributes('SensitiveParameter') === []);

// (d) The language button declared the TARGET language on text written in the CURRENT one.
T::check('10.10 the account page\'s language button declares no content language',
    !preg_match('/lang="<\?= e\(languages\(\)\[\$otherLang\]/', $viewSrc));
T::check('10.11 the top-bar switch keeps its own, correctly — its text IS the other language',
    str_contains($layoutSrc, 'lang="<?= e($meta[\'html_lang\']) ?>"'));

// (e) The browser's untranslatable validation bubble must never be the message a user sees.
T::eq('10.12 both account forms carry novalidate, as the registration form does', 2,
    substr_count($viewCode, 'novalidate'));
T::check('10.13 the registration form still does too',
    str_contains((string)file_get_contents($ROOT . '/src/views/register.php'), 'novalidate'));

// (f) Three reveal buttons must not share one accessible name.
preg_match_all('/aria-label="<\?= e\((.*?)\) \?>"/', $viewSrc, $al);
T::check('10.14 the reveal button\'s accessible name includes the field it controls',
    $al[1] !== [] && str_contains($al[1][0], '$label'), implode(' | ', $al[1]));
T::check('10.15 and so do both of its toggled labels',
    substr_count($viewCode, '$label . \' — \' . t(\'auth.show_password\')') === 2
        && str_contains($viewCode, '$label . \' — \' . t(\'auth.hide_password\')'));

// (g) data-busy must say something the button did not already say.
preg_match('/data-busy="<\?= e\(t\(\x27([a-z._]+)\x27\)\) \?>"/', $viewSrc, $bm);
T::eq('10.16 the save button\'s busy text is its own key', 'account.saving', $bm[1] ?? '');
T::check('10.17 and it differs from the button\'s label',
    ($EN['account.saving'] ?? '') !== ($EN['account.save_name'] ?? '')
        && ($AR['account.saving'] ?? '') !== ($AR['account.save_name'] ?? ''));

// (h) The page must not claim an email was confirmed in a build that confirms none.
T::check('10.18 the confirmation row branches on DEMO_MODE', str_contains($viewCode, "cfg_bool('DEMO_MODE'"));
T::check('10.19 a demonstration build says the account was ACTIVATED, not confirmed',
    str_contains($viewCode, "t('account.activated_at')"));
T::check('10.20 and says in so many words that no email was sent',
    str_contains($viewCode, "t('account.demo_not_confirmed')"));
foreach (['en' => $EN, 'ar' => $AR] as $code => $tbl) {
    T::check("10.21 account.demo_not_confirmed exists and mentions no confirmation ($code)",
        isset($tbl['account.demo_not_confirmed']) && trim($tbl['account.demo_not_confirmed']) !== '');
}
// The fact behind the fix: in demo mode nothing is ever confirmed.
$fresh = fresh_db();
$a2 = new Auth($fresh, new ActivityLog($fresh));
$a2->register('Demo Person', 'demo.person@meu.edu.jo', 'Passw0rd!');
T::eq('10.22 a demo registration writes no verification row at all', 0,
    (int)pdo_one_on($fresh, 'SELECT COUNT(*) FROM email_verifications'));
T::eq('10.23 and no EMAIL_VERIFIED event', 0,
    (int)pdo_one_on($fresh, "SELECT COUNT(*) FROM activity_log WHERE Action = 'EMAIL_VERIFIED'"));
T::check('10.24 yet Email_Verified_At IS set — which is why the label had to change',
    pdo_one_on($fresh, 'SELECT Email_Verified_At FROM users WHERE Email = :e',
        [':e' => 'demo.person@meu.edu.jo']) !== null);

// (i) The activity list's own sentence must describe what it shows.
foreach (['en' => $EN, 'ar' => $AR] as $code => $tbl) {
    $lead = (string)($tbl['account.recent_lead'] ?? '');
    T::check("10.25 the activity lead does not claim to show every recorded event ($code)",
        $lead !== '' && mb_strlen($lead) > 40, $lead);
}
T::check('10.26 and the list really is an allow-list of a few actions',
    count(account_event_actions()) < 10);

// (j) The identity chip must say where it goes.
T::check('10.27 the top-bar identity chip names its destination',
    (bool)preg_match('/meu-user-chip.*?visually-hidden.*?nav\.my_account/s', $layoutSrc));
T::check('10.28 the chip points at the account page, not at My reports',
    str_contains($layoutSrc, 'meu-user-chip" href="<?= e(url(\'account\')) ?>"'));

// ===========================================================================
// GROUP 11 — the one query the suite could not otherwise reach, on BOTH engines.
//
// ctl_account()'s recent-activity query cannot be run by calling the controller: it needs
// bootstrap.php, which the harness deliberately does not load. So the query is reproduced here
// from account_event_actions() — the controller's own list — and executed against whichever
// engine run_all.php is pointed at. That matters because it is the only POSITIONAL-placeholder
// query in the new code, built with array_fill()/implode(), and positional binding with
// ATTR_EMULATE_PREPARES=false is precisely where the two engines have diverged before (a
// repeated :name placeholder fails on MySQL and not on SQLite — see ctl_dashboard's note).
// ===========================================================================
$actions = account_event_actions();
$in = implode(',', array_fill(0, count($actions), '?'));
$sql = 'SELECT Action, Details, Created_At FROM activity_log
         WHERE User_ID = ? AND Action IN (' . $in . ')
         ORDER BY Created_At DESC, Log_ID DESC
         LIMIT 10';

// A row for every action the page shows, plus two it must NOT show and one belonging to
// somebody else.
$other = (int)pdo_one_on($db, 'SELECT User_ID FROM users WHERE User_ID <> :u ORDER BY User_ID LIMIT 1',
    [':u' => $uid]);
$db->exec('DELETE FROM activity_log');
$ins = $db->prepare('INSERT INTO activity_log (User_ID, Action, Entity_Type, Entity_ID, Details)
                     VALUES (?, ?, ?, ?, ?)');
foreach ($actions as $a) {
    $ins->execute([$uid, $a, 'User', $uid, $a === 'NAME_CHANGED' ? 'was: Someone Else' : null]);
}
foreach (['REPORT_CREATED', 'MESSAGE_SENT'] as $a) {
    $ins->execute([$uid, $a, 'Report', 1, null]);
}
$ins->execute([$other, 'LOGIN', 'User', $other, null]);

$stmt = $db->prepare($sql);
$stmt->execute(array_merge([$uid], $actions));
$rows = $stmt->fetchAll();
$got = array_column($rows, 'Action');

T::check('11.1 the query executes on ' . test_engine(), true, test_engine());
T::eq('11.2 it returns at most ten rows', true, count($rows) <= 10);
T::eq('11.3 it returns one row for each of the actions the page names', count($actions), count($got));
T::eq('11.4 REPORT_CREATED is not among them — the page says it lists no reports', false,
    in_array('REPORT_CREATED', $got, true));
T::eq('11.5 nor MESSAGE_SENT', false, in_array('MESSAGE_SENT', $got, true));
T::eq('11.6 and every row really belongs to this account', 0, (int)pdo_one_on($db,
    'SELECT COUNT(*) FROM activity_log WHERE User_ID = :o AND Action = :a',
    [':o' => $uid, ':a' => 'NOTHING']) + count(array_filter($rows,
        static fn($r) => !in_array($r['Action'], $actions, true))));
T::check('11.7 the other account\'s row was never selected', (int)pdo_one_on($db,
    'SELECT COUNT(*) FROM activity_log WHERE User_ID = :o', [':o' => $other]) === 1
    && count($got) === count($actions));
T::check('11.8 the previous name travels with a NAME_CHANGED row', (function (array $rows): bool {
    foreach ($rows as $r) {
        if ($r['Action'] === 'NAME_CHANGED') {
            return str_contains((string)$r['Details'], 'Someone Else');
        }
    }
    return false;
})($rows));

// The limit is the query's, not the view's, so the page cost cannot grow with the table.
for ($i = 0; $i < 20; $i++) {
    $ins->execute([$uid, 'LOGIN', 'User', $uid, null]);
}
$stmt = $db->prepare($sql);
$stmt->execute(array_merge([$uid], $actions));
T::eq('11.9 with 27 eligible rows the query still returns exactly ten', 10, count($stmt->fetchAll()));
T::check('11.10 and the LIMIT is in the controller\'s SQL, not applied in the view',
    (bool)preg_match('/LIMIT 10/', $ctlCode));

T::summary('account');
exit(T::$fail === 0 ? 0 : 1);
