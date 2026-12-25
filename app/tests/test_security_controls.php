<?php
/**
 * Security-control coverage: CSRF, upload validation, role restrictions, session
 * revocation and genuinely concurrent handover confirmation.
 *
 * These are the checks the specification lists under Phase 3 ("Verify registration
 * restrictions, logout, invalid inputs, image validation, role restrictions and all admin
 * functions") that had no executable coverage: they were previously verified by reading
 * the code only.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== Security controls ==\n";

// ---------------------------------------------------------------------------
// 1. CSRF token behaviour (Csrf::check is exercised through its own primitives, since
//    the class exits on failure and so cannot be called directly in-process).
// ---------------------------------------------------------------------------
require_once dirname(__DIR__) . '/src/helpers.php';
require_once dirname(__DIR__) . '/src/Csrf.php';
$_SESSION = [];
$tok = Csrf::token();
T::check('1 token is 64 hex characters', strlen($tok) === 64 && ctype_xdigit($tok), $tok);
T::eq('1b token is stable within a session', $tok, Csrf::token());
T::check('1c the hidden field carries the token', str_contains(Csrf::field(), $tok));
T::check('1d the hidden field is named _csrf', str_contains(Csrf::field(), 'name="_csrf"'));
T::check('1e a different session gets a different token', (function () use ($tok) {
    $_SESSION = [];
    return Csrf::token() !== $tok;
})());
// The comparison Csrf::check performs, asserted directly.
$_SESSION['_csrf'] = $tok;
T::check('1f matching token accepted', hash_equals((string)$_SESSION['_csrf'], $tok));
// The altered token must differ from the real one for EVERY random token, so flip the last
// character to a value it does not already hold. (Appending a fixed 'f' made this assertion
// pass only 15 times in 16: when the real token already ended in 'f', the "altered" token was
// identical and the assertion failed. A flaky assertion is worse than none.)
$altered = substr($tok, 0, 63) . ($tok[63] === 'f' ? '0' : 'f');
T::check('1g altered token rejected', !hash_equals((string)$_SESSION['_csrf'], $altered),
    'altered differs: ' . var_export($altered !== $tok, true));
T::check('1h empty token rejected', !hash_equals((string)$_SESSION['_csrf'], ''));
T::check('1i foreign token rejected', !hash_equals((string)$_SESSION['_csrf'], str_repeat('a', 64)));

// Every state-changing controller must call Csrf::check().
$needCsrf = [
    'auth_ctl.php'     => ['ctl_register', 'ctl_login', 'ctl_logout'],
    'reports_ctl.php'  => ['ctl_report_new', 'ctl_report_close'],
    'claims_ctl.php'   => ['ctl_claim_verify', 'ctl_dispute_new'],
    'chat_ctl.php'     => ['ctl_chat_send'],
    'handover_ctl.php' => ['ctl_handover_confirm'],
    'admin_ctl.php'    => ['ctl_admin_users', 'ctl_admin_disputes'],
];
$missing = [];
foreach ($needCsrf as $file => $fns) {
    $src = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/' . $file);
    foreach ($fns as $fn) {
        $start = strpos($src, 'function ' . $fn . '(');
        if ($start === false) {
            $missing[] = "$file::$fn (function not found)";
            continue;
        }
        $next = strpos($src, "\nfunction ", $start + 1);
        $body = substr($src, $start, $next === false ? strlen($src) - $start : $next - $start);
        if (!str_contains($body, 'Csrf::check()')) {
            $missing[] = "$file::$fn";
        }
    }
}
T::eq('1j every state-changing controller calls Csrf::check()', [], $missing);

// ---------------------------------------------------------------------------
// 2. Upload validation — the real UploadService::store() on real files.
// ---------------------------------------------------------------------------
$db = fresh_db();
$up = new UploadService($db);
$tmp = sys_get_temp_dir() . '/clf_upload_test';
@mkdir($tmp, 0770, true);
putenv('UPLOAD_DIR=' . $tmp . '/store');

/** Build a $_FILES-shaped entry from a real file on disk. */
$fileEntry = static function (string $path): array {
    return ['name' => basename($path), 'type' => 'application/octet-stream',
            'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => (int)filesize($path)];
};

// a real PNG
$png = $tmp . '/real.png';
$im = imagecreatetruecolor(8, 8);
imagepng($im, $png);
imagedestroy($im);
$r = $up->store($fileEntry($png), 502, true);
T::check('2 a real PNG is accepted', (bool)$r['ok'], (string)$r['error']);
T::check('2b it produced an image row', $r['image_id'] !== null);
$row = $db->query('SELECT * FROM report_images WHERE Image_ID = ' . (int)$r['image_id'])->fetch();
T::eq('2c stored as protected', 1, (int)$row['Is_Protected']);
T::check('2d the stored path has an image extension',
    (bool)preg_match('/\.(png|jpg|webp)$/', (string)$row['File_Path']), (string)$row['File_Path']);
T::check('2e the file is outside the web root',
    !str_contains(realpath($tmp . '/store/502/' . basename((string)$row['File_Path'])) ?: '', '/public/'));

// a PHP script renamed to .jpg
$evil = $tmp . '/evil.jpg';
file_put_contents($evil, "<?php echo 'x';");
$r = $up->store($fileEntry($evil), 502, false);
T::eq('2f a PHP script renamed .jpg is refused', false, $r['ok']);
T::check('2g refusal names the allowed types', str_contains((string)$r['error'], 'JPEG'), (string)$r['error']);

// a plain text file
$txt = $tmp . '/notes.txt';
file_put_contents($txt, str_repeat('hello ', 50));
T::eq('2h a text file is refused', false, $up->store($fileEntry($txt), 502, false)['ok']);

// an SVG (text/xml, can carry script)
$svg = $tmp . '/x.svg';
file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
T::eq('2i an SVG is refused', false, $up->store($fileEntry($svg), 502, false)['ok']);

// a PNG header followed by PHP (polyglot) — accepted only if it is a real raster image
$poly = $tmp . '/poly.png';
file_put_contents($poly, "\x89PNG\r\n\x1a\n<?php echo 'x'; ?>");
T::eq('2j a fake PNG header is refused', false, $up->store($fileEntry($poly), 502, false)['ok']);

// oversized
$big = $tmp . '/big.png';
$im = imagecreatetruecolor(1200, 1200);
imagepng($im, $big);
imagedestroy($im);
putenv('MAX_UPLOAD_BYTES=1024');
$r = $up->store($fileEntry($big), 502, false);
T::eq('2k an oversized image is refused', false, $r['ok']);
T::check('2l refusal quotes a size limit', str_contains((string)$r['error'], 'too large'), (string)$r['error']);
putenv('MAX_UPLOAD_BYTES=5242880');

// php.ini-level rejection reports the real reason, not "Upload failed."
$iniTooBig = ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => '',
              'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0];
$r = $up->store($iniTooBig, 502, false);
T::eq('2m an ini-size rejection is refused', false, $r['ok']);
T::check('2n it explains the server limit', str_contains((string)$r['error'], 'php.ini'), (string)$r['error']);

// no file at all is allowed — the image is optional
$none = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
T::check('2o no file is accepted (image optional)', (bool)$up->store($none, 502, false)['ok']);

// ---------------------------------------------------------------------------
// 3. Protected-image visibility.
// ---------------------------------------------------------------------------
$db = fresh_db();
$up = new UploadService($db);
$img = $db->query('SELECT * FROM report_images WHERE Is_Protected=1 LIMIT 1')->fetch();
if ($img === false) {
    $db->prepare('INSERT INTO report_images (Report_ID, File_Path, Is_Protected) VALUES (502, \'502/x.png\', 1)')->execute();
    $img = $db->query('SELECT * FROM report_images WHERE Is_Protected=1 LIMIT 1')->fetch();
}
$owner = ['User_ID' => 102, 'Role' => 'Student'];
$stranger = ['User_ID' => 105, 'Role' => 'Student'];
$staff = ['User_ID' => 104, 'Role' => 'Staff'];
$admin = ['User_ID' => 1, 'Role' => 'Admin'];
T::check('3 anonymous cannot view a protected image', !$up->canView($img, null));
T::check('3b a stranger cannot view it', !$up->canView($img, $stranger));
T::check('3c staff get no special access', !$up->canView($img, $staff));
T::check('3d the finder (owner) can view it', $up->canView($img, $owner));
T::check('3e an admin can view it', $up->canView($img, $admin));

// ---------------------------------------------------------------------------
// 4. Genuinely concurrent handover confirmation — two separate OS processes against
//    one shared database file, not two sequential calls in one process.
// ---------------------------------------------------------------------------
// The shared database the two processes contend on. On SQLite it must be a FILE (an
// in-memory database is private to one connection); on MySQL the configured test schema
// is already shared, so the same assertions then exercise InnoDB and SELECT … FOR UPDATE.
$root = dirname(__DIR__);
$onMysql = test_engine() === 'mysql';
$dbFile = $tmp . '/concurrent.sqlite';
if ($onMysql) {
    $childDsn  = (string)getenv('TEST_DB_DSN');
    $childUser = (string)getenv('TEST_DB_USER');
    $childPass = (string)getenv('TEST_DB_PASS');
    $seed = fresh_db();                       // drops and rebuilds the scratch schema
} else {
    $childDsn = 'sqlite:' . $dbFile;
    $childUser = $childPass = '';
    @unlink($dbFile);
    @unlink($dbFile . '-wal');
    @unlink($dbFile . '-shm');
    $seed = Database::connect($childDsn);
    run_sql_file($seed, $root . '/sql/schema.sqlite.sql');
    run_sql_file($seed, $root . '/sql/seed.sql');
    Database::set($seed);
}
$ms = new MatchingService($seed);
$claim = $ms->startClaim(502, 101, 501);
$ms->verifyOwnership((int)$claim['Match_ID'], 'blue leather keychain with a dolphin');
$mid = (int)$claim['Match_ID'];
// Campus Security releases the item before the two participants race to confirm. This
// test is about two SIMULTANEOUS confirmations, which can only happen after a release.
security_process($seed, $mid, 'released');
$seed = null; // close so the children are not blocked by this handle

$worker = $tmp . '/worker.php';
file_put_contents($worker, <<<'WORKER'
<?php
// One confirming participant, in its own process, using the application's own
// Database::connect() so the real PRAGMA/lock settings apply.
[$script, $dsn, $user, $pass, $matchId, $userId, $at] = $argv;
require dirname(__DIR__, 1) . '/harness_path.php';
$db = Database::connect($dsn, $user, $pass);
Database::set($db);
$h = new HandoverService($db);
try {
    echo $h->confirm((int)$matchId, (int)$userId, (int)$at)['result'];
} catch (Throwable $e) {
    echo 'EXCEPTION: ' . $e->getMessage();
}
WORKER);
// a tiny bootstrap the worker can require
// The worker needs the custody classes too: HandoverService builds a CustodyService
// when none is injected, so without them it fatals rather than confirming.
file_put_contents($tmp . '/harness_path.php', "<?php\nrequire '" . $root . "/src/config.php';\nrequire '" . $root . "/src/Database.php';\nrequire '" . $root . "/src/helpers.php';\nrequire '" . $root . "/src/i18n.php';\nrequire '" . $root . "/src/routes.php';\nrequire '" . $root . "/src/services/ActivityLog.php';\nrequire '" . $root . "/src/services/NotificationService.php';\nrequire '" . $root . "/src/services/CustodyService.php';\nrequire '" . $root . "/src/search/SearchEngine.php';\nrequire '" . $root . "/src/services/MatchingService.php';\nrequire '" . $root . "/src/services/HandoverService.php';\n");
@mkdir($tmp . '/w', 0770, true);
rename($worker, $tmp . '/w/worker.php');

$cmd = static function (int $user) use ($tmp, $childDsn, $childUser, $childPass, $mid): string {
    return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/w/worker.php') . ' '
         . escapeshellarg($childDsn) . ' ' . escapeshellarg($childUser) . ' '
         . escapeshellarg($childPass) . ' ' . $mid . ' ' . $user . ' 1000000';
};
// Launch both at once and read both results.
$p1 = proc_open($cmd(102), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe1);
$p2 = proc_open($cmd(101), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe2);
$o1 = stream_get_contents($pipe1[1]);
$e1 = stream_get_contents($pipe1[2]);
$o2 = stream_get_contents($pipe2[1]);
$e2 = stream_get_contents($pipe2[2]);
foreach ([$pipe1, $pipe2] as $pp) {
    foreach ($pp as $fh) { if (is_resource($fh)) { fclose($fh); } }
}
proc_close($p1);
proc_close($p2);

$check = Database::connect($childDsn, $childUser, $childPass);
$results = [trim($o1), trim($o2)];
sort($results);
T::check('4 both concurrent processes returned a result (engine: ' . test_engine() . ')',
    $results[0] !== '' && $results[1] !== '', implode(' | ', $results) . ' err=' . trim($e1 . $e2));
T::check('4b neither process threw',
    !str_contains(implode(' ', $results), 'EXCEPTION'), implode(' | ', $results));
T::eq('4c exactly one completed attempt exists', 1,
    (int)$check->query("SELECT COUNT(*) FROM handover_attempts WHERE Match_ID=$mid AND Status='Completed'")->fetchColumn());
T::eq('4d exactly two confirmations were recorded', 2,
    (int)$check->query("SELECT COUNT(*) FROM confirmations")->fetchColumn());
T::eq('4e the report reached Completed exactly once', 'Completed',
    $check->query('SELECT Status FROM reports WHERE Report_ID=502')->fetchColumn());
T::eq('4f no duplicate confirmation slipped through', 2,
    (int)$check->query('SELECT COUNT(DISTINCT User_ID) FROM confirmations')->fetchColumn());
$check = null;

// clean up the scratch files
array_map('unlink', glob($tmp . '/w/*.php') ?: []);
@rmdir($tmp . '/w');
@unlink($tmp . '/harness_path.php');
@unlink($dbFile);
@unlink($dbFile . '-wal');
@unlink($dbFile . '-shm');
foreach (array_merge(glob($tmp . "/*.png") ?: [], glob($tmp . "/*.jpg") ?: [], glob($tmp . "/*.txt") ?: [], glob($tmp . "/*.svg") ?: []) as $f) {
    @unlink($f);
}

T::summary('security-controls');
exit(T::$fail === 0 ? 0 : 1);
