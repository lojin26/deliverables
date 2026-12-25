<?php
/**
 * Rebuild `reports.Search_Text` for every report.
 *
 * `Search_Text` is a normalised copy of the Title and Description that the keyword search
 * reads instead of normalising every row on every query. The application keeps it up to
 * date whenever a report is created, so you only need this tool when:
 *
 *   - you have just loaded `sql/seed.sql` into a fresh database (the seed is plain SQL
 *     and cannot call the normaliser), or
 *   - you have edited `src/search/Normalizer.php`, or
 *   - you imported reports some other way.
 *
 * It is safe to run at any time and as often as you like: it only ever rewrites a derived
 * column from the two public fields, and it never touches anything else.
 *
 * Usage, from the `app/` directory:
 *     php tools/rebuild_search_index.php
 *
 * It uses whatever `DB_DSN` in `.env` points at, so it works for SQLite and for MySQL.
 */
declare(strict_types=1);

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/search/SearchEngine.php';

$pdo = Database::instance();
$rows = $pdo->query('SELECT Report_ID, Title, Description FROM reports ORDER BY Report_ID')->fetchAll();
$update = $pdo->prepare('UPDATE reports SET Search_Text = :s WHERE Report_ID = :id');

$changed = 0;
$pdo->beginTransaction();
try {
    foreach ($rows as $r) {
        $value = SearchEngine::indexValue((string)$r['Title'], (string)$r['Description']);
        $update->execute([':s' => $value, ':id' => (int)$r['Report_ID']]);
        $changed++;
    }
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Rebuild failed: " . $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, "Search index rebuilt for {$changed} report(s).\n");

// A quick, visible proof that no secret clue leaked into the index. The clue lives in
// found_item_security and must never appear in Search_Text; this is the same property
// tests/test_search.php asserts, printed here so a person running the tool can see it.
$leaks = 0;
foreach ($pdo->query('SELECT Report_ID, Secret_Clue FROM found_item_security')->fetchAll() as $sec) {
    $clue = SearchEngine::indexValue((string)$sec['Secret_Clue'], '');
    if ($clue === '') {
        continue;
    }
    $check = $pdo->prepare('SELECT COUNT(*) FROM reports WHERE Search_Text LIKE :c');
    $check->execute([':c' => '%' . $clue . '%']);
    $leaks += (int)$check->fetchColumn();
}
fwrite(STDOUT, $leaks === 0
    ? "Privacy check: no secret ownership clue appears in the search index.\n"
    : "WARNING: {$leaks} report(s) have a secret clue inside Search_Text. Investigate before use.\n");
exit($leaks === 0 ? 0 : 1);
