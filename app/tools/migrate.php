<?php
/**
 * Bring an EXISTING installation up to date, in place.
 *
 * Run it from the `app/` directory:
 *
 *     php tools/migrate.php --dry-run     # print the plan, write nothing
 *     php tools/migrate.php               # apply it
 *
 * It uses whatever DB_DSN in .env points at, so the same command works for the SQLite
 * demo database and for MySQL.
 *
 * WHAT IT WILL NOT DO: delete a report, a user, a conversation, a message or a handover
 * record. A campus location that is no longer on the approved list is marked inactive so
 * it disappears from the forms while the reports filed against it keep working and keep
 * showing where the item actually was.
 *
 * Running it twice is safe. Every step checks what is already there, so the second run
 * reports that there was nothing to do rather than inserting a second copy of anything.
 *
 * BACK UP FIRST ANYWAY. For SQLite that is one command — `cp data/app.sqlite
 * data/app.sqlite.backup` — and it costs nothing to have.
 */
declare(strict_types=1);

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/i18n.php';
require __DIR__ . '/../src/routes.php';
require __DIR__ . '/../src/services/ActivityLog.php';
require __DIR__ . '/../src/services/NotificationService.php';
require __DIR__ . '/../src/services/CustodyService.php';
require __DIR__ . '/../src/search/SearchEngine.php';
require __DIR__ . '/../src/Migrator.php';

$dry = in_array('--dry-run', $argv, true);
$pdo = Database::instance();

fwrite(STDOUT, $dry
    ? "DRY RUN — nothing will be written.\n\n"
    : "Migrating in place. Back up the database first if you have not.\n\n");

// A quick picture of what is there now, so the numbers after can be compared with it.
$before = [];
foreach (['users', 'reports', 'locations', 'matches_', 'messages'] as $t) {
    try {
        $before[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    } catch (PDOException) {
        $before[$t] = -1;
    }
}
fwrite(STDOUT, "Before:  " . json_encode($before) . "\n\n");

try {
    $notes = (new Migrator($pdo, $dry))->run();
} catch (Throwable $e) {
    fwrite(STDERR, "\nMIGRATION FAILED: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Nothing further was attempted. Restore your backup if the database looks wrong.\n");
    exit(1);
}

foreach ($notes as $i => $n) {
    fwrite(STDOUT, sprintf("  %2d. %s\n", $i + 1, $n));
}

$after = [];
foreach (['users', 'reports', 'locations', 'matches_', 'messages', 'custody', 'notifications'] as $t) {
    try {
        $after[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    } catch (PDOException) {
        $after[$t] = -1;
    }
}
fwrite(STDOUT, "\nAfter:   " . json_encode($after) . "\n");

// The check that matters: nothing the university cares about was lost. Reported as a
// comparison rather than a reassurance, so a reader can see the two numbers.
if (!$dry) {
    $lost = [];
    foreach (['users', 'reports', 'matches_', 'messages'] as $t) {
        if ($before[$t] >= 0 && $after[$t] < $before[$t]) {
            $lost[] = "$t: {$before[$t]} -> {$after[$t]}";
        }
    }
    if ($lost !== []) {
        fwrite(STDERR, "\nDATA LOSS DETECTED: " . implode(', ', $lost) . "\nRestore your backup.\n");
        exit(1);
    }
    $orphan = (int)$pdo->query(
        'SELECT COUNT(*) FROM reports r LEFT JOIN locations l ON l.Location_ID = r.Location_ID
          WHERE l.Location_ID IS NULL'
    )->fetchColumn();
    if ($orphan > 0) {
        fwrite(STDERR, "\n$orphan report(s) point at a location that no longer exists. Restore your backup.\n");
        exit(1);
    }
    fwrite(STDOUT, "\nVerified: no user, report, claim or message was lost, and every report still\n"
                 . "has a valid location.\n");
}
fwrite(STDOUT, $dry ? "\nDry run complete. Re-run without --dry-run to apply.\n" : "\nDone.\n");
