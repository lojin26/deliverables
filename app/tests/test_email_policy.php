<?php
/**
 * The university email rule (FR-35), asserted end to end.
 *
 * The policy is written `@*.meu.edu.jo`: the exact base domain plus every syntactically valid
 * subdomain beneath it, to any depth. That is a RULE, not a list, and this suite exists to
 * keep it one rule in one place:
 *
 *   GROUP 0  the supplied fixture file itself is present and intact
 *   GROUP 1  all 34 cases from MEU_Desktop/reference/email-cases.json, each a real assertion
 *            against MeuEmail::isValid() — the fixtures stay the source of truth and are read
 *            at runtime, never copied into PHP
 *   GROUP 2  MeuEmail::isHostname() on its own, label by label and at both length bounds
 *   GROUP 3  normalization and duplicate accounts, against a real database on both engines
 *   GROUP 4  the rule is reachable through every public path AND is not forked — asserted
 *            with PHP's tokenizer, not with grep
 *   GROUP 5  a brand-new deep-subdomain account can actually sign in
 *   GROUP 6  the root comes from configuration, and a never-enumerated subdomain is accepted
 *
 * Every address here is a synthetic string. Nothing in this suite sends mail: the only
 * "delivery" in the application is Auth::register()'s verification token, and DEMO_MODE=1
 * (pinned by the harness) completes verification locally without SMTP.
 *
 * One real defect was found while writing this suite and is now fixed: the rule bounded the
 * DOMAIN at 253 characters but nothing bounded the whole address, while `users.Email` is
 * VARCHAR(150). A 160-character address passed every check and then failed at the INSERT —
 * SQLSTATE[22001] "Data too long for column 'Email'" out of register() on MySQL, an over-long
 * row on SQLite, where TEXT has no bound. It was invisible on the default test engine, which
 * is why group 3 registers against a real database and the deployment guide asks for a MySQL
 * run too. MeuEmail::MAX_LENGTH is the bound; assertions 3.20–3.23 hold it to the column.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== University email policy ==\n";

// ---------------------------------------------------------------------------
// Helpers.
// ---------------------------------------------------------------------------

/**
 * An address rendered safely for a one-line test title.
 *
 * Fixtures 30, 31 and 33 carry a CRLF, a null byte and a full-width full stop. Printing those
 * raw would break the line structure run_all.php parses, and would make two different fixtures
 * look identical in the output.
 */
$shown = static function (string $raw): string {
    if ($raw === '') {
        return '(empty string)';
    }
    $named = ["\0" => '\0', "\r" => '\r', "\n" => '\n', "\t" => '\t'];
    $out = preg_replace_callback(
        '/[\x00-\x1F\x7F]|[\x{80}-\x{10FFFF}]/u',
        static function (array $m) use ($named): string {
            $c = $m[0];
            if (isset($named[$c])) {
                return $named[$c];
            }
            return strlen($c) === 1
                ? sprintf('\x%02X', ord($c))
                : sprintf('[U+%04X]', (int)mb_ord($c, 'UTF-8'));
        },
        $raw
    );
    return $out ?? bin2hex($raw);
};

/**
 * Every function or method name CALLED in a piece of PHP, lower-cased.
 *
 * The tokenizer is not decoration here. Auth.php's own doc block says the old implementation
 * "compared the domain against a fixed list with `in_array()`" and names `meu.edu.jo`, so a
 * grep for either reports a fork that does not exist. Only a token stream can tell the
 * difference between code and the comment that describes code it no longer contains.
 */
$callsIn = static function (string $php): array {
    // An extracted body is a fragment with no opening tag, and token_get_all() would hand the
    // whole of it back as one T_INLINE_HTML token — an empty call set that reads exactly like
    // "this function calls nothing". Give it a tag so the fragment is really tokenized.
    $tokens = token_get_all(str_starts_with(ltrim($php), '<?') ? $php : '<?php ' . $php);
    $n = count($tokens);
    $names = [];
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING) {
            continue;
        }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j])
               && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        if (($tokens[$j] ?? null) === '(') {
            $names[strtolower($tokens[$i][1])] = true;
        }
    }
    return $names;
};

/** Every string literal in a piece of PHP — comments and doc blocks excluded by construction. */
$literalsIn = static function (string $php): array {
    $out = [];
    foreach (token_get_all(str_starts_with(ltrim($php), '<?') ? $php : '<?php ' . $php) as $t) {
        if (is_array($t) && in_array(
            $t[0],
            [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML],
            true
        )) {
            $out[] = $t[1];
        }
    }
    return $out;
};

/** The source of one function or method body, brace-matched from the token stream. */
$bodyOf = static function (string $php, string $fn): string {
    $tokens = token_get_all($php);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j])
               && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        $name = $tokens[$j] ?? null;
        if (!is_array($name) || $name[0] !== T_STRING || strcasecmp($name[1], $fn) !== 0) {
            continue;
        }
        $depth = 0;
        $body = '';
        for ($k = $j; $k < $n; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            if ($text === '{') {
                $depth++;
            }
            if ($depth > 0) {
                $body .= $text;
            }
            if ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    return $body;
                }
            }
        }
        return $body;
    }
    return '';
};

/** A hostname of exactly $total characters, every label valid. */
$hostnameOfLength = static function (int $total): string {
    $labels = [];
    $rem = $total;
    while ($rem > 0) {
        $len = min(63, $rem);
        $labels[] = str_repeat('x', $len);
        $rem -= $len;
        if ($rem > 0) {
            $rem--;                       // the separating dot
        }
    }
    return implode('.', $labels);
};

// ---------------------------------------------------------------------------
// GROUP 0 — the fixture file itself.
//
// Loaded at runtime so the kit's JSON stays the single source of truth. If it is missing the
// suite says so and exits non-zero: a suite that quietly asserts nothing is worse than none,
// and run_all.php's assertion-count guard reports the shortfall as well.
// ---------------------------------------------------------------------------
//
// THE VENDORED COPY, and why there is one. The kit lives BESIDE the project, not inside it, so
// it is not in the distributed archive — and a clean extract of that archive ran this suite
// with no fixtures at all: 118 assertions short and one loud failure. (Caught by installing
// from the ZIP and running the suite there, which is the only check that sees a file the
// packaging forgot.) `tests/fixtures/email-cases.json` is a byte-for-byte copy that ships with
// the project. The kit's copy is still PREFERRED when present, so the kit stays the source of
// truth in a development tree, and 0.5 below fails if the two ever differ.
$kitPath  = dirname(__DIR__, 2) . '/MEU_Desktop_Web_Kit/MEU_Desktop/reference/email-cases.json';
$vendored = __DIR__ . '/fixtures/email-cases.json';
$candidates = array_values(array_filter([
    (string)getenv('MEU_EMAIL_CASES'),
    $kitPath,
    $vendored,
    dirname(__DIR__) . '/reference/email-cases.json',
]));
$fixturePath = '';
foreach ($candidates as $c) {
    if (is_file($c)) {
        $fixturePath = $c;
        break;
    }
}
if ($fixturePath === '') {
    fwrite(STDERR, "FATAL: the supplied email fixtures were not found.\n"
        . "  Looked in:\n    - " . implode("\n    - ", $candidates) . "\n"
        . "  Set MEU_EMAIL_CASES=/path/to/email-cases.json, or restore the kit.\n");
    T::check('0.1 the supplied fixture file is present and parses', false,
        'not found in: ' . implode(' | ', $candidates));
    T::summary('email-policy');
    exit(1);
}
$fixture = json_decode((string)file_get_contents($fixturePath), true);
$cases = is_array($fixture) && isset($fixture['cases']) && is_array($fixture['cases'])
    ? $fixture['cases'] : [];
if ($cases === []) {
    fwrite(STDERR, "FATAL: $fixturePath parsed to no cases (" . json_last_error_msg() . ").\n");
    T::check('0.1 the supplied fixture file is present and parses', false,
        $fixturePath . ': ' . json_last_error_msg());
    T::summary('email-policy');
    exit(1);
}
T::check('0.1 the supplied fixture file is present and parses', true, $fixturePath);

$accepted = array_values(array_filter($cases, static fn($c) => ($c['accepted'] ?? false) === true));
$rejected = array_values(array_filter($cases, static fn($c) => ($c['accepted'] ?? null) === false));
T::check('0.2 the fixture still holds 34 cases — 11 accepted, 23 rejected',
    count($cases) === 34 && count($accepted) === 11 && count($rejected) === 23,
    sprintf('cases=%d accepted=%d rejected=%d', count($cases), count($accepted), count($rejected)));
T::eq('0.3 the fixture declares the configured root', MeuEmail::root(),
    strtolower(trim((string)($fixture['root'] ?? ''))));
// The vendored copy must not drift from the kit's. If both are present they must be identical;
// if only one is, there is nothing to compare and the message says so rather than passing by
// accident.
T::check('0.5 the vendored fixture copy is byte-identical to the kit\'s',
    !is_file($kitPath) || !is_file($vendored) || md5_file($kitPath) === md5_file($vendored),
    is_file($kitPath) && is_file($vendored)
        ? 'kit=' . substr((string)md5_file($kitPath), 0, 12) . ' vendored=' . substr((string)md5_file($vendored), 0, 12)
        : 'only one copy present (' . ($fixturePath ?: 'none') . ') — nothing to compare');

T::check('0.4 the fixture declares base domain + any valid subdomain allowed',
    ($fixture['allowBaseDomain'] ?? null) === true && ($fixture['allowAnyValidSubdomain'] ?? null) === true);

// ---------------------------------------------------------------------------
// GROUP 1 — every supplied case, against the real shared validator.
// ---------------------------------------------------------------------------
foreach ($cases as $case) {
    $id = (int)($case['id'] ?? 0);
    $input = (string)($case['input'] ?? '');
    $want = (bool)($case['accepted'] ?? false);
    $got = MeuEmail::isValid($input);
    T::check(
        sprintf('1.%d %s %s — %s', $id, $want ? 'accepts' : 'rejects',
            $shown($input), lcfirst((string)($case['reason'] ?? ''))),
        $got === $want,
        sprintf('expected=%s actual=%s reason=%s',
            var_export($want, true), var_export($got, true),
            MeuEmail::reason($input) === '' ? '(accepted)' : MeuEmail::reason($input))
    );
}

// ---------------------------------------------------------------------------
// GROUP 2 — the hostname part on its own.
//
// Called directly, with no address around it, so a failure names the part that broke rather
// than only "this address was refused".
// ---------------------------------------------------------------------------
$l63 = str_repeat('a', 63);
$l64 = str_repeat('b', 64);
T::check('2.1 an ordinary hostname passes', MeuEmail::isHostname('dept.meu.edu.jo'));
T::check('2.2 a 63-character label passes', MeuEmail::isHostname($l63 . '.meu.edu.jo'));
T::check('2.3 a 64-character label fails', !MeuEmail::isHostname($l64 . '.meu.edu.jo'));
T::check('2.4 a leading hyphen in a label fails', !MeuEmail::isHostname('-lab.meu.edu.jo'));
T::check('2.5 a trailing hyphen in a label fails', !MeuEmail::isHostname('lab-.meu.edu.jo'));
T::check('2.6 a hyphen inside a label passes', MeuEmail::isHostname('new-branch7.meu.edu.jo'));
T::check('2.7 an underscore fails', !MeuEmail::isHostname('team_lab.meu.edu.jo'));
T::check('2.8 an empty middle label fails', !MeuEmail::isHostname('dept..meu.edu.jo'));
T::check('2.9 an empty first label fails', !MeuEmail::isHostname('.meu.edu.jo'));
T::check('2.10 a trailing dot fails', !MeuEmail::isHostname('dept.meu.edu.jo.'));
T::check('2.11 a bare label with no dot fails', !MeuEmail::isHostname('meu'));
T::check('2.12 the empty string fails', !MeuEmail::isHostname(''));
$h253 = $hostnameOfLength(253);
$h254 = $hostnameOfLength(254);
T::check('2.13 exactly 253 characters passes', MeuEmail::isHostname($h253), 'len=' . strlen($h253));
T::check('2.14 254 characters fails', !MeuEmail::isHostname($h254), 'len=' . strlen($h254));
T::check('2.15 a numeric label passes', MeuEmail::isHostname('123.meu.edu.jo'));
T::check('2.16 a mixed-case hostname passes', MeuEmail::isHostname('Dept.MEU.EDU.JO'));
T::check('2.17 a literal asterisk fails', !MeuEmail::isHostname('*.meu.edu.jo'));
T::check('2.18 a non-ASCII separator fails', !MeuEmail::isHostname("meu\xEF\xBC\x8Eedu.jo"));
T::check('2.19 an embedded space fails', !MeuEmail::isHostname('some meu.edu.jo'));
T::check('2.20 a hostname is not judged against the university root',
    MeuEmail::isHostname('example.org'),
    'isHostname() is syntax only — the suffix rule is a separate step of reason()');

// ---------------------------------------------------------------------------
// GROUP 3 — normalization, and the duplicate accounts it must not create.
//
// Both directions matter. Too little normalization lets `Person@MEU.EDU.JO` register beside an
// existing `person@meu.edu.jo`; too much merges two real people into one account.
// ---------------------------------------------------------------------------
T::eq('3.1 normalize lowercases the whole address', 'person@dept.meu.edu.jo',
    MeuEmail::normalize('Person@Dept.MEU.EDU.JO'));
T::eq('3.2 normalize trims surrounding ordinary spaces', 'person@meu.edu.jo',
    MeuEmail::normalize('  person@meu.edu.jo  '));
T::eq('3.3 normalize does NOT strip a plus tag', 'person+test@lab.meu.edu.jo',
    MeuEmail::normalize('Person+Test@Lab.meu.edu.jo'));
T::eq('3.4 normalize does NOT rewrite a subdomain to the base domain', 'person@students.meu.edu.jo',
    MeuEmail::normalize('person@students.meu.edu.jo'));
T::eq('3.5 normalize is idempotent', 'person@meu.edu.jo',
    MeuEmail::normalize(MeuEmail::normalize('  Person@MEU.EDU.JO ')));
T::eq('3.6 normalize keeps a trailing CRLF so the control-character check still sees it',
    "person@meu.edu.jo\r\n", MeuEmail::normalize("person@meu.edu.jo\r\n"));

$db = fresh_db();
$auth = new Auth($db);

$r1 = $auth->register('Person One', 'Person@Dept.MEU.EDU.JO', 'Passw0rd!');
T::check('3.7 a mixed-case address registers', (bool)$r1['ok'], implode(' | ', $r1['errors']));
T::eq('3.8 it is stored lowercased', 'person@dept.meu.edu.jo',
    (string)pdo_one_on($db, 'SELECT Email FROM users WHERE User_ID = :u', [':u' => (int)$r1['user_id']]));
$r2 = $auth->register('Person Again', 'person@dept.meu.edu.jo', 'Passw0rd!');
T::eq('3.9 the same address in lower case is refused as a duplicate', false, $r2['ok']);
T::check('3.10 the refusal says the address is taken',
    in_array(t('val.email_taken'), $r2['errors'], true), implode(' | ', $r2['errors']));
T::eq('3.11 only one row exists for that address', 1,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM users WHERE Email = :e', [':e' => 'person@dept.meu.edu.jo']));

$students = $auth->register('Person Students', 'person@students.meu.edu.jo', 'Passw0rd!');
$staff    = $auth->register('Person Staff', 'person@staff.meu.edu.jo', 'Passw0rd!');
T::check('3.12 person@students.meu.edu.jo registers', (bool)$students['ok'], implode(' | ', $students['errors']));
T::check('3.13 person@staff.meu.edu.jo registers', (bool)$staff['ok'], implode(' | ', $staff['errors']));
T::check('3.14 the two subdomains are two DIFFERENT accounts',
    (int)$students['user_id'] !== (int)$staff['user_id'],
    sprintf('students=%d staff=%d', (int)$students['user_id'], (int)$staff['user_id']));
T::eq('3.15 both subdomain addresses are stored in full', 2,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM users WHERE Email IN (:a, :b)',
        [':a' => 'person@students.meu.edu.jo', ':b' => 'person@staff.meu.edu.jo']));

$plusA = $auth->register('Person Plus A', 'person+a@meu.edu.jo', 'Passw0rd!');
$plusB = $auth->register('Person Plus B', 'person+b@meu.edu.jo', 'Passw0rd!');
$bare  = $auth->register('Person Bare', 'person@meu.edu.jo', 'Passw0rd!');
T::check('3.16 person+a@meu.edu.jo registers', (bool)$plusA['ok'], implode(' | ', $plusA['errors']));
T::check('3.17 person+b@meu.edu.jo registers as a DIFFERENT account',
    (bool)$plusB['ok'] && (int)$plusA['user_id'] !== (int)$plusB['user_id'],
    implode(' | ', $plusB['errors']));
T::eq('3.18 the plus tag survives into storage', 'person+a@meu.edu.jo',
    (string)pdo_one_on($db, 'SELECT Email FROM users WHERE User_ID = :u', [':u' => (int)$plusA['user_id']]));
T::check('3.19 the untagged address is a third, separate account',
    (bool)$bare['ok'] && (int)$bare['user_id'] !== (int)$plusA['user_id']
        && (int)$bare['user_id'] !== (int)$plusB['user_id'],
    implode(' | ', $bare['errors']));

// Storage bound. Exactly 150 characters is the width of users.Email and must round-trip on
// BOTH engines — the address is built here rather than written out so it cannot drift from
// the column; 151 and above is the next three assertions.
$maxAddr = 'p@' . $hostnameOfLength(150 - 2 - strlen('.meu.edu.jo')) . '.meu.edu.jo';
$rMax = $auth->register('Max Width', $maxAddr, 'Passw0rd!');
T::check('3.20 an address at the Email column width (150) registers and round-trips',
    (bool)$rMax['ok'] && (string)pdo_one_on($db, 'SELECT Email FROM users WHERE User_ID = :u',
        [':u' => (int)$rMax['user_id']]) === $maxAddr,
    sprintf('len=%d engine=%s %s', strlen($maxAddr), test_engine(), implode(' | ', $rMax['errors'])));
// This group found a real defect and it is now fixed, so the assertion asserts the fix.
//
// The rule used to allow RFC lengths (64 local + 253 domain) while `users.Email` is
// VARCHAR(150). A 160-character address therefore passed every check and then failed at the
// INSERT — SQLSTATE[22001] on MySQL, an over-long row on SQLite. Two engines, two different
// wrong behaviours, and the person registering saw a crash instead of a message.
// MeuEmail::MAX_LENGTH is the bound; these three assertions hold it to the column.
$overAddr = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 20) . '.meu.edu.jo';
T::check('3.21 an address longer than the column is refused by the RULE, not by the database',
    !MeuEmail::isValid($overAddr) && strlen($overAddr) > MeuEmail::MAX_LENGTH,
    sprintf('len=%d reason=%s', strlen($overAddr), MeuEmail::reason($overAddr)));
T::eq('3.22 and it is refused for being too long, not for some other reason',
    'too_long', MeuEmail::reason($overAddr));
T::eq('3.23 the bound equals the users.Email column width', 150, MeuEmail::MAX_LENGTH);

// ---------------------------------------------------------------------------
// GROUP 4 — one rule, reached through every public path, forked nowhere.
// ---------------------------------------------------------------------------
$sample = [
    'person@meu.edu.jo'            => true,
    'person@students.meu.edu.jo'   => true,
    'person@north.it.lab.meu.edu.jo' => true,
    'person+test@lab.meu.edu.jo'   => true,
    'person@example.org'           => false,
    'person@notmeu.edu.jo'         => false,
    'person@meu.edu.jo.example.org' => false,
    'not-an-email'                 => false,
];
$i = 0;
foreach ($sample as $addr => $want) {
    $i++;
    T::check(
        sprintf('4.%d Auth::emailDomainAllowed() agrees with MeuEmail::isValid() on %s', $i, $addr),
        Auth::emailDomainAllowed($addr) === MeuEmail::isValid($addr)
            && Auth::emailDomainAllowed($addr) === $want,
        sprintf('auth=%s rule=%s expected=%s',
            var_export(Auth::emailDomainAllowed($addr), true),
            var_export(MeuEmail::isValid($addr), true), var_export($want, true))
    );
}
$disagree = [];
foreach ($cases as $case) {
    $in = (string)($case['input'] ?? '');
    if (Auth::emailDomainAllowed($in) !== MeuEmail::isValid($in)) {
        $disagree[] = (int)($case['id'] ?? 0);
    }
}
T::eq('4.9 the two agree on all 34 supplied cases', [], $disagree);

$authSrc = (string)file_get_contents(dirname(__DIR__) . '/src/Auth.php');
T::eq('4.10 emailDomainAllowed() delegates — its body calls MeuEmail::isValid and nothing else',
    ['isvalid' => true], $callsIn($bodyOf($authSrc, 'emailDomainAllowed')));

$domainLiterals = array_values(array_filter($literalsIn($authSrc),
    static fn($s) => stripos($s, 'meu.edu.jo') !== false));
T::eq('4.11 no string literal in Auth.php mentions the university domain', [], $domainLiterals);

$authCalls = $callsIn($authSrc);
$listFns = array_values(array_intersect(['in_array', 'array_search', 'array_flip'], array_keys($authCalls)));
T::eq('4.12 Auth.php holds no domain allow-list comparison', [], $listFns);
$suffixFns = array_values(array_intersect(
    ['str_contains', 'str_ends_with', 'str_starts_with', 'strpos', 'stripos', 'strrpos',
     'substr_compare', 'fnmatch'],
    array_keys($authCalls)
));
T::eq('4.13 Auth.php holds no substring or suffix comparison', [], $suffixFns);
$syntaxFns = array_values(array_intersect(
    ['filter_var', 'preg_match', 'preg_match_all', 'explode', 'substr_count', 'strpbrk', 'strstr'],
    array_keys($authCalls)
));
T::eq('4.14 Auth.php runs no address-syntax check of its own', [], $syntaxFns);

// The public signup path: the controller must hand the raw field to Auth and judge nothing.
$ctlSrc = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/auth_ctl.php');
$ctlBody = $bodyOf($ctlSrc, 'ctl_register');
$ctlCalls = $callsIn($ctlBody);
$ctlForbidden = array_values(array_intersect(
    ['in_array', 'str_contains', 'str_ends_with', 'str_starts_with', 'strpos', 'stripos',
     'filter_var', 'preg_match', 'explode', 'substr_count', 'allowed_email_domains'],
    array_keys($ctlCalls)
));
// Requires a NON-EMPTY call set as well: if the extraction ever returns nothing, "it calls
// none of the forbidden functions" is true and means nothing. An assertion that cannot fail
// is the one way this check could rot without anybody noticing.
T::check('4.15 ctl_register() validates no address itself',
    $ctlForbidden === [] && $ctlCalls !== [],
    sprintf('forbidden=[%s] calls=%d', implode(', ', $ctlForbidden), count($ctlCalls)));
T::check('4.16 ctl_register() reaches the rule only through Auth::register()',
    isset($ctlCalls['register']) && $ctlBody !== '',
    'calls: ' . implode(', ', array_keys($ctlCalls)));

// ---------------------------------------------------------------------------
// GROUP 5 — a deep-subdomain account can actually sign in.
//
// The point of the whole change: nobody enumerated `north.it.lab.meu.edu.jo`, and a member
// there must be able to register, be activated and log in with that exact address.
// ---------------------------------------------------------------------------
$db = fresh_db();
$auth = new Auth($db);
$deep = 'member@north.it.lab.meu.edu.jo';
$reg = $auth->register('Deep Member', $deep, 'Passw0rd!');
T::check('5.1 a deep-subdomain address registers', (bool)$reg['ok'], implode(' | ', $reg['errors']));
$row = pdo_row_on($db, 'SELECT * FROM users WHERE Email = :e', [':e' => $deep]);
T::eq('5.2 demo mode activates the account without SMTP', 'Active', (string)($row['Account_Status'] ?? ''));
T::check('5.3 demo mode records the verification time', ($row['Email_Verified_At'] ?? null) !== null);
T::eq('5.4 registration reports nothing left to verify', false, $reg['needs_verification']);
$login = $auth->login($deep, 'Passw0rd!');
T::check('5.5 Auth::login() succeeds with that exact address', (bool)$login['ok'], (string)($login['error'] ?? ''));
T::eq('5.6 the session payload carries the full subdomain address', $deep, (string)($login['user']['Email'] ?? ''));
T::check('5.7 the same address in mixed case also signs in',
    (bool)$auth->login('Member@North.IT.Lab.MEU.EDU.JO', 'Passw0rd!')['ok']);
T::check('5.8 the surrounding spaces a person pastes are tolerated at sign-in',
    (bool)$auth->login('  ' . $deep . '  ', 'Passw0rd!')['ok']);
T::eq('5.9 a wrong password for that address is refused', false, $auth->login($deep, 'wrong-password')['ok']);
T::eq('5.10 the new account got the least-privileged public signup role',
    Auth::PUBLIC_SIGNUP_ROLE, (string)($row['Role'] ?? ''));

// ---------------------------------------------------------------------------
// GROUP 6 — the root is configuration, and the rule needs no enumeration.
// ---------------------------------------------------------------------------
T::eq('6.1 MeuEmail::root() is the configured domain', 'meu.edu.jo', MeuEmail::root());
T::check('6.2 a brand-new subdomain nobody enumerated is accepted',
    MeuEmail::isValid('a@newly-created-dept.meu.edu.jo'));
T::check('6.3 so is a new deep subdomain nobody enumerated',
    MeuEmail::isValid('a@floor3.wing-b.newly-created-dept.meu.edu.jo'));
T::check('6.4 no subdomain is listed in configuration',
    !in_array('students.meu.edu.jo', allowed_email_domains(), true),
    'configured: ' . implode(', ', allowed_email_domains()));

putenv('MEU_EMAIL_DOMAINS=Example.AC.UK');
T::eq('6.5 root() follows the configuration, lower-cased', 'example.ac.uk', MeuEmail::root());
T::check('6.6 a subdomain of the reconfigured root is accepted',
    MeuEmail::isValid('a@dept.example.ac.uk'));
T::check('6.7 the old root is no longer accepted after reconfiguration',
    !MeuEmail::isValid('a@meu.edu.jo'));

putenv('MEU_EMAIL_DOMAINS=  first.example  ,second.example');
T::eq('6.8 root() takes the first entry of the list and trims it', 'first.example', MeuEmail::root());
T::check('6.9 a later list entry is NOT a second accepted root',
    !MeuEmail::isValid('a@second.example'),
    'the policy is one root plus its subdomains, not a list of domains');

putenv('MEU_EMAIL_DOMAINS=');
T::eq('6.10 an empty setting falls back to the shipped default', 'meu.edu.jo', MeuEmail::root());

putenv('MEU_EMAIL_DOMAINS=meu.edu.jo');
T::eq('6.11 the configuration is restored for the rest of the run', 'meu.edu.jo', MeuEmail::root());

T::summary('email-policy');
exit(T::$fail === 0 ? 0 : 1);
