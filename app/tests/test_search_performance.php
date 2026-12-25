<?php
/** Acceptance: category/location search returns under 3 s over >= 20 reports (NFR-01, Objective 1.4). */
declare(strict_types=1);
require __DIR__ . '/harness.php';
echo "== Search performance ==\n";

$db = fresh_db();
$base = (int)$db->query('SELECT COUNT(*) FROM reports')->fetchColumn();

// Bulk-add many more reports to stress the search well beyond the minimum of 20.
$EXTRA = 1000;
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO reports (User_ID,Category_ID,Location_ID,Report_Type,Title,Description,Status)
                     VALUES (:u,:c,:l,:t,:ti,:d,'Active')");
for ($i = 0; $i < $EXTRA; $i++) {
    $ins->execute([
        ':u' => 101 + ($i % 6),
        ':c' => 1 + ($i % 8),
        ':l' => 1 + ($i % 10),
        ':t' => ($i % 2) ? 'Found' : 'Lost',
        ':ti' => 'Sample item ' . $i,
        ':d' => 'Auto-generated sample report number ' . $i . ' for performance testing.',
    ]);
}
$db->commit();
$total = (int)$db->query('SELECT COUNT(*) FROM reports')->fetchColumn();

/** Run the exact search query used by the app for a category+location filter. */
function search(PDO $db, int $cat, int $loc): array
{
    $sql = "SELECT r.*, c.Name AS Category, l.Name AS Location
            FROM reports r JOIN categories c ON c.Category_ID=r.Category_ID JOIN locations l ON l.Location_ID=r.Location_ID
            WHERE r.Status IN ('Active','Matched') AND r.Category_ID = :c AND r.Location_ID = :l
            ORDER BY r.Created_At DESC LIMIT 100";
    $s = $db->prepare($sql);
    $s->execute([':c' => $cat, ':l' => $loc]);
    return $s->fetchAll();
}

$runs = 20; $times = [];
for ($i = 0; $i < $runs; $i++) {
    $cat = 1 + ($i % 8); $loc = 1 + ($i % 10);
    $t0 = microtime(true);
    $res = search($db, $cat, $loc);
    $times[] = (microtime(true) - $t0) * 1000.0;
}
sort($times);
$avg = array_sum($times) / count($times);
$max = max($times);
$p95 = $times[(int)floor(0.95 * (count($times) - 1))];

printf("  dataset: %d reports (%d seeded + %d generated)\n", $total, $base, $EXTRA);
printf("  category+location search over %d runs: avg=%.2f ms  p95=%.2f ms  max=%.2f ms\n", $runs, $avg, $p95, $max);
T::check('search dataset >= 20 reports', $total >= 20, "total=$total");
T::check('max search time < 3000 ms', $max < 3000.0, sprintf('max=%.2f ms', $max));
T::check('avg search time < 3000 ms', $avg < 3000.0, sprintf('avg=%.2f ms', $avg));

// Also confirm relevant results actually come back for a known filter.
$hit = search($db, 1, 1);
T::check('relevant results returned', count($hit) > 0, 'rows=' . count($hit));

T::summary('search-performance');
echo "NOTE: measured on SQLite (pdo_sqlite). MySQL/InnoDB with the same indexes performs comparably or better; re-run on the deployment DB to record production figures.\n";
exit(T::$fail === 0 ? 0 : 1);
