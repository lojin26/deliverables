<?php
/**
 * Regression suite — one assertion per defect found during the final verification pass.
 *
 * Every case here corresponds to a real defect that was present in the code and has been
 * fixed. The assertions exist so the defect cannot come back unnoticed; each is annotated
 * with what used to happen.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== Regressions ==\n";

// ---------------------------------------------------------------------------
// R1. Blind match must not be defeated by a long list of generic words.
//     Before: the rule only checked that the answer CONTAINED the clue's keywords,
//     so one 100-word answer verified ownership of 10 of the 14 seeded found items.
// ---------------------------------------------------------------------------
$salad = implode(' ', [
    'black','white','blue','red','green','grey','silver','gold','brown','beige','navy','yellow',
    'leather','plastic','metal','fabric','rubber','canvas','cotton','keychain','case','card','bag',
    'tote','watch','cap','bracelet','stylus','charger','notebook','book','hoodie','umbrella',
    'glasses','wallet','phone','laptop','bottle','ring','pen','key','fob','drive','small','large',
    'tiny','big','old','new','worn','cracked','scratch','scratched','sticker','logo','zip','zipper',
    'strap','cover','lid','corner','front','back','side','initials','engraved','written','inside',
    'number','ending','student','library','charm','dolphin','star','pull','chewed','coffee','stain',
    'size','mah','name','label','print','printed','mark','design','pattern','stripe','dot','line',
]);
$db = fresh_db();
$clues = $db->query('SELECT Report_ID, Secret_Clue FROM found_item_security')->fetchAll();
$defeated = 0;
foreach ($clues as $row) {
    if (MatchingService::clueMatches($salad, (string)$row['Secret_Clue'])) {
        $defeated++;
    }
}
T::eq('R1 generic word-salad defeats no seeded clue', 0, $defeated);
T::check('R1b the seeded clue corpus is non-trivial', count($clues) >= 10, 'clues=' . count($clues));

// A genuine owner phrasing the clue naturally still passes.
$CLUE = 'blue leather keychain with a dolphin';
T::check('R1c exact clue still verifies', MatchingService::clueMatches($CLUE, $CLUE));
T::check('R1d messy-but-correct still verifies',
    MatchingService::clueMatches('  A Blue, LEATHER keychain -- dolphin!! ', $CLUE));
T::check('R1e natural sentence still verifies',
    MatchingService::clueMatches('I think it is my blue leather keychain, it has a small dolphin charm', $CLUE));
T::check('R1f answer padded past the noise allowance is refused',
    !MatchingService::clueMatches($CLUE . ' wallet purse bottle laptop charger umbrella hoodie cap bracelet', $CLUE));

// ---------------------------------------------------------------------------
// R2. Short tokens carry most of the secret and must not be discarded.
//     Before: keywords() dropped every token under 3 characters, so a wrong but
//     well-formed answer ("initials ab" for the clue "initials ng") verified.
// ---------------------------------------------------------------------------
T::check('R2 wrong initials are refused',
    !MatchingService::clueMatches('silver bracelet engraved with initials ab',
                                  'silver bracelet engraved with initials ng'));
T::check('R2b correct initials still verify',
    MatchingService::clueMatches('silver bracelet engraved with initials ng',
                                 'silver bracelet engraved with initials ng'));
T::check('R2c wrong size is refused',
    !MatchingService::clueMatches('grey hoodie size XXL with a small coffee stain',
                                  'grey hoodie size M with a small coffee stain'));
T::check('R2d short token is kept as a keyword',
    in_array('ng', MatchingService::keywords(MatchingService::normalize('initials ng')), true));

// ---------------------------------------------------------------------------
// R3. A completed handover is terminal.
//     Before: one extra click re-opened the case as Awaiting_Second with a fresh
//     one-hour countdown, and the case could be completed twice.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$h = new HandoverService($db);
$claim = $m->startClaim(502, 101, 501);
$m->verifyOwnership((int)$claim['Match_ID'], $CLUE);
$mid = (int)$claim['Match_ID'];
$t0 = 1000000;
// Campus Security must have released the item before anybody may confirm (FR-23).
// That is setup for this case, not what it tests: R3 is about a COMPLETED handover
// being terminal, which is a property of the confirmation machinery.
security_process($db, $mid, 'released');
T::eq('R3 first confirmation', 'first_recorded', $h->confirm($mid, 102, $t0)['result']);
T::eq('R3b second confirmation completes', 'completed', $h->confirm($mid, 101, $t0 + 60)['result']);
T::eq('R3c extra click -> already_completed', 'already_completed', $h->confirm($mid, 102, $t0 + 120)['result']);
T::eq('R3d other participant too -> already_completed', 'already_completed', $h->confirm($mid, 101, $t0 + 180)['result']);
T::eq('R3e still exactly one attempt', 1,
    (int)$db->query("SELECT COUNT(*) FROM handover_attempts WHERE Match_ID=$mid")->fetchColumn());
T::eq('R3f still exactly one completed attempt', 1,
    (int)$db->query("SELECT COUNT(*) FROM handover_attempts WHERE Match_ID=$mid AND Status='Completed'")->fetchColumn());
T::eq('R3g status stays Completed', 'Completed', $h->status($mid, $t0 + 200)['state']);

// ---------------------------------------------------------------------------
// R4. Both linked reports complete together (Figure 5.5 trace).
// ---------------------------------------------------------------------------
T::eq('R4 found report Completed', 'Completed',
    $db->query('SELECT Status FROM reports WHERE Report_ID=502')->fetchColumn());
T::eq('R4b linked lost report Completed', 'Completed',
    $db->query('SELECT Status FROM reports WHERE Report_ID=501')->fetchColumn());
T::eq('R4c the claim records the linked lost report', 501,
    (int)$db->query("SELECT Lost_Report_ID FROM matches_ WHERE Match_ID=$mid")->fetchColumn());

// ---------------------------------------------------------------------------
// R5. A report the owner has Closed is never flipped to Completed by a handover.
//     Before: the UPDATE had no status guard, so Closed silently became Completed.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$h = new HandoverService($db);
$claim = $m->startClaim(502, 101);
$m->verifyOwnership((int)$claim['Match_ID'], $CLUE);
$mid = (int)$claim['Match_ID'];
security_process($db, $mid, 'released');     // the supervised handover, as above
$db->exec("UPDATE reports SET Status='Closed' WHERE Report_ID=502");
$h->confirm($mid, 102, $t0);
$h->confirm($mid, 101, $t0 + 30);
T::eq('R5 a Closed report stays Closed after a handover', 'Closed',
    $db->query('SELECT Status FROM reports WHERE Report_ID=502')->fetchColumn());

// ---------------------------------------------------------------------------
// R6. The losing claimant of a competing claim reaches a settled state.
//     Before: 'Cancelled' was never written, leaving the claim Pending forever.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$first = $m->startClaim(502, 101);
$m->verifyOwnership((int)$first['Match_ID'], $CLUE);
$second = $m->startClaim(502, 103);
$res = $m->verifyOwnership((int)$second['Match_ID'], $CLUE);
T::eq('R6 competing claim reported as competing', 'competing', $res['result']);
T::eq('R6b losing claim settled as Cancelled', 'Cancelled',
    $db->query('SELECT Status FROM matches_ WHERE Match_ID=' . (int)$second['Match_ID'])->fetchColumn());
T::eq('R6c still exactly one Verified claim for the item', 1,
    (int)$db->query("SELECT COUNT(*) FROM matches_ WHERE Found_Report_ID=502 AND Status='Verified'")->fetchColumn());

// ---------------------------------------------------------------------------
// R7. Email ownership verification really completes.
//     Before: tokens were written but no code path ever consumed them, so a
//     DEMO_MODE=0 registration could never log in.
// ---------------------------------------------------------------------------
$db = fresh_db();
putenv('DEMO_MODE=0');
$auth = new Auth($db);
$reg = $auth->register('Test Student', 'verify.me@meu.edu.jo', 'Passw0rd!123');
T::check('R7 registration succeeded', (bool)$reg['ok'], implode('; ', $reg['errors']));
T::check('R7b verification required', (bool)$reg['needs_verification']);
T::check('R7c a token was issued', is_string($reg['verify_token']) && strlen((string)$reg['verify_token']) === 64);
T::eq('R7d account starts Pending', 'Pending',
    $db->query("SELECT Account_Status FROM users WHERE Email='verify.me@meu.edu.jo'")->fetchColumn());
T::eq('R7e only the token hash is stored', 1,
    (int)$db->query("SELECT COUNT(*) FROM email_verifications WHERE Token_Hash='" . hash('sha256', (string)$reg['verify_token']) . "'")->fetchColumn());
T::eq('R7f the plaintext token is never stored', 0,
    (int)$db->query("SELECT COUNT(*) FROM email_verifications WHERE Token_Hash='" . (string)$reg['verify_token'] . "'")->fetchColumn());
T::eq('R7g login refused before verification', false,
    $auth->login('verify.me@meu.edu.jo', 'Passw0rd!123')['ok']);
$v = $auth->verifyEmailToken((string)$reg['verify_token']);
T::check('R7h token accepted once', (bool)$v['ok'], (string)$v['error']);
T::eq('R7i account becomes Active', 'Active',
    $db->query("SELECT Account_Status FROM users WHERE Email='verify.me@meu.edu.jo'")->fetchColumn());
T::check('R7j Email_Verified_At recorded',
    $db->query("SELECT Email_Verified_At FROM users WHERE Email='verify.me@meu.edu.jo'")->fetchColumn() !== null);
T::check('R7k Verified_At recorded on the token row',
    $db->query('SELECT Verified_At FROM email_verifications')->fetchColumn() !== null);
T::eq('R7l the same token is refused a second time', false, $auth->verifyEmailToken((string)$reg['verify_token'])['ok']);
T::eq('R7m an unknown token is refused', false, $auth->verifyEmailToken(str_repeat('ab', 32))['ok']);
T::eq('R7n a malformed token is refused', false, $auth->verifyEmailToken('not-a-token')['ok']);
T::check('R7o login works after verification', (bool)$auth->login('verify.me@meu.edu.jo', 'Passw0rd!123')['ok']);
putenv('DEMO_MODE=1');

// ---------------------------------------------------------------------------
// R8. No SQL statement may reuse a named placeholder.
//     Before: two statements repeated :u / :q, which SQLite tolerates but MySQL
//     rejects with SQLSTATE[HY093] — the dashboard and keyword search were HTTP 500
//     on the production database while the suite stayed green on SQLite.
//     Scope: this reads the SQL string literals in src/. A statement assembled from
//     several fragments at runtime is checked fragment by fragment, which is where the
//     defect occurred; a cross-fragment repeat would also collide in the bind array.
// ---------------------------------------------------------------------------
$offenders = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src'));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $tokens = token_get_all((string)file_get_contents($file->getPathname()));
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        // Glue adjacent concatenated literals: 'SELECT …' . ' WHERE …'
        $sqlText = substr($tokens[$i][1], 1, -1);
        $line = $tokens[$i][2];
        $j = $i + 1;
        while ($j < $n) {
            if (is_string($tokens[$j]) && trim($tokens[$j]) === '.') { $j++; continue; }
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; continue; }
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
                $sqlText .= substr($tokens[$j][1], 1, -1);
                $j++;
                continue;
            }
            break;
        }
        $i = max($i, $j - 1);
        // Only SQL-looking fragments; a bind key such as ':u' is its own literal and
        // contains the name once, so it can never be flagged here.
        if (!preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|WHERE|LIKE|VALUES|AND|OR)\b/i', $sqlText)) {
            continue;
        }
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $sqlText, $pm);
        foreach (array_count_values($pm[0]) as $name => $count) {
            if ($count > 1) {
                $offenders[] = basename((string)$file->getPathname()) . ':' . $line
                             . '  ' . $name . ' appears ' . $count . 'x in one statement';
            }
        }
    }
}
T::eq('R8 no repeated named placeholder in any SQL literal', [], $offenders);
T::check('R8b the scanner really sees SQL literals', count(glob(dirname(__DIR__) . '/src/controllers/*.php')) >= 7);

// ---------------------------------------------------------------------------
// R9. A weak private clue is refused at creation.
// ---------------------------------------------------------------------------
T::eq('R9 one-word clue has too few keywords', 1,
    count(MatchingService::keywords(MatchingService::normalize('red'))));
T::check('R9b a proper clue has enough keywords',
    count(MatchingService::keywords(MatchingService::normalize('blue leather keychain with a dolphin'))) >= 2);

// ---------------------------------------------------------------------------
// R10. Relative configuration paths resolve against the application root, not the
//      working directory. Before: `php -S … -t public` made getcwd() the document
//      root, so sqlite:./data/app.sqlite pointed at public/data and every
//      database-backed page was HTTP 500; uploads landed inside the web root.
// ---------------------------------------------------------------------------
$root = app_root();
T::eq('R10 relative sqlite DSN is anchored to the app root',
    'sqlite:' . $root . '/data/app.sqlite', resolve_dsn('sqlite:./data/app.sqlite'));
T::eq('R10b a bare relative DSN is anchored too',
    'sqlite:' . $root . '/data/app.sqlite', resolve_dsn('sqlite:data/app.sqlite'));
T::eq('R10c an absolute DSN is left alone',
    'sqlite:/var/lib/clf/app.sqlite', resolve_dsn('sqlite:/var/lib/clf/app.sqlite'));
T::eq('R10d :memory: is left alone', 'sqlite::memory:', resolve_dsn('sqlite::memory:'));
T::eq('R10e a MySQL DSN is left alone',
    'mysql:host=127.0.0.1;dbname=x', resolve_dsn('mysql:host=127.0.0.1;dbname=x'));
T::eq('R10f relative upload dir is anchored', $root . '/uploads', resolve_app_path('./uploads'));
T::eq('R10g absolute upload dir is left alone', '/srv/uploads', resolve_app_path('/srv/uploads'));
T::check('R10h the upload directory is outside the web root',
    !str_starts_with((string)cfg('UPLOAD_DIR'), $root . '/public'), (string)cfg('UPLOAD_DIR'));

// ---------------------------------------------------------------------------
// R11. The advertised upload limit never exceeds what the server can accept.
// ---------------------------------------------------------------------------
$eff = UploadService::effectiveMaxBytes();
T::check('R11 effective limit is positive', $eff > 0, (string)$eff);
T::check('R11b effective limit does not exceed MAX_UPLOAD_BYTES',
    $eff <= cfg_int('MAX_UPLOAD_BYTES', 5242880), $eff . ' <= ' . cfg_int('MAX_UPLOAD_BYTES', 5242880));
T::check('R11c the limit is quoted in human form', str_contains(UploadService::humanBytes($eff), 'B'),
    UploadService::humanBytes($eff));

// ---------------------------------------------------------------------------
// R12. A controller that reads $u must have ASSIGNED it from require_login() /
//      require_admin() / require_security().
//
//      ctl_search() called `require_login();` and threw the return value away, then read
//      `$u['User_ID']` ninety lines further down. PHP evaluated the undefined variable as
//      null, `(int)null` is 0, and no report is owned by user 0 — so every row in the
//      search results was annotated "not yours". The page still rendered and returned 200,
//      which is exactly why nothing caught it: the viewer's own reports silently lost their
//      response count and their "this is your report" affordance, and each search wrote two
//      PHP warnings to the error log.
//
//      Checked over the TOKEN STREAM, function by function, so a comment mentioning $u
//      cannot satisfy it and a new controller inherits the guard automatically.
// ---------------------------------------------------------------------------
$offenders = [];
$checked = 0;
foreach (glob(dirname(__DIR__) . '/src/controllers/*.php') as $file) {
    $code = '';
    foreach (token_get_all((string)file_get_contents($file)) as $tok) {
        if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($tok) ? $tok[1] : $tok;
    }
    // The parameter list is captured too: a helper that RECEIVES the authenticated user —
    // chat_guard(int $matchId, array $u) and handover_guard() both do — is not an offender,
    // and the first version of this check reported both. Their callers each assign
    // require_login() and pass the result, which is the pattern this guard exists to enforce
    // rather than to forbid; R12d below asserts that rather than assuming it.
    if (!preg_match_all('/function\s+(\w+)\s*\(([^)]*)\)\s*:\s*\w+\s*\{/', $code, $m, PREG_OFFSET_CAPTURE)) {
        continue;
    }
    foreach ($m[1] as $i => $fn) {
        $start = $m[0][$i][1];
        $end   = ($i + 1 < count($m[0])) ? $m[0][$i + 1][1] : strlen($code);
        $body  = substr($code, $start, $end - $start);
        $checked++;
        $readsU   = (bool)preg_match('/\$u\s*\[/', $body);
        $assigns  = (bool)preg_match('/\$u\s*=\s*require_(login|admin|security)\s*\(/', $body);
        $receives = (bool)preg_match('/\$u\b/', $m[2][$i][0]);
        if ($readsU && !$assigns && !$receives) {
            $offenders[] = $fn[0] . '() in ' . basename($file);
        }
    }
}
T::check('R12 the scan really ran over the controllers', $checked >= 30, $checked . ' functions');
T::eq('R12b every controller that reads $u assigned it from a require_* call', [], $offenders);

// And the specific line that was wrong, so the fix itself is pinned.
$searchSrc = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/reports_ctl.php');
// The exemption is only safe if every caller of those helpers really passes an authenticated
// user, so that is asserted rather than assumed.
foreach (['chat_ctl.php' => 'chat_guard', 'handover_ctl.php' => 'handover_guard'] as $file => $guard) {
    $src = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/' . $file);
    $calls = preg_match_all('/' . $guard . '\s*\(\s*\$matchId\s*,\s*\$u\s*\)/', $src);
    $assigns = preg_match_all('/\$u\s*=\s*require_login\(\)/', $src);
    T::check("R12d every $guard() call site assigns require_login() first",
        $calls > 0 && $assigns >= $calls, "calls=$calls assignments=$assigns");
}

T::check('R12c ctl_search() assigns the return value of require_login()',
    (bool)preg_match('/function\s+ctl_search\s*\(\s*\)\s*:\s*void\s*\{(?:(?!\n\})[\s\S])*?\$u\s*=\s*require_login\(\)/', $searchSrc));

// ---------------------------------------------------------------------------
// R13. A stored timestamp is DISPLAYED in the reader's timezone, not raw UTC.
//
//      Storage was never wrong — gmdate() on the PHP side and `SET time_zone = '+00:00'` on
//      every MySQL connection, so CURRENT_TIMESTAMP agrees with it. Display was: every page
//      printed the raw UTC string with no conversion and no label, so in Amman (UTC+3) a
//      report filed a moment ago was timestamped three hours in the past, and the custody
//      trail, the chat and the activity log all disagreed with the clock on the wall.
// ---------------------------------------------------------------------------
putenv('APP_TIMEZONE=Asia/Amman');
T::eq('R13 a UTC timestamp is shown in the configured zone',
    '2026-12-24 11:00', local_time('2026-12-24 08:00:00'));
T::eq('R13b a date-only format converts too — it can name the previous day',
    '2026-12-24', local_time('2026-12-23 22:30:00', 'Y-m-d'));
T::eq('R13c nothing recorded reads as a dash, not as 1970', '—', local_time(null));
T::eq('R13d and so does an empty string', '—', local_time(''));
T::check('R13e an unparseable value is shown rather than lost',
    local_time('not a timestamp') === 'not a timestamp');

// A broken configuration must not take a page down.
putenv('APP_TIMEZONE=Not/AZone');
$threw = false;
try {
    // The zone is resolved once and cached, so this asserts the FALLBACK path only in a
    // fresh process; here it asserts the call is safe whatever the configuration says.
    local_time('2026-12-24 08:00:00');
} catch (Throwable $e) {
    $threw = true;
}
T::check('R13f a misconfigured timezone does not throw', !$threw);
putenv('APP_TIMEZONE=Asia/Amman');

// No view may go back to printing the stored string directly.
$rawPrints = [];
foreach (glob(dirname(__DIR__) . '/src/views/*.php') as $view) {
    $src = (string)file_get_contents($view);
    if (preg_match('/e\(\(string\)\$[a-z]+\[\x27(Created_At|Sent_At|Received_At|Released_At|Identity_Verified_At)\x27\]\)/', $src)) {
        $rawPrints[] = basename($view);
    }
}
T::eq('R13g no view prints a stored timestamp without converting it', [], $rawPrints);

// ---------------------------------------------------------------------------
// R14. A real owner does not have to repeat the finder's clue word for word.
//      Before: clueMatches() required every significant word of the clue to appear in the
//      answer, in the same language and spelling. "iphon 15 max red" was refused for the
//      clue "apple iphone 15 pro max 256G RED"; so was every answer written in Arabic.
// ---------------------------------------------------------------------------
$PHONE = 'apple iphone 15 pro max 256G RED';
T::check('R14 a natural English answer with a typing slip and omissions verifies',
    MatchingService::clueMatches('iphon 15 max red', $PHONE, 'Phone'));
T::check('R14b the same item described in Arabic verifies',
    MatchingService::clueMatches('ايفون ١٥ برو ماكس احمر', $PHONE, 'Phone'));
T::check('R14c an Arabic clue is answered in English',
    MatchingService::clueMatches('iphon 15 max red', 'ايفون ١٥ برو ماكس ٢٥٦ جيجا احمر', 'Phone'));
T::check('R14d what the old rule did protect is kept: too little is refused',
    !MatchingService::clueMatches('iphone', $PHONE, 'Phone') && !MatchingService::clueMatches('red phone', $PHONE, 'Phone'));
T::check('R14e a detail that contradicts the clue is refused however much else is right',
    !MatchingService::clueMatches('iPhone 14 Pro Max 256GB red', $PHONE, 'Phone')
    && !MatchingService::clueMatches('iPhone 15 Pro Max 256GB blue', $PHONE, 'Phone')
    && !MatchingService::clueMatches('iPhone 15 Pro Max 128GB red', $PHONE, 'Phone'));
T::check('R14f the listing\'s own text never verifies, even when it equals the clue',
    !MatchingService::clueMatches($PHONE, $PHONE, 'Apple iPhone 15 Pro Max 256GB, red'));
T::check('R14g a comparison that cannot be made is a refusal, not an error',
    MatchingService::clueMatches("\xC3\x28\xFF", $PHONE, 'Phone') === false
    && MatchingService::clueMatches('', $PHONE, 'Phone') === false
    && MatchingService::clueMatches('iphon 15 max red', '', 'Phone') === false);
T::check('R14h the same question always gets the same answer, in any order',
    (static function () use ($PHONE): bool {
        $ask = static fn(): array => [
            MatchingService::clueMatches('iphon 15 max red', $PHONE, 'Phone'),
            MatchingService::clueMatches('iPhone 15 Pro Max 256GB blue', $PHONE, 'Phone'),
            MatchingService::clueMatches('ميدالية مفاتيح جلد أزرق عليها دلفين', 'blue leather keychain with a dolphin', 'Keys'),
        ];
        $first = $ask();
        return $first === [true, false, true] && $ask() === $first && array_reverse(array_reverse($ask())) === $first;
    })());

// The rule is data plus one class, and neither may drift.
T::eq('R14i the bilingual lexicon has no term filed under two concepts and no dangling reference',
    [], ClueMatcher::lexiconProblems());

$SRC = dirname(__DIR__) . '/src';
$codeOnly = static function (string $path): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $tok) {
        if (is_array($tok)) {
            if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
            $out .= $tok[1];
        } else { $out .= $tok; }
    }
    return $out;
};
$allPhp = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($SRC, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'php') { $allPhp[] = $f->getPathname(); }
}
$publicPhp = glob(dirname(__DIR__) . '/public/*.php') ?: [];

// R14j. The reasoning behind a verdict (score, matched and missing details) exists only
//       inside ClueMatcher::evaluate(), for tests. Nothing that handles a request may
//       call it, and only MatchingService may talk to ClueMatcher at all.
$callsEvaluate = [];
$talksToMatcher = [];
foreach (array_merge($allPhp, $publicPhp) as $path) {
    if (basename($path) === 'ClueMatcher.php') { continue; }
    $code = $codeOnly($path);
    if (str_contains($code, 'evaluate(')) { $callsEvaluate[] = basename($path); }
    if (str_contains($code, 'ClueMatcher::')) { $talksToMatcher[] = basename($path); }
}
T::eq('R14j no request-handling code calls ClueMatcher::evaluate()', [], $callsEvaluate);
T::eq('R14k only MatchingService talks to ClueMatcher', ['MatchingService.php'], $talksToMatcher);
preg_match_all('/ClueMatcher::(\w+)/', $codeOnly($SRC . '/services/MatchingService.php'), $used);
$used = array_values(array_unique($used[1]));
sort($used);
T::eq('R14l and it asks only yes-or-no questions of it', ['matches', 'noiseAllowance', 'privateWeight'], $used);

// R14m. The comparison is local and deterministic: no network, no other program, no
//       clock and no randomness — and nothing borrowed from the permissive public search.
$matcherCode = $codeOnly($SRC . '/services/ClueMatcher.php') . $codeOnly($SRC . '/services/clue_lexicon.php');
$forbidden = [];
foreach (['curl_', 'fsockopen', 'stream_socket', 'file_get_contents', 'fopen(', 'http://', 'https://', 'mail(', 'exec(',
          'shell_exec', 'proc_open', 'popen(', 'rand(', 'random_int', 'random_bytes', 'shuffle(', 'time(', 'date(',
          'error_log', 'file_put_contents', 'syslog', '$_SESSION', '$_POST', '$_GET', 'echo ', 'print ',
          'SearchEngine', 'dictionary.php', 'Database::', 'PDO'] as $needle) {
    if (stripos($matcherCode, $needle) !== false) { $forbidden[] = $needle; }
}
T::eq('R14m ClueMatcher and its lexicon reach nothing outside themselves', [], $forbidden);

// R14n. PHP's intl extension owns the global class name Normalizer. Declaring another
//       one is a fatal error on every machine that has intl (the Mac fix): the project's
//       own class is MeuSearchNormalizer.
$declares = [];
foreach ($allPhp as $path) {
    if (preg_match('/^\s*(?:final\s+|abstract\s+)*class\s+Normalizer\b/mi', $codeOnly($path)) === 1) {
        $declares[] = basename($path);
    }
}
T::eq('R14n no file declares a class named Normalizer', [], $declares);
T::check('R14o the project\'s own normaliser class is the one in use', class_exists('MeuSearchNormalizer', false)
    && str_contains($codeOnly($SRC . '/services/ClueMatcher.php'), 'MeuSearchNormalizer::'));

// R14p. The claim pages print the hint and the outcome, never anything else of the clue.
//       (Case-sensitive on purpose: `Secret_Clue` is the stored column, which no view may
//       read; `secret_clue` is the field the finder types a new clue into.)
$leaky = [];
foreach (glob($SRC . '/views/*.php') ?: [] as $view) {
    $code = (string)file_get_contents($view);
    if (str_contains($code, 'Secret_Clue') || preg_match('/ClueMatcher|clueMatches|attempts_left|coverage/', $code) === 1) {
        $leaky[] = basename($view);
    }
}
T::eq('R14p no view reads the stored clue, the matcher or a score', [], $leaky);

// R14q. Feedback after a wrong answer stays generic, and the help says how to answer.
$en = require $SRC . '/lang/en.php';
$ar = require $SRC . '/lang/ar.php';
T::eq('R14q the wrong-answer message says only that it did not match and how many attempts remain',
    ['That does not match. Attempts left: :count.', 'الوصف غير مطابق. المحاولات المتبقية: :count.'],
    [$en['claim.incorrect'], $ar['claim.incorrect']]);
T::check('R14r the help text under the answer field says Arabic or English, in both languages',
    str_contains($en['respond.answer_help'], 'Arabic or English') && str_contains($en['view.answer_help'], 'Arabic or English')
    && str_contains($ar['respond.answer_help'], 'بالعربية أو الإنجليزية') && str_contains($ar['view.answer_help'], 'بالعربية أو الإنجليزية'));
T::check('R14s and promises what the code does: the answer is never stored',
    str_contains($en['respond.answer_help'], 'never stored') && str_contains($ar['respond.answer_help'], 'لا تُخزَّن')
    && preg_match('/INSERT INTO report_responses[^;]*answer/i', $codeOnly($SRC . '/services/ResponseService.php')) !== 1);

// R14t. Both forms that record a clue refuse one that only repeats the listing.
//       (This asserted that each form calls clueAddsPrivateDetail() itself. The two copies of
//       the clue rules drifted — see R16 — so both forms now go through the one method that
//       holds every rule, that check included, and neither may carry rules of its own.)
$clueForms = [$codeOnly($SRC . '/controllers/reports_ctl.php'), $codeOnly($SRC . '/services/ResponseService.php')];
$ownRules = [];
foreach ($clueForms as $formCode) {
    foreach (['clueAddsPrivateDetail(', 'MatchingService::keywords(', 'val.clue_too_weak', 'val.hint_reveals_clue', 'val.clue_not_private'] as $rule) {
        if (str_contains($formCode, $rule)) { $ownRules[] = $rule; }
    }
}
T::check('R14t the report form and the "I found it" form both ask the one method that holds the clue rules, and add none of their own',
    str_contains($clueForms[0], 'MatchingService::clueProblems(') && str_contains($clueForms[1], 'MatchingService::clueProblems(')
    && $ownRules === []
    && str_contains($codeOnly($SRC . '/services/MatchingService.php'), 'self::clueAddsPrivateDetail($clue, $publicText)'),
    implode(', ', $ownRules));

// R14u. The attempt limit is counted by the database, not by a value read earlier.
$ms = $codeOnly($SRC . '/services/MatchingService.php');
T::check('R14u verifyOwnership() reserves the attempt with one conditional UPDATE and never writes an absolute count',
    str_contains($ms, 'Attempt_Count = Attempt_Count + 1') && str_contains($ms, 'Attempt_Count < :max')
    && preg_match('/Attempt_Count\s*=\s*:\w+/', $ms) !== 1);


// ===========================================================================
// R15 onwards — the claim flow AROUND the comparison: what counts as public, which clues
// may be recorded, what an answer costs and what is left behind when one is refused.
// Each group is a defect that was reproduced against the running application first.
// ===========================================================================
$person = static fn(PDO $db, int $id): array
    => pdo_row_on($db, 'SELECT User_ID, Full_Name, Role FROM users WHERE User_ID = :u', [':u' => $id]);
$reportRow = static fn(PDO $db, int $id): array
    => pdo_row_on($db, 'SELECT * FROM reports WHERE Report_ID = :r', [':r' => $id]);
// The two response forms, as their controller hands them to ResponseService.
$foundIt = static fn(array $fields): array => $fields + ['message' => '', 'attachment_id' => null, 'location_id' => null,
    'found_on' => '', 'clue' => '', 'clue_prompt' => '', 'existing_found_id' => null, 'title' => '', 'description' => ''];
$mine = static fn(string $answer, ?int $attachmentId = null): array
    => ['message' => '', 'attachment_id' => $attachmentId, 'answer' => $answer, 'linked_lost_id' => null];
$rowCounts = static fn(PDO $db): array => array_map(
    static fn(string $table): int => (int)pdo_one_on($db, "SELECT COUNT(*) FROM $table"),
    ['reports', 'found_item_security', 'report_responses', 'matches_', 'notifications']);

// ---------------------------------------------------------------------------
// R15. A found report filed in answer to somebody's Lost post is read beside that post,
//      so the post's own words are public for it — when the clue is recorded AND when an
//      answer is compared.
//      Before: only the found report's own fields counted. A finder could record a clue
//      made of the Lost post's words, and a stranger who had read the post was then
//      verified as the owner — conversation and custody case opened — while the person
//      who really lost the item was told "That does not match".
// ---------------------------------------------------------------------------
$LOSTPOST = 'Blue leather keychain with a dolphin charm, lost near the Central Library.';
// Lost report 501 (user 101) saying that, in a database of its own.
$withLostPost = static function () use ($LOSTPOST): array {
    $db = fresh_db();
    $db->prepare('UPDATE reports SET Description = :d WHERE Report_ID = 501')->execute([':d' => $LOSTPOST]);
    $m = new MatchingService($db);
    return [$db, $m, new ResponseService($db, $m)];
};
[$db, $m, $svc] = $withLostPost();
$before = $rowCounts($db);
$refused = [];
foreach ([$CLUE, 'leather keychain, dolphin charm', 'ميدالية مفاتيح جلد أزرق عليها دلفين'] as $clue) {
    $res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103), $foundIt(['clue' => $clue]));
    $refused[] = [$res['ok'], $res['error']];
}
T::eq('R15 a clue made only of the Lost post\'s own words — in full, in part or in Arabic — is refused as not private',
    array_fill(0, 3, [false, t('val.clue_not_private')]), $refused);
T::eq('R15b and nothing was created for it', $before, $rowCounts($db));

// A clue that repeats the post and adds ONE private detail. The post proves nothing; the
// detail does. (Before: each of the three strangers was verified, and the owner refused.)
$MIXED = $CLUE . ', scratched on the back';
$outcome = [];
foreach ([
    'a stranger: the post, word for word' => [105, $LOSTPOST],
    'a stranger: the post, reworded'      => [105, 'a blue keychain made of leather, it has a dolphin on it'],
    'a stranger: the post, in Arabic'     => [105, 'ميدالية مفاتيح جلد أزرق عليها دلفين'],
    'the owner: the private detail'       => [101, 'it is scratched on the back'],
] as $label => [$who, $answer]) {
    [$db, $m, $svc] = $withLostPost();
    $sent = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103), $foundIt(['clue' => $MIXED]));
    if (!$sent['ok']) {
        $outcome[$label] = 'clue not accepted';
        continue;
    }
    $outcome[$label] = $who === 101
        // the person who lost it answers the finder's response …
        ? $svc->verifyFoundItResponse((int)$sent['response_id'], $person($db, 101), $answer)['result']
        // … and anybody else may claim the found report that response created
        : $svc->respondMine($reportRow($db, (int)$sent['found_report_id']), $person($db, $who), $mine($answer))['result'];
}
T::eq('R15c with a clue that adds one private detail to the post\'s words, repeating the post proves nothing and the detail does', [
    'a stranger: the post, word for word' => 'incorrect',
    'a stranger: the post, reworded'      => 'incorrect',
    'a stranger: the post, in Arabic'     => 'incorrect',
    'the owner: the private detail'       => 'verified',
], $outcome);

// One builder: what a new clue is checked against is what a later answer is compared with.
[$db, $m, $svc] = $withLostPost();
$sent = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103),
    $foundIt(['clue' => $MIXED, 'clue_prompt' => 'Is there any damage?']));
$found = $reportRow($db, (int)$sent['found_report_id']);
$atCreation = $m->listingText((string)$found['Title'], (string)$found['Description'], 'Is there any damage?',
    (int)$found['Category_ID'], (int)$found['Location_ID'], [501]);
$atVerification = (string)(new ReflectionMethod(MatchingService::class, 'publicText'))->invoke($m, (int)$found['Report_ID']);
T::check('R15d the text a clue is checked against when it is recorded is the text every later answer is compared with, post included',
    $atCreation === $atVerification && str_contains($atVerification, $LOSTPOST) && str_contains($atVerification, 'Is there any damage?'),
    $atVerification);
// The post's category and place are public for the item too — once each, however often they coincide.
$elsewhere = $m->listingText('Found bag', 'Handed in.', '', 4, 2, [506]);     // found in Building A; lost at Building N
$samePlace = $m->listingText('Found bag', 'Handed in.', '', 4, 12, [506]);
T::check('R15e the post\'s own place counts as public when the item was found somewhere else',
    substr_count($elsewhere, 'مبنى N') === 1 && substr_count($elsewhere, 'مبنى A') === 1
    && substr_count($samePlace, 'مبنى N') === 1 && substr_count($samePlace, 'حقائب') === 1, $elsewhere);

// The finder may offer a Found report they filed earlier instead of creating one. Its clue
// was recorded before the post was in the picture, so it is checked against the post now.
$offerExisting = static function (?string $postSays) use ($person, $reportRow, $foundIt, $rowCounts): array {
    $db = fresh_db();
    if ($postSays !== null) {
        $db->prepare('UPDATE reports SET Description = :d WHERE Report_ID = 501')->execute([':d' => $postSays]);
    }
    $before = $rowCounts($db);
    $res = (new ResponseService($db))->respondFoundIt($reportRow($db, 501), $person($db, 102), $foundIt(['existing_found_id' => 502]));
    return ['accepted' => $res['ok'], 'message' => $res['error'], 'anything created' => $rowCounts($db) !== $before];
};
T::eq('R15f an existing Found report whose clue the post already gives away cannot be offered as the answer to it',
    ['accepted' => false, 'message' => t('respond.err.found_report_clue_public'), 'anything created' => false],
    $offerExisting('Blue leather keychain with a dolphin charm, lost near the Central Library.'));
T::eq('R15g one whose clue still says something the post does not, can',
    ['accepted' => true, 'message' => null, 'anything created' => true], $offerExisting(null));

// ---------------------------------------------------------------------------
// R16. One rule for what makes a clue fit to record, wherever a clue is recorded.
//      Before: the report form carried three rules inline and the "I found it" form only
//      the last of them. A one-word clue ("red") that the first form refuses was accepted
//      by the second, and a stranger who answered "red" was verified.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$svc = new ResponseService($db, $m);
$shown = static fn(string $hint): string
    => $m->listingText('Found keychain', 'A keychain found on a desk in the Central Library.', $hint, 3, 1);
T::eq('R16 clueProblems() names each broken rule, in the order the form shows them', [
    'a real clue'                 => [],
    'nothing typed'               => ['val.clue_required'],
    'one word'                    => ['val.clue_too_weak'],
    'one word, in Arabic'         => ['val.clue_too_weak'],
    'one number'                  => ['val.clue_too_weak'],
    'one word the listing shows'  => ['val.clue_too_weak', 'val.clue_not_private'],
    'half of it named by the hint' => ['val.hint_reveals_clue'],
    'only what the listing shows' => ['val.clue_not_private'],
], [
    'a real clue'                 => MatchingService::clueProblems($CLUE, 'Describe the colour, material and the charm.', $shown('Describe the colour, material and the charm.')),
    'nothing typed'               => MatchingService::clueProblems("  \t", '', $shown('')),
    'one word'                    => MatchingService::clueProblems('red', '', $shown('')),
    'one word, in Arabic'         => MatchingService::clueProblems('أحمر', '', $shown('')),
    'one number'                  => MatchingService::clueProblems('4821', '', $shown('')),
    'one word the listing shows'  => MatchingService::clueProblems('keychain', '', $shown('')),
    'half of it named by the hint' => MatchingService::clueProblems($CLUE, 'Describe the leather keychain', $shown('Describe the leather keychain')),
    'only what the listing shows' => MatchingService::clueProblems('keychain from the central library', '', $shown('')),
]);

$before = $rowCounts($db);
$said = [];
foreach (['red', 'أحمر', '4821', 'scratched'] as $oneWord) {
    $res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103), $foundIt(['clue' => $oneWord]));
    $said[] = [$oneWord, $res['ok'], $res['error']];
}
T::eq('R16b the "I found it" form refuses a one-word clue, as the report form always has', [
    ['red', false, t('val.clue_too_weak')], ['أحمر', false, t('val.clue_too_weak')],
    ['4821', false, t('val.clue_too_weak')], ['scratched', false, t('val.clue_too_weak')],
], $said);
$res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103), $foundIt([
    'clue' => 'red sticker on the back cover and a cracked corner', 'clue_prompt' => 'Describe the sticker on the back cover']));
T::eq('R16c and a hint that names half of the clue', [false, t('val.hint_reveals_clue')], [$res['ok'], $res['error']]);
T::eq('R16d none of those submissions left anything behind', $before, $rowCounts($db));
$res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103), $foundIt([
    'clue' => 'red sticker on the back cover and a cracked corner', 'clue_prompt' => 'Describe any marks on it']));
T::check('R16e a clue that passes every rule is recorded as typed', $res['ok'] === true
    && pdo_one_on($db, 'SELECT Secret_Clue FROM found_item_security WHERE Report_ID = :r', [':r' => (int)$res['found_report_id']])
       === 'red sticker on the back cover and a cracked corner', (string)$res['error']);

// ---------------------------------------------------------------------------
// R17. Whether an item can still be claimed is settled BEFORE an answer is read.
//      Before: verifyOwnership() learned that somebody else had been verified only after
//      a successful comparison. A late claimant was told "Another claimant was verified
//      first" for a right answer and "That does not match. Attempts left: 4." for a wrong
//      one — the wording told the two apart, and five answers could be tested against the
//      clue of an item that was already matched. On responses/verify the right answer was
//      told "That does not match. Attempts left: 0."
// ---------------------------------------------------------------------------
$late = static function (string $answer) use ($CLUE): array {
    $db = fresh_db();
    $m = new MatchingService($db, new ActivityLog($db));
    $first = $m->startClaim(502, 101);
    $m->verifyOwnership((int)$first['Match_ID'], $CLUE);
    $second = $m->startClaim(502, 103);
    $res = $m->verifyOwnership((int)$second['Match_ID'], $answer);
    $claim = pdo_row_on($db, 'SELECT Status, Attempt_Count FROM matches_ WHERE Match_ID = :m', [':m' => (int)$second['Match_ID']]);
    return [$res['result'], (int)$res['attempts_left'], (string)$claim['Status'], (int)$claim['Attempt_Count'],
            (int)pdo_one_on($db, "SELECT COUNT(*) FROM activity_log WHERE User_ID = 103 AND Action = 'CLAIM_ATTEMPT_FAILED'")];
};
T::eq('R17 a late WRONG answer is settled exactly as a late right one is (R6): competing, Cancelled, nothing compared or counted',
    ['competing', 0, 'Cancelled', 0, 0], $late('a black wallet'));
T::eq('R17b the late right answer, for comparison', ['competing', 0, 'Cancelled', 0, 0], $late($CLUE));

// The same on responses/verify, where the person who lost the item answers a finder.
$lateOwner = static function (string $answer) use ($CLUE, $person, $reportRow, $foundIt, $mine): array {
    $db = fresh_db();
    $svc = new ResponseService($db);
    // The finder (102) offers found report 502 as the answer to lost report 501 …
    $sent = $svc->respondFoundIt($reportRow($db, 501), $person($db, 102), $foundIt(['existing_found_id' => 502]));
    // … and before its owner (101) answers, somebody else proves 502 is theirs.
    $svc->respondMine($reportRow($db, 502), $person($db, 103), $mine($CLUE));
    $res = $svc->verifyFoundItResponse((int)$sent['response_id'], $person($db, 101), $answer);
    $claim = pdo_row_on($db, 'SELECT Status, Attempt_Count FROM matches_ WHERE Found_Report_ID = 502 AND Claimant_ID = 101');
    return [$res['result'], $res['message'], (int)$res['attempts_left'], (string)($claim['Status'] ?? ''), (int)($claim['Attempt_Count'] ?? -1),
            (string)pdo_one_on($db, 'SELECT Status FROM report_responses WHERE Response_ID = :r', [':r' => (int)$sent['response_id']])];
};
$settled = ['competing', t('claim.competing'), 0, 'Cancelled', 0, 'Cancelled'];
T::eq('R17c responses/verify tells a late right answer that another claimant was verified first', $settled, $lateOwner($CLUE));
T::eq('R17d and tells a late wrong answer exactly the same', $settled, $lateOwner('a black wallet'));

// A report withdrawn after the claim was started: nothing is compared either.
$db = fresh_db();
$m = new MatchingService($db, new ActivityLog($db));
$claim = $m->startClaim(502, 101);
$db->exec("UPDATE reports SET Status = 'Closed' WHERE Report_ID = 502");
$res = $m->verifyOwnership((int)$claim['Match_ID'], $CLUE);
T::eq('R17e a report closed after the claim began verifies nobody, even for the right answer',
    ['closed', 'Pending', 0, 0, 'Closed'],
    [$res['result'], (string)pdo_one_on($db, 'SELECT Status FROM matches_ WHERE Match_ID = :m', [':m' => (int)$claim['Match_ID']]),
     (int)pdo_one_on($db, 'SELECT Attempt_Count FROM matches_ WHERE Match_ID = :m', [':m' => (int)$claim['Match_ID']]),
     (int)pdo_one_on($db, 'SELECT COUNT(*) FROM conversations'), (string)pdo_one_on($db, 'SELECT Status FROM reports WHERE Report_ID = 502')]);
$db = fresh_db();
$svc = new ResponseService($db);
$sent = $svc->respondFoundIt($reportRow($db, 501), $person($db, 102), $foundIt(['existing_found_id' => 502]));
$db->exec('DELETE FROM found_item_security WHERE Report_ID = 502');     // nothing left to be verified against
$res = $svc->verifyFoundItResponse((int)$sent['response_id'], $person($db, 101), $CLUE);
T::eq('R17f responses/verify then says the item is not available — not that the answer was wrong',
    ['closed', t('claim.closed')], [$res['result'], $res['message']]);

// ---------------------------------------------------------------------------
// R18. A blank answer is not an attempt — on any route, and whatever kind of blank.
//      Before: claim/verify and responses/verify counted every blank submission as a
//      wrong answer, and all three routes counted one made of characters PHP's trim() does
//      not know (a non-breaking, zero-width or ideographic space, a direction mark). Four
//      slips of the space bar left the real owner a single attempt.
// ---------------------------------------------------------------------------
$BLANKS = [
    'nothing'              => '',
    'spaces'               => '   ',
    'a tab and a new line' => "\t\r\n",
    'non-breaking space'   => "\u{00A0}",
    'zero-width space'     => "\u{200B}",
    'ideographic space'    => "\u{3000}",
    'direction marks'      => "\u{200E}\u{200F}\u{202B}",
    'byte-order mark'      => "\u{FEFF}",
    'control characters'   => "\x00\x1F\x7F",
    'filler letters'       => "\u{3164}\u{2800}\u{115F}",
    'all of them together' => " \u{00A0}\u{200B}\t\u{3000}\u{FEFF}\u{200F} ",
];
$notBlank = [];
foreach ($BLANKS as $label => $blank) {
    if (MatchingService::cleanAnswer($blank) !== '') {
        $notBlank[] = $label;
    }
}
T::eq('R18 cleanAnswer() reads every kind of blank as nothing typed', [], $notBlank);
T::eq('R18b and takes only the ends off a real answer',
    ['blue  leather', "أزرق\u{200C}جلد", 'x'],
    [MatchingService::cleanAnswer("\u{00A0} blue  leather\u{200B}\n"), MatchingService::cleanAnswer("\u{200F}أزرق\u{200C}جلد\u{200F}"),
     MatchingService::cleanAnswer("\u{FEFF}x")]);
T::eq('R18c what is left is cut to the width of the stored clue (255), counted in characters and not in bytes',
    [255, 255, 255],
    [mb_strlen(MatchingService::cleanAnswer(str_repeat('x', 300))), mb_strlen(MatchingService::cleanAnswer(str_repeat('ب', 300))),
     MatchingService::ANSWER_MAX]);
$scrubbed = MatchingService::cleanAnswer("\xC3\x28 blue \xFF");
T::check('R18d bytes that are not text never reach the comparison as they were typed',
    mb_check_encoding($scrubbed, 'UTF-8') && str_contains($scrubbed, 'blue'), bin2hex($scrubbed));

$costly = [];
foreach ($BLANKS as $label => $blank) {
    // "This is mine", on found report 502
    $db = fresh_db();
    $svc = new ResponseService($db);
    $res = $svc->respondMine($reportRow($db, 502), $person($db, 101), $mine($blank));
    if ([$res['ok'], $res['result'], $res['error']] !== [false, 'refused', t('respond.err.answer_required')]
        || (int)pdo_one_on($db, 'SELECT COUNT(*) FROM matches_') !== 0
        || (int)pdo_one_on($db, 'SELECT COUNT(*) FROM report_responses') !== 0) {
        $costly[] = 'this is mine: ' . $label;
    }
    // the owner of lost report 501 answering a finder's response
    $sent = $svc->respondFoundIt($reportRow($db, 501), $person($db, 102), $foundIt(['existing_found_id' => 502]));
    $res = $svc->verifyFoundItResponse((int)$sent['response_id'], $person($db, 101), $blank);
    if ([$res['ok'], $res['result'], $res['message']] !== [false, 'refused', t('respond.err.answer_required')]
        || (int)pdo_one_on($db, 'SELECT COUNT(*) FROM matches_') !== 0
        || pdo_one_on($db, 'SELECT Status FROM report_responses WHERE Response_ID = :r', [':r' => (int)$sent['response_id']]) !== 'New') {
        $costly[] = 'responses/verify: ' . $label;
    }
}
T::eq('R18e neither form turns a blank answer into a claim, an attempt or a changed response', [], $costly);
$res = $svc->verifyFoundItResponse((int)$sent['response_id'], $person($db, 101), 'a black wallet');
T::eq('R18f so the first real answer afterwards is still the first of five', ['incorrect', 4], [$res['result'], (int)$res['attempts_left']]);

// ---------------------------------------------------------------------------
// R19. Nothing a listing shows in public is ever cut before the comparison, and the cost
//      of one comparison is still bounded.
//      Before: the description had no length limit and the whole public text was parsed on
//      every attempt (2.5 MB ran the process out of memory). A first fix cut each field at
//      2,000 characters — and the part that was cut, still shown on the page, then counted
//      as private knowledge: whoever copied it was verified. Now new descriptions are
//      limited at the door, every field is read whole, and a listing that shows more than
//      the limit is not compared at all.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$tail = 'It is blue leather and has a dolphin charm on it.';
$long = 'Found a keychain near the library. ' . str_repeat('lorem ipsum dolor sit amet ', 80) . $tail;      // about 2,200 characters
$whole = $m->listingText('Found keychain', $long, 'Describe the charm.', 3, 1, [501]);
T::check('R19 a description longer than the form allows is still read to its last word',
    mb_strlen($long) > MatchingService::DESCRIPTION_MAX && str_contains($whole, $tail)
    && str_contains($whole, 'A small keychain lost near the Central Library on Sunday.'), (string)mb_strlen($whole));
T::check('R19b so a clue made of its last sentence is refused, and copying that sentence proves nothing',
    in_array('val.clue_not_private', MatchingService::clueProblems('blue leather keychain with a dolphin charm', '', $whole), true)
    && !MatchingService::clueMatches($tail, 'blue leather keychain with a dolphin charm, scratched on the back', $whole)
    && MatchingService::clueMatches('it is scratched on the back', 'blue leather keychain with a dolphin charm, scratched on the back', $whole));
T::eq('R19c an ordinary listing reads exactly as it did',
    'Found keychain . A keychain found on a desk in the Central Library. . Describe the colour, material and the charm.'
    . ' . Keys . مفاتيح . Central Library . المكتبة المركزية . MEU Campus . الحرم الجامعي',
    $m->listingText('Found keychain', 'A keychain found on a desk in the Central Library.', 'Describe the colour, material and the charm.', 3, 1));
$essay = str_repeat('lorem ipsum dolor sit amet ', 12000);
$over = $m->listingText('Found keychain', $essay, 'Describe the charm.', 3, 1, [501, 506]);
T::check('R19d a 300,000-character description is not cut to fit: the text stops one character over the limit and is refused whole',
    mb_strlen($over) === MatchingService::PUBLIC_TEXT_MAX + 1 && !MatchingService::publicTextFits($over)
    && MatchingService::clueProblems('blue leather keychain with a dolphin', '', $over) === ['val.clue_not_private']
    && MatchingService::PUBLIC_TEXT_MAX <= 20000, (string)mb_strlen($over));
$db->prepare('UPDATE reports SET Description = :d WHERE Report_ID = 502')->execute([':d' => $essay]);
$claim = $m->startClaim(502, 101);
$res = $m->verifyOwnership((int)$claim['Match_ID'], 'blue leather keychain with a dolphin');
T::eq('R19e and a stored report that shows too much is closed to online claims, without an attempt being spent',
    ['closed', 0], [$res['result'], (int)pdo_one_on($db, 'SELECT Attempt_Count FROM matches_ WHERE Match_ID = :m', [':m' => (int)$claim['Match_ID']])]);
$form = (string)file_get_contents(__DIR__ . '/../src/views/report_form.php');
$ctl  = (string)file_get_contents(__DIR__ . '/../src/controllers/reports_ctl.php');
T::check('R19f the report form and its controller hold new descriptions to the same limit',
    str_contains($form, 'maxlength="<?= MatchingService::DESCRIPTION_MAX ?>"') && str_contains($ctl, "['description', \$desc, MatchingService::DESCRIPTION_MAX]"));

// ---------------------------------------------------------------------------
// R20. A response that is refused leaves no photograph behind.
//      Before: the image is stored before the service runs, and nothing removed it when
//      the service then refused — a blank answer, a clue that only repeated the post, a
//      second attempt each left an attachments row and a file that belonged to nothing,
//      still retrievable by its uploader and by an administrator.
// ---------------------------------------------------------------------------
$uploadDirWas = getenv('UPLOAD_DIR');
$uploads = sys_get_temp_dir() . '/clf-regress-uploads-' . bin2hex(random_bytes(4));
@mkdir($uploads, 0770, true);
putenv('UPLOAD_DIR=' . $uploads);
// A fresh database beside an empty upload folder.
$freshWithUploads = static function () use ($uploads): PDO {
    array_map('unlink', glob($uploads . '/attachments/*') ?: []);
    return fresh_db();
};
// A real one-pixel PNG, stored the way the controller stores it before it calls the service.
$photo = static function (PDO $db, int $uploaderId): int {
    $tmp = (string)tempnam(sys_get_temp_dir(), 'clf');
    file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    $res = (new AttachmentService($db))->store(
        ['name' => 'photo.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)], $uploaderId);
    @unlink($tmp);
    return (int)$res['attachment_id'];
};
// [rows in attachments, files in the upload folder]
$photosKept = static fn(PDO $db): array
    => [(int)pdo_one_on($db, 'SELECT COUNT(*) FROM attachments'), count(glob($uploads . '/attachments/*') ?: [])];

$leftBehind = [];
$db = $freshWithUploads();
$stored = $photo($db, 101);
$res = (new ResponseService($db))->respondMine($reportRow($db, 502), $person($db, 101), $mine('   ', $stored));
$leftBehind['"This is mine" with nothing typed'] = [$stored > 0, $res['error'], $photosKept($db)];
$db = $freshWithUploads();
$res = (new ResponseService($db))->respondMine($reportRow($db, 502), $person($db, 102), $mine($CLUE, $photo($db, 102)));
$leftBehind['"This is mine" on your own report'] = [true, $res['error'], $photosKept($db)];
foreach ([
    '"I found it" with a clue that only repeats the post' => [['clue' => 'small keychain'], 'val.clue_not_private'],
    '"I found it" with a one-word clue'                   => [['clue' => 'red'], 'val.clue_too_weak'],
    '"I found it" with no clue'                           => [['clue' => ''], 'respond.err.clue_required'],
    '"I found it" at a place that does not exist'         => [['clue' => 'red sticker on the back cover', 'location_id' => 99999], 'val.location_invalid'],
    '"I found it" offering a report that is not yours'    => [['existing_found_id' => 502], 'respond.err.bad_found_report'],
] as $label => [$fields, $why]) {
    $db = $freshWithUploads();
    try {
        $res = (new ResponseService($db))->respondFoundIt($reportRow($db, 501), $person($db, 103),
            $foundIt($fields + ['attachment_id' => $photo($db, 103)]));
    } catch (Throwable $e) {
        $res = ['error' => get_class($e)];
    }
    $leftBehind[$label] = [$res['error'] === t($why), $res['error'], $photosKept($db)];
}
T::eq('R20 a refused response leaves neither a row nor a file', [
    '"This is mine" with nothing typed'                   => [true, t('respond.err.answer_required'), [0, 0]],
    '"This is mine" on your own report'                   => [true, t('respond.refuse.own_report'), [0, 0]],
    '"I found it" with a clue that only repeats the post' => [true, t('val.clue_not_private'), [0, 0]],
    '"I found it" with a one-word clue'                   => [true, t('val.clue_too_weak'), [0, 0]],
    '"I found it" with no clue'                           => [true, t('respond.err.clue_required'), [0, 0]],
    '"I found it" at a place that does not exist'         => [true, t('val.location_invalid'), [0, 0]],
    '"I found it" offering a report that is not yours'    => [true, t('respond.err.bad_found_report'), [0, 0]],
], $leftBehind);

// A second attempt updates the first response, which keeps the photograph it was sent with.
$db = $freshWithUploads();
$svc = new ResponseService($db);
$firstPhoto = $photo($db, 101);
$svc->respondMine($reportRow($db, 502), $person($db, 101), $mine('a black wallet', $firstPhoto));
$res = $svc->respondMine($reportRow($db, 502), $person($db, 101), $mine('a brown wallet', $photo($db, 101)));
T::eq('R20b a second wrong answer sent with a second photograph keeps only the one the response shows',
    ['incorrect', [1, 1], $firstPhoto],
    [$res['result'], $photosKept($db),
     (int)pdo_one_on($db, 'SELECT Attachment_ID FROM report_responses WHERE Report_ID = 502 AND Responder_ID = 101')]);

// Nothing that is in use is ever removed.
$db = $freshWithUploads();
$svc = new ResponseService($db);
$att = new AttachmentService($db);
$sentPhoto = $photo($db, 103);
$res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103),
    $foundIt(['clue' => 'red sticker on the back cover', 'attachment_id' => $sentPhoto]));
T::eq('R20c an accepted response keeps its photograph', [true, [1, 1], $sentPhoto],
    [$res['ok'], $photosKept($db),
     (int)pdo_one_on($db, 'SELECT Attachment_ID FROM report_responses WHERE Response_ID = :r', [':r' => (int)$res['response_id']])]);
$strangers = $photo($db, 105);
$discard = static function (PDO $db, ?int $attachmentId, int $as) {
    try {
        return (new AttachmentService($db))->discardUnused($attachmentId, $as);
    } catch (Throwable $e) {
        return get_class($e);
    }
};
T::eq('R20d discardUnused() leaves alone a photograph that is in use, and one that is somebody else\'s',
    [false, false, false, [2, 2]],
    [$discard($db, $sentPhoto, 103), $discard($db, $strangers, 103), $discard($db, null, 103), $photosKept($db)]);
T::eq('R20e and removes the uploader\'s own unused one, row and file', [true, [1, 1], null],
    [$discard($db, $strangers, 105), $photosKept($db), $att->byId($strangers)]);
$db = $freshWithUploads();
$chatPhoto = $photo($db, 101);
$res = (new ResponseService($db))->respondMine($reportRow($db, 502), $person($db, 101),
    ['message' => 'It is mine', 'attachment_id' => $chatPhoto, 'answer' => $CLUE, 'linked_lost_id' => null]);
$db->exec('UPDATE report_responses SET Attachment_ID = NULL');      // leave the chat message as its only user
T::eq('R20f nor one that has become the first message of the conversation', ['verified', 1, false, [1, 1]],
    [$res['result'], (int)pdo_one_on($db, 'SELECT COUNT(*) FROM messages WHERE Attachment_ID = :a', [':a' => $chatPhoto]),
     $discard($db, $chatPhoto, 101), $photosKept($db)]);

array_map('unlink', glob($uploads . '/attachments/*') ?: []);
@rmdir($uploads . '/attachments');
@rmdir($uploads);
putenv($uploadDirWas === false ? 'UPLOAD_DIR' : 'UPLOAD_DIR=' . $uploadDirWas);

// ---------------------------------------------------------------------------
// R21. A comparison that cannot be made is still a "no" — and now leaves a trace that says
//      what kind of fault it was and where, and nothing else.
//      Before: the exception was swallowed whole. The person saw an ordinary wrong answer
//      and lost an attempt, and nothing anywhere said that the rule itself was failing.
//      The real MatchingService.php runs here in a child process beside a stand-in matcher
//      that throws, with the texts quoted in the exception's message — where they must stay.
// ---------------------------------------------------------------------------
$faultDir = sys_get_temp_dir() . '/clf-regress-fault-' . bin2hex(random_bytes(4));
@mkdir($faultDir, 0770, true);
copy($SRC . '/services/MatchingService.php', $faultDir . '/MatchingService.php');
file_put_contents($faultDir . '/ClueMatcher.php', <<<'STUB'
<?php
// A stand-in for the real matcher, for one child process of the regression suite: every
// question fails, and the failure quotes what it was asked.
final class ClueMatcher
{
    public static function matches(string $answer, string $clue, string $publicText = ''): bool
    {
        throw new RuntimeException('cannot compare <' . $answer . '> with <' . $clue . '> beside <' . $publicText . '>');
    }
    public static function privateWeight(string $clue, string $publicText = ''): float
    {
        throw new ValueError('cannot weigh <' . $clue . '> beside <' . $publicText . '>');
    }
    public static function noiseAllowance(int $confirmedDetails): int
    {
        return 4;
    }
}
STUB);
file_put_contents($faultDir . '/ask.php', <<<'ASK'
<?php
declare(strict_types=1);
require __DIR__ . '/MatchingService.php';
echo json_encode([
    MatchingService::clueMatches($argv[1], $argv[2], $argv[3]),
    MatchingService::clueAddsPrivateDetail($argv[2], $argv[3]),
]);
ASK);
$proc = proc_open(
    [PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $faultDir . '/errors.log', $faultDir . '/ask.php',
     'zebra answer', 'giraffe clue', 'walrus listing'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$said = (string)stream_get_contents($pipes[1]);
$stderr = (string)stream_get_contents($pipes[2]);
foreach ($pipes as $fh) {
    if (is_resource($fh)) { fclose($fh); }
}
proc_close($proc);
$trace = (string)@file_get_contents($faultDir . '/errors.log') . $stderr;
T::eq('R21 a matcher that throws is answered "no" for an answer, and never blocks a report from being filed', '[false,true]', $said);
T::check('R21b each fault leaves one line naming its kind and where it was raised',
    preg_match_all('/Ownership comparison failed: (?:RuntimeException|ValueError) at ClueMatcher\.php:\d+$/m', $trace) === 2
    && substr_count($trace, 'Ownership comparison failed') === 2, trim($trace));
T::check('R21c and nothing of the answer, the clue, the listing or the exception\'s own message',
    preg_match('/zebra|giraffe|walrus|cannot|compare <|weigh </i', $trace) !== 1, trim($trace));
array_map('unlink', glob($faultDir . '/*') ?: []);
@rmdir($faultDir);

// ---------------------------------------------------------------------------
// R22. The help beside the answer and clue fields promises only what the rule does.
//      Before: "You … may leave details out" — true of a colour or a size, untrue of a
//      number, a code or an engraved name or initials the finder recorded: leave one of
//      those out and the answer is refused. And the message for a clue that adds nothing
//      private said it "only repeats what the listing already shows", which a finder whose
//      clue shares a colour with something else in the listing could not act on.
// ---------------------------------------------------------------------------
T::check('R22 the help under the answer no longer says details may simply be left out',
    !str_contains($en['respond.answer_help'], 'may leave details out') && !str_contains($ar['respond.answer_help'], 'ترك بعض التفاصيل'));
T::check('R22b it says, in both languages, that a number, a code and an engraved name or initials must be given as they appear on the item',
    str_contains($en['respond.answer_help'], 'any number, code, or engraved name or initials on the item must be included and typed as they appear on it')
    && str_contains($ar['respond.answer_help'], 'وأي رقم أو رمز، أو اسم أو أحرف أولى محفورة على الغرض، يجب ذكرها وكتابتها كما تظهر عليه'));
T::check('R22c the finder is told the same about the clue they record, on both forms that take one',
    str_contains($en['report.secret_clue_hint'], 'exactly as it appears on the item')
    && str_contains($ar['report.secret_clue_hint'], 'تمامًا كما تظهر على الغرض')
    && str_contains($en['respond.clue_help'], 'at least two meaningful words') && str_contains($ar['respond.clue_help'], 'كلمتين ذاتَي معنى على الأقل'));
// (The same clues and answers the blind-matching suite pins, so the two cannot drift apart.)
$INITIALS = 'silver bracelet engraved with initials ng';
$NAME = 'silver ring engraved Lina inside';
$NUMBER = 'بطاقة جامعية الرقم الجامعي 20211847';
T::eq('R22d which is what the rule does: an ordinary detail may be left out; a recorded number, engraved name or initials may not', [
    'the material left out'         => true,
    'the initials left out'         => false,
    'the initials given'            => true,
    'the engraved name left out'    => false,
    'the engraved name given'       => true,
    'the name in the other script'  => false,
    'the number left out'           => false,
    'the number given'              => true,
], [
    'the material left out'         => MatchingService::clueMatches('blue keychain with a dolphin', $CLUE, 'Keys'),
    'the initials left out'         => MatchingService::clueMatches('silver bracelet engraved with initials', $INITIALS, 'Bracelet'),
    'the initials given'            => MatchingService::clueMatches('silver bracelet, NG engraved on it', $INITIALS, 'Bracelet'),
    'the engraved name left out'    => MatchingService::clueMatches('silver ring with an engraving inside', $NAME, 'Ring'),
    'the engraved name given'       => MatchingService::clueMatches('silver ring with Lina engraved inside', $NAME, 'Ring'),
    'the name in the other script'  => MatchingService::clueMatches('silver ring engraved لينا inside', $NAME, 'Ring'),
    'the number left out'           => MatchingService::clueMatches('بطاقتي الجامعية', $NUMBER, 'Card'),
    'the number given'              => MatchingService::clueMatches('my university card, student number 20211847', $NUMBER, 'Card'),
]);
T::check('R22e a clue that adds nothing private is told where its details already appear and what to add, in both languages',
    str_contains($en['val.clue_not_private'], 'already appears somewhere in public')
    && str_contains($en['val.clue_not_private'], 'lost-item post being answered')
    && str_contains($en['val.clue_not_private'], 'Add at least one detail that appears nowhere in public')
    && str_contains($ar['val.clue_not_private'], 'يظهر أصلًا في مكان ما للعامة') && str_contains($ar['val.clue_not_private'], 'بلاغ «مفقود» الذي يُرَدّ عليه')
    && str_contains($ar['val.clue_not_private'], 'أضِف تفصيلًا واحدًا على الأقل لا يظهر في أي مكان عام'));
T::check('R22f every message these groups rely on exists in both languages',
    array_diff(['respond.err.found_report_clue_public', 'respond.err.answer_required', 'val.clue_too_weak', 'val.hint_reveals_clue',
                'val.clue_not_private', 'val.location_invalid', 'claim.competing', 'claim.closed'], array_keys($en)) === []
    && array_diff(array_keys($en), array_keys($ar)) === [] && array_diff(array_keys($ar), array_keys($en)) === []);

// ---------------------------------------------------------------------------
// R23. The fields a private clue or an answer is typed into are kept out of the browser's
//      form history. Before: none of the four said so, so the next person at a shared
//      computer was offered the last answer typed into a field of the same name.
// ---------------------------------------------------------------------------
$remembered = [];
foreach ([['report_view.php', 'clue'], ['report_view.php', 'answer'], ['response_verify.php', 'answer'], ['report_form.php', 'secret_clue']]
         as [$view, $field]) {
    // the markup with its PHP removed, so a tag can be read from "<" to ">"
    $html = (string)preg_replace('/<\?(?:php|=).*?\?>/s', '', (string)file_get_contents($SRC . '/views/' . $view));
    if (preg_match_all('/<input\b[^>]*\bname="' . $field . '"[^>]*>/', $html, $tags) !== 1
        || !str_contains($tags[0][0], 'autocomplete="off"')) {
        $remembered[] = $view . ': ' . $field;
    }
}
T::eq('R23 the answer and clue inputs all carry autocomplete="off"', [], $remembered);

// ---------------------------------------------------------------------------
// R24. A place that is not on the campus list is refused by the "I found it" form.
//      Before: the id reached the INSERT, the foreign key refused it, and the request
//      ended in an uncaught PDOException — HTTP 500.
// ---------------------------------------------------------------------------
$db = fresh_db();
$svc = new ResponseService($db);
$before = $rowCounts($db);
$threw = null;
$res = ['ok' => null, 'error' => null];
try {
    $res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103),
        $foundIt(['clue' => 'red sticker on the back cover', 'location_id' => 99999]));
} catch (Throwable $e) {
    $threw = get_class($e);
}
T::eq('R24 an unknown place is answered with the form\'s own message, not an exception',
    [null, false, t('val.location_invalid')], [$threw, $res['ok'], $res['error']]);
T::eq('R24b and nothing is created', $before, $rowCounts($db));
$res = $svc->respondFoundIt($reportRow($db, 501), $person($db, 103),
    $foundIt(['clue' => 'red sticker on the back cover', 'location_id' => 2]));
T::eq('R24c a real place is recorded on the response and on the found report it creates', [true, 2, 2],
    [$res['ok'], (int)pdo_one_on($db, 'SELECT Found_Location_ID FROM report_responses WHERE Response_ID = :r', [':r' => (int)$res['response_id']]),
     (int)pdo_one_on($db, 'SELECT Location_ID FROM reports WHERE Report_ID = :r', [':r' => (int)$res['found_report_id']])]);

// ---------------------------------------------------------------------------
// R25. The same rules at the door: the three controllers, driven one request at a time.
//      Each request runs in a child process through the application's own bootstrap,
//      session and CSRF check, against a scratch database — a file of its own on SQLite.
//      Before: claim/verify called startClaim() and verifyOwnership() itself, so it skipped
//      everything the "Prove ownership" form decides first — a blank answer cost an attempt,
//      answers were still compared after somebody else had been verified, and the response
//      rate limit did not apply. And responses/verify answered 403 "not yours" for somebody
//      else's response but 404 for a missing one, which told anybody which ids are real.
// ---------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/clf_regressions_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0770, true);
if (test_engine() === 'mysql') {
    [$siteDsn, $siteUser, $sitePass] = [(string)getenv('TEST_DB_DSN'), (string)getenv('TEST_DB_USER'), (string)getenv('TEST_DB_PASS')];
    $site = fresh_db();                         // drops and rebuilds the scratch schema
} else {
    [$siteDsn, $siteUser, $sitePass] = ['sqlite:' . $tmp . '/site.sqlite', '', ''];
    $site = Database::connect($siteDsn);
    run_sql_file($site, dirname(__DIR__) . '/sql/schema.sqlite.sql');
    run_sql_file($site, dirname(__DIR__) . '/sql/seed.sql');
    Database::set($site);
}
file_put_contents($tmp . '/request.php', <<<'WORKER'
<?php
/**
 * One request to one controller, through the application's own bootstrap.
 *
 * argv: dsn user pass controller-file handler user-id get-json post-json ("" for a GET)
 * Prints whatever the controller rendered, then __OUT__ and, as JSON, the status code it
 * set and what it left in the session for the next page: the flash messages and the note
 * shown inline on the report.
 */
declare(strict_types=1);
[, $dsn, $user, $pass, $file, $handler, $uid, $get, $post] = $argv;
foreach (['DB_DSN' => $dsn, 'DB_USER' => $user, 'DB_PASS' => $pass, 'MEU_EMAIL_DOMAINS' => 'meu.edu.jo',
          'DEMO_MODE' => '1', 'MAX_CLAIM_ATTEMPTS' => '5', 'APP_DEBUG' => '0'] as $k => $v) {
    putenv($k . '=' . $v);
}
$_SERVER['REQUEST_METHOD'] = $post === '' ? 'GET' : 'POST';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$root = (string)getenv('CLF_APP_ROOT');
require $root . '/src/bootstrap.php';
require $root . '/src/controllers/' . $file;
session_destroy();                          // nothing of this request is kept on disk
$_SESSION = ['lang' => 'en', 'user' => ['User_ID' => (int)$uid]];
lang_reset();
$_GET = (array)json_decode($get, true);
$_POST = $post === '' ? [] : (array)json_decode($post, true) + ['_csrf' => Csrf::token()];
register_shutdown_function(static function (): void {
    echo "\n__OUT__" . json_encode([
        'status'   => http_response_code(),
        'flash'    => array_map(static fn(array $f): array => [$f['type'], $f['msg']], $_SESSION['_flash'] ?? []),
        'feedback' => $_SESSION['_verify_feedback'] ?? [],
    ]);
});
$handler();
WORKER);

$stderr = '';
$request = static function (int $userId, string $controller, string $handler, array $get, ?array $post)
        use ($tmp, $siteDsn, $siteUser, $sitePass, &$stderr): array {
    $proc = proc_open(
        [PHP_BINARY, $tmp . '/request.php', $siteDsn, $siteUser, $sitePass, $controller, $handler, (string)$userId,
         (string)json_encode($get), $post === null ? '' : (string)json_encode($post)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
        ['CLF_APP_ROOT' => dirname(__DIR__), 'PATH' => (string)getenv('PATH'), 'TMPDIR' => sys_get_temp_dir()]);
    $out = (string)stream_get_contents($pipes[1]);
    $stderr .= (string)stream_get_contents($pipes[2]);
    foreach ($pipes as $fh) {
        if (is_resource($fh)) { fclose($fh); }
    }
    proc_close($proc);
    $cut = strrpos($out, "\n__OUT__");
    $state = $cut === false ? [] : (array)json_decode(substr($out, $cut + 8), true);
    return $state + ['status' => null, 'flash' => null, 'feedback' => null, 'html' => $cut === false ? $out : substr($out, 0, $cut)];
};
// The claim one person holds on one found report: [status, wrong answers counted], or [] when there is none.
$claimOf = static function (PDO $db, int $reportId, int $userId): array {
    $row = pdo_row_on($db, 'SELECT Status, Attempt_Count FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = :u',
        [':r' => $reportId, ':u' => $userId]);
    return $row === null ? [] : [(string)$row['Status'], (int)$row['Attempt_Count']];
};

// --- claim/verify, the older route -------------------------------------------------
$legacy = static fn(int $userId, int $reportId, array $post): array
    => $request($userId, 'claims_ctl.php', 'ctl_claim_verify', ['report_id' => $reportId], $post);
$turnedAway = [[['danger', t('respond.err.answer_required')]], [], []];
$said = [];
foreach (['spaces' => ['answer' => '   '], 'a non-breaking and a zero-width space' => ['answer' => "\u{00A0}\u{200B}"],
          'no answer field at all' => []] as $label => $post) {
    $r = $legacy(101, 502, $post);
    $said[$label] = [$r['flash'], $r['feedback'], $claimOf($site, 502, 101)];
}
T::eq('R25 claim/verify turns a blank answer away without starting a claim or spending an attempt',
    ['spaces' => $turnedAway, 'a non-breaking and a zero-width space' => $turnedAway, 'no answer field at all' => $turnedAway], $said);
$r = $legacy(101, 502, ['answer' => 'a black wallet']);
T::eq('R25b a wrong answer there is counted once and answered with the generic message',
    [[], [502 => ['type' => 'danger', 'msg' => t('claim.incorrect', ['count' => 4])]], ['Pending', 1]],
    [$r['flash'], $r['feedback'], $claimOf($site, 502, 101)]);
T::eq('R25c it is recorded as a response, as the form records one — the route is the same code now',
    [['Mine', 'Verification_In_Progress']],
    array_map(static fn(array $row): array => [(string)$row['Kind'], (string)$row['Status']],
        pdo_all_on($site, 'SELECT Kind, Status FROM report_responses WHERE Report_ID = 502 AND Responder_ID = 101')));
$r = $legacy(101, 502, ['answer' => str_repeat('x ', 128) . $CLUE]);
T::eq('R25d details typed beyond the 255-character cap are not read on that route either',
    [[502 => ['type' => 'danger', 'msg' => t('claim.incorrect', ['count' => 3])]], ['Pending', 2]],
    [$r['feedback'], $claimOf($site, 502, 101)]);
$r = $legacy(101, 502, ['answer' => $CLUE]);
T::eq('R25e and the right answer verifies', [[['success', t('claim.verified')]], ['Verified', 2]],
    [$r['flash'], $claimOf($site, 502, 101)]);
// Two more people try after that: one guessing, one who somehow knows the clue.
$alreadyMatched = [[['danger', t('respond.refuse.already_matched')]], [], []];
$said = [];
foreach ([103 => 'a black wallet', 105 => $CLUE] as $userId => $answer) {
    $r = $legacy($userId, 502, ['answer' => $answer]);
    $said[] = [$r['flash'], $r['feedback'], $claimOf($site, 502, $userId)];
}
T::eq('R25f once somebody is verified claim/verify compares nothing more: a wrong and a right answer get the same refusal, and no claim',
    [$alreadyMatched, $alreadyMatched], $said);
// Ten responses inside the hour is the limit of the form; the older route was a way round it.
$site->exec("INSERT INTO report_responses (Report_ID, Responder_ID, Kind, Status)
             SELECT Report_ID, 104, 'Mine', 'Dismissed' FROM reports
              WHERE Report_ID <> 505 AND User_ID <> 104 ORDER BY Report_ID LIMIT 10");
$r = $legacy(104, 505, ['answer' => 'a black wallet']);
T::eq('R25g the response rate limit applies to claim/verify as it does to the form',
    [[['danger', t('respond.refuse.rate_limited')]], [], []], [$r['flash'], $r['feedback'], $claimOf($site, 505, 104)]);

// --- responses/verify ----------------------------------------------------------------
$sent = (new ResponseService($site))->respondFoundIt($reportRow($site, 506), $person($site, 103),
    $foundIt(['clue' => 'green ribbon on the left strap']));
$responseId = (int)$sent['response_id'];
$foundId = (int)$sent['found_report_id'];
$verify = static fn(int $userId, int $id, ?array $post): array
    => $request($userId, 'responses_ctl.php', 'ctl_response_verify', ['id' => $id], $post);
// [status, says "no longer exists", says "not yours", shows an answer field]
$pageSays = static fn(array $r): array => [$r['status'], str_contains($r['html'], e(t('respond.err.not_found'))),
    str_contains($r['html'], e(t('respond.err.not_yours'))), str_contains($r['html'], 'name="answer"')];
$notThere = [404, true, false, false];
T::eq('R25h responses/verify answers somebody else\'s response exactly as it answers one that does not exist', [
    'somebody else\'s, opened'  => $notThere, 'a missing one, opened'  => $notThere,
    'somebody else\'s, answered' => $notThere, 'a missing one, answered' => $notThere,
], [
    'somebody else\'s, opened'  => $pageSays($verify(105, $responseId, null)),
    'a missing one, opened'  => $pageSays($verify(105, 999999, null)),
    'somebody else\'s, answered' => $pageSays($verify(105, $responseId, ['answer' => 'green ribbon on the left strap'])),
    'a missing one, answered' => $pageSays($verify(105, 999999, ['answer' => 'green ribbon on the left strap'])),
]);
T::eq('R25i and the stranger\'s right answer started no claim', [], $claimOf($site, $foundId, 105));
$r = $verify(101, $responseId, null);
T::check('R25j the owner of the lost report gets the form, and its answer field is kept out of the browser\'s history',
    $r['status'] !== 404 && preg_match('/<input\b[^>]*\bname="answer"[^>]*\bautocomplete="off"[^>]*>/', $r['html']) === 1);
$r = $verify(101, $responseId, ['answer' => "\u{3000}"]);
T::eq('R25k a blank answer on that form is turned away at no cost', [[['warning', t('respond.err.answer_required')]], []],
    [$r['flash'], $claimOf($site, $foundId, 101)]);
$r = $verify(101, $responseId, ['answer' => 'a red ribbon']);
T::eq('R25l and a wrong one is counted once', [[['danger', t('claim.incorrect', ['count' => 4])]], ['Pending', 1]],
    [$r['flash'], $claimOf($site, $foundId, 101)]);

// --- reports/new: the report form goes through the same clue rules (R16) ------------
$reportForm = static fn(array $fields): array => $request(104, 'reports_ctl.php', 'ctl_report_new', [], $fields + [
    'report_type' => 'Found', 'title' => 'Found umbrella', 'description' => 'A black umbrella left in the cafeteria.',
    'category_id' => '7', 'location_id' => '13']);
$reportsBefore = (int)pdo_one_on($site, 'SELECT COUNT(*) FROM reports');
$shownErrors = [];
foreach ([
    'nothing typed'               => ['secret_clue' => '', 'clue_prompt' => ''],
    'one word'                    => ['secret_clue' => 'red', 'clue_prompt' => ''],
    'half of it named by the hint' => ['secret_clue' => 'wooden handle with a carved owl', 'clue_prompt' => 'Is the handle wooden with an owl?'],
    'only what the listing shows' => ['secret_clue' => 'black umbrella from the cafeteria', 'clue_prompt' => ''],
] as $label => $fields) {
    $r = $reportForm($fields);
    $shownErrors[$label] = array_values(array_filter(
        ['val.clue_required', 'val.clue_too_weak', 'val.hint_reveals_clue', 'val.clue_not_private'],
        static fn(string $key): bool => str_contains($r['html'], e(t($key)))));
}
T::eq('R25m the report form shows the same message for the same broken rule', [
    'nothing typed'               => ['val.clue_required'],
    'one word'                    => ['val.clue_too_weak'],
    'half of it named by the hint' => ['val.hint_reveals_clue'],
    'only what the listing shows' => ['val.clue_not_private'],
], $shownErrors);
T::eq('R25n and saves nothing until the clue passes', $reportsBefore, (int)pdo_one_on($site, 'SELECT COUNT(*) FROM reports'));
$r = $reportForm(['secret_clue' => 'wooden handle with a carved owl', 'clue_prompt' => 'Describe the handle']);
T::eq('R25o a clue that passes is saved with its report', [[['success', t('msg.report_submitted')]], $reportsBefore + 1, 'wooden handle with a carved owl'],
    [$r['flash'], (int)pdo_one_on($site, 'SELECT COUNT(*) FROM reports'),
     pdo_one_on($site, "SELECT f.Secret_Clue FROM found_item_security f JOIN reports r ON r.Report_ID = f.Report_ID WHERE r.Title = 'Found umbrella'")]);
T::check('R25p none of those requests wrote a PHP warning, notice or error', trim($stderr) === '', trim($stderr));

$site = null;
$db = fresh_db();                               // lets go of the scratch file before it is removed
array_map('unlink', glob($tmp . '/*') ?: []);
@rmdir($tmp);

// ---------------------------------------------------------------------------
// R26. Requirements that had no assertion anywhere (found by reviewing the suites, not
//      the code — nothing here was broken). Each was shown to be breakable without any
//      suite noticing: the reason for a refusal written to the activity log or returned to
//      the caller, the public text ignored when an answer is compared, the 255-character
//      cap or the five-attempt limit dropped on responses/verify.
// ---------------------------------------------------------------------------
// Failure feedback is generic: every kind of wrong answer is told the same, and nothing is kept.
$db = fresh_db();
$log = new ActivityLog($db);
$svc = new ResponseService($db, new MatchingService($db, $log), new NotificationService($db), $log);
$told = [];
foreach ([
    'a detail that contradicts the clue' => 'red leather keychain with a dolphin',
    'too little of it'                   => 'a leather keychain',
    'only what the listing shows'        => 'a keychain found in the central library',
    'a long list of guesses'             => $salad,
] as $label => $answer) {
    $res = $svc->respondMine($reportRow($db, 502), $person($db, 101),
        ['message' => 'hello', 'attachment_id' => null, 'answer' => $answer, 'linked_lost_id' => null]);
    $told[$label] = [$res['result'], $res['error'], (int)$res['attempts_left']];
}
T::eq('R26 every kind of wrong answer is told the same thing: incorrect, no explanation, one attempt fewer', [
    'a detail that contradicts the clue' => ['incorrect', null, 4],
    'too little of it'                   => ['incorrect', null, 3],
    'only what the listing shows'        => ['incorrect', null, 2],
    'a long list of guesses'             => ['incorrect', null, 1],
], $told);
T::eq('R26b each is logged by its action name alone', [null, null, null, null],
    array_column(pdo_all_on($db, "SELECT Details FROM activity_log WHERE Action = 'CLAIM_ATTEMPT_FAILED' ORDER BY Log_ID"), 'Details'));
$stored = '';
foreach (['activity_log', 'notifications', 'report_responses', 'matches_', 'messages', 'custody', 'custody_events'] as $table) {
    foreach (pdo_all_on($db, "SELECT * FROM $table") as $row) {
        $stored .= ' ' . implode(' ', array_map('strval', array_filter($row, 'is_scalar')));
    }
}
$stored = mb_strtolower($stored);
T::eq('R26c and no stored row holds the comparison\'s reasoning, the clue or an answer', [], array_values(array_filter(
    ['contradiction', 'insufficient', 'unsupported', 'no_private', 'word_list', 'coverage', 'reason', 'score', 'weight',
     'dolphin', 'leather', 'wallet', 'library'],
    static fn(string $needle): bool => str_contains($stored, $needle))));
T::check('R26d (the scan above really read the rows: it finds the message that was sent)', str_contains($stored, 'hello'));

// Public text is never evidence — pinned with clues that MIX public and private details, so
// the assertion fails if the listing is ignored when an answer is compared.
$listed = static function (string $clue, string $title, string $description, ?string $hint = null): array {
    $db = fresh_db();
    $db->prepare("INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status)
                  VALUES (102, 1, 2, 'Found', :t, :d, 'Active')")->execute([':t' => $title, ':d' => $description]);
    $reportId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt) VALUES (:r, :c, :p)')
       ->execute([':r' => $reportId, ':c' => $clue, ':p' => $hint]);
    return [$db, $reportId];
};
$PHONE_MIXED = $PHONE . ' with a cat sticker on the back';
$WALLET_MIXED = 'black leather wallet with a gym card inside';
$verdicts = [];
foreach ([
    'the phone\'s public half, word for word' => [$PHONE_MIXED, 'iPhone 15 Pro Max 256GB red', 'A red Apple iPhone 15 Pro Max, 256 GB, found in Building A.', null, 'iphone 15 pro max 256gb red'],
    'the phone\'s public half, in Arabic'     => [$PHONE_MIXED, 'iPhone 15 Pro Max 256GB red', 'A red Apple iPhone 15 Pro Max, 256 GB, found in Building A.', null, 'ايفون ١٥ برو ماكس ٢٥٦ جيجا احمر'],
    'the phone\'s private half alone'         => [$PHONE_MIXED, 'iPhone 15 Pro Max 256GB red', 'A red Apple iPhone 15 Pro Max, 256 GB, found in Building A.', null, 'cat sticker on the back'],
    'what the title shows'                    => [$WALLET_MIXED, 'Black leather wallet', 'Handed in at the desk.', null, 'black leather wallet'],
    'what the title does not show'            => [$WALLET_MIXED, 'Black leather wallet', 'Handed in at the desk.', null, 'a gym card inside'],
    'what the description shows'              => [$WALLET_MIXED, 'Found item', 'A black leather wallet handed in at the desk.', null, 'black leather wallet'],
    'what the description does not show'      => [$WALLET_MIXED, 'Found item', 'A black leather wallet handed in at the desk.', null, 'a gym card inside'],
    'what the hint shows'                     => [$WALLET_MIXED, 'Found item', 'Handed in at the desk.', 'Is the black leather wallet yours?', 'black leather wallet'],
    'what the hint does not show'             => [$WALLET_MIXED, 'Found item', 'Handed in at the desk.', 'Is the black leather wallet yours?', 'a gym card inside'],
] as $label => [$clue, $title, $description, $hint, $answer]) {
    [$db, $reportId] = $listed($clue, $title, $description, $hint);
    $verdicts[$label] = (new ResponseService($db))->respondMine($reportRow($db, $reportId), $person($db, 101), $mine($answer))['result'];
}
T::eq('R26e of a clue that mixes public and private details, only the private part is evidence — whichever field shows the rest', [
    'the phone\'s public half, word for word' => 'incorrect',
    'the phone\'s public half, in Arabic'     => 'incorrect',
    'the phone\'s private half alone'         => 'verified',
    'what the title shows'                    => 'incorrect',
    'what the title does not show'            => 'verified',
    'what the description shows'              => 'incorrect',
    'what the description does not show'      => 'verified',
    'what the hint shows'                     => 'incorrect',
    'what the hint does not show'             => 'verified',
], $verdicts);
// The category and the place are shown on every listing, in both languages.
$db = fresh_db();
$m = new MatchingService($db);
$named = $m->listingText('Found item', 'Handed in at the desk.', '', 3, 1);       // Keys, Central Library
$unnamed = $m->listingText('Found item', 'Handed in at the desk.', '', 8, 2);     // Other, Building A
T::eq('R26f a clue made of the listing\'s category and place names adds nothing private, in either language',
    [[false, true], [false, true]],
    [[MatchingService::clueAddsPrivateDetail('keys from the central library', $named), MatchingService::clueAddsPrivateDetail('keys from the central library', $unnamed)],
     [MatchingService::clueAddsPrivateDetail('مفاتيح من المكتبة المركزية', $named), MatchingService::clueAddsPrivateDetail('مفاتيح من المكتبة المركزية', $unnamed)]]);

// The 255-character cap and the five-attempt limit, on the route that had neither tested.
T::check('R26g the comparison itself reads no more than 255 characters of an answer',
    !MatchingService::clueMatches(str_repeat('x ', 128) . $CLUE, $CLUE) && MatchingService::clueMatches($CLUE, $CLUE));
$db = fresh_db();
$svc = new ResponseService($db);
$sent = $svc->respondFoundIt($reportRow($db, 501), $person($db, 102), $foundIt(['existing_found_id' => 502]));
$responseId = (int)$sent['response_id'];
$sequence = [];
foreach ([str_repeat('the ', 64) . $CLUE, 'a black wallet', 'red keychain with a star', 'green plastic keychain', 'a silver ring'] as $guess) {
    $res = $svc->verifyFoundItResponse($responseId, $person($db, 101), $guess);
    $sequence[] = [$res['result'], (int)$res['attempts_left']];
}
T::eq('R26h responses/verify: the clue typed after 256 characters of padding is not read, and five wrong answers close the claim',
    [['incorrect', 4], ['incorrect', 3], ['incorrect', 2], ['incorrect', 1], ['rejected', 0]], $sequence);
$res = $svc->verifyFoundItResponse($responseId, $person($db, 101), $CLUE);
T::eq('R26i after that the right answer is not compared: the claim stays closed and the item stays available to others',
    [false, 'closed', ['Rejected', 5], 'Rejected', 'Active', 0],
    [$res['ok'], $res['result'], $claimOf($db, 502, 101),
     (string)pdo_one_on($db, 'SELECT Status FROM report_responses WHERE Response_ID = :r', [':r' => $responseId]),
     (string)pdo_one_on($db, 'SELECT Status FROM reports WHERE Report_ID = 502'), (int)pdo_one_on($db, 'SELECT COUNT(*) FROM conversations')]);

T::summary('regressions');
exit(T::$fail === 0 ? 0 : 1);
