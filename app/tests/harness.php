<?php
/** Tiny test harness: fresh isolated DB per test + assertions. Real results, no mocks. */
declare(strict_types=1);

$ROOT = dirname(__DIR__);
require_once $ROOT . '/src/config.php';
require_once $ROOT . '/src/Database.php';
require_once $ROOT . '/src/helpers.php';
require_once $ROOT . '/src/i18n.php';
require_once $ROOT . '/src/routes.php';
require_once $ROOT . '/src/MeuEmail.php';
require_once $ROOT . '/src/Auth.php';
require_once $ROOT . '/src/services/ActivityLog.php';
require_once $ROOT . '/src/services/MatchingService.php';
require_once $ROOT . '/src/services/HandoverService.php';
require_once $ROOT . '/src/services/UploadService.php';
require_once $ROOT . '/src/services/NotificationService.php';
require_once $ROOT . '/src/services/CustodyService.php';
require_once $ROOT . '/src/services/AttachmentService.php';
require_once $ROOT . '/src/services/ResponseService.php';
require_once $ROOT . '/src/search/SearchEngine.php';
require_once $ROOT . '/src/Migrator.php';

putenv('HANDOVER_WINDOW_SECONDS=3600');
putenv('MAX_CLAIM_ATTEMPTS=5');
putenv('MEU_EMAIL_DOMAINS=meu.edu.jo');
putenv('DEMO_MODE=1');

// The suites assert on English interface text, so pin the language. A test that wants
// Arabic sets $_SESSION['lang'] and calls lang_reset() itself (see test_i18n.php).
$_SESSION = $_SESSION ?? [];
$_SESSION['lang'] = 'en';
lang_reset();

/** Execute a .sql file statement by statement on $db. */
function run_sql_file(PDO $db, string $path): void
{
    $sql = file_get_contents($path);
    foreach (array_filter(array_map('trim', explode(";\n", $sql . ";\n"))) as $stmt) {
        $stmt = preg_replace('/^\s*--.*$/m', '', $stmt);
        if (trim($stmt) !== '') {
            $db->exec($stmt);
        }
    }
}

/** Which engine the suite runs against: 'sqlite' (default) or 'mysql' via TEST_DB_DSN. */
function test_engine(): string
{
    $dsn = (string)getenv('TEST_DB_DSN');
    return ($dsn !== '' && str_starts_with($dsn, 'mysql:')) ? 'mysql' : 'sqlite';
}

/**
 * A fresh database seeded from the SQL files — isolated per call.
 *
 * Default: an in-memory SQLite database, so the suite needs no server.
 * Set TEST_DB_DSN (plus TEST_DB_USER / TEST_DB_PASS) to a MySQL DSN to run the same
 * assertions against the production engine, which is what the deployment guide asks the
 * team to do on the university server:
 *
 *   TEST_DB_DSN='mysql:host=127.0.0.1;dbname=clf_test;charset=utf8mb4' \
 *   TEST_DB_USER=clf_user TEST_DB_PASS=secret php tests/run_all.php
 *
 * WARNING: the named MySQL database is DROPPED AND REBUILT on every call. Point
 * TEST_DB_DSN at a scratch database, never at the live one.
 */
function fresh_db(): PDO
{
    global $ROOT;
    if (test_engine() === 'mysql') {
        $db = Database::connect(
            (string)getenv('TEST_DB_DSN'),
            (string)getenv('TEST_DB_USER'),
            (string)getenv('TEST_DB_PASS')
        );
        // Drop every table this schema owns, children first, then rebuild.
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $db->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string)$t) . '`');
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        run_sql_file($db, $ROOT . '/sql/schema.mysql.sql');
        run_sql_file($db, $ROOT . '/sql/seed.sql');
        Database::set($db);
        return $db;
    }

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON;');
    run_sql_file($db, $ROOT . '/sql/schema.sqlite.sql');
    run_sql_file($db, $ROOT . '/sql/seed.sql');
    Database::set($db);
    return $db;
}

final class T
{
    public static int $pass = 0;
    public static int $fail = 0;
    public static array $rows = [];

    public static function check(string $name, bool $ok, string $detail = ''): void
    {
        if ($ok) { self::$pass++; } else { self::$fail++; }
        self::$rows[] = [$ok ? 'PASS' : 'FAIL', $name, $detail];
        printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  ($detail)" : '');
    }
    public static function eq(string $name, $expected, $actual): void
    {
        self::check($name, $expected === $actual, "expected=" . var_export($expected, true) . " actual=" . var_export($actual, true));
    }
    public static function summary(string $suite): void
    {
        printf("-- %s: %d passed, %d failed --\n", $suite, self::$pass, self::$fail);
    }
}

/**
 * Drive a verified match through the Campus Security steps, so a handover test can get
 * to the part it is actually about.
 *
 * Every confirmation test needs this now: since the supervised-handover change, a
 * confirmation describes something that happened at the security desk, and there is
 * nothing to describe until an officer has recorded receiving and releasing the item.
 *
 * $officer defaults to the seeded officer Khaled Mansour (201), who is neither the
 * finder nor the claimant of any seeded report — CustodyService refuses an officer who
 * is a participant in the case.
 *
 * @param string $upTo 'received' | 'identity' | 'released'
 */
function security_process(PDO $db, int $matchId, string $upTo = 'released', int $officerId = 201): array
{
    $custody = new CustodyService($db);
    $case = $custody->byMatch($matchId);
    if ($case === null) {
        throw new RuntimeException("no custody case for match $matchId — was the claim verified?");
    }
    $officer = pdo_row_on($db, 'SELECT User_ID, Full_Name, Role FROM users WHERE User_ID = :u', [':u' => $officerId]);
    if ($officer === null) {
        throw new RuntimeException("no such officer: $officerId");
    }
    $id = (int)$case['Custody_ID'];
    $r = $custody->receive($id, $officer, 'test deposit');
    if ($upTo === 'received') {
        return $r;
    }
    $r = $custody->verifyIdentity($id, $officer);
    if ($upTo === 'identity') {
        return $r;
    }
    return $custody->release($id, $officer, 'test release');
}

/** pdo_one() against an explicit connection. */
function pdo_one_on(PDO $db, string $sql, array $args = [])
{
    $s = $db->prepare($sql);
    $s->execute($args);
    return $s->fetchColumn();
}

/** pdo_all() against an explicit connection. */
function pdo_all_on(PDO $db, string $sql, array $args = []): array
{
    $s = $db->prepare($sql);
    $s->execute($args);
    return $s->fetchAll();
}

/** pdo_row() against an explicit connection, for tests that hold several. */
function pdo_row_on(PDO $db, string $sql, array $args = []): ?array
{
    $s = $db->prepare($sql);
    $s->execute($args);
    return $s->fetch() ?: null;
}
