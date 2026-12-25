<?php
/**
 * Build (or rebuild) the demo SQLite database from the SQL files.
 * Usage:  php tools/init_sqlite_db.php [path-to-db]
 * Default path: ./data/app.sqlite (relative to the app root).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$dbPath = $argv[1] ?? ($root . '/data/app.sqlite');
@mkdir(dirname($dbPath), 0770, true);
if (is_file($dbPath)) {
    unlink($dbPath);
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON;');

function run_sql_file(PDO $pdo, string $file): void
{
    $sql = file_get_contents($file);
    foreach (array_filter(array_map('trim', explode(";\n", $sql . ";\n"))) as $stmt) {
        $stmt = preg_replace('/^\s*--.*$/m', '', $stmt);
        if (trim($stmt) !== '') {
            $pdo->exec($stmt);
        }
    }
}

run_sql_file($pdo, $root . '/sql/schema.sqlite.sql');
run_sql_file($pdo, $root . '/sql/seed.sql');

// Build the keyword-search index. The seed is plain SQL and cannot call the normaliser,
// so this is where a freshly built demo database gets its Search_Text filled in.
require_once $root . '/src/search/SearchEngine.php';
$upd = $pdo->prepare('UPDATE reports SET Search_Text = :s WHERE Report_ID = :id');
foreach ($pdo->query('SELECT Report_ID, Title, Description FROM reports')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $upd->execute([
        ':s'  => SearchEngine::indexValue((string)$r['Title'], (string)$r['Description']),
        ':id' => (int)$r['Report_ID'],
    ]);
}

// Run the migration too, so a database built here is indistinguishable from one that
// was migrated in place: the same columns, the same settings, the same custody cases.
// A fresh installation therefore receives the approved location list automatically.
require_once $root . '/src/config.php';
require_once $root . '/src/Database.php';
require_once $root . '/src/helpers.php';
require_once $root . '/src/i18n.php';
require_once $root . '/src/routes.php';
require_once $root . '/src/services/ActivityLog.php';
require_once $root . '/src/services/NotificationService.php';
require_once $root . '/src/services/CustodyService.php';
require_once $root . '/src/Migrator.php';
Database::set($pdo);
(new Migrator($pdo))->run();

$counts = [];
foreach (['users', 'categories', 'locations', 'reports', 'found_item_security'] as $t) {
    $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
}
$counts['search_indexed'] = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE Search_Text IS NOT NULL AND Search_Text <> ''")->fetchColumn();
fwrite(STDOUT, "Built $dbPath\n" . json_encode($counts) . "\n");
