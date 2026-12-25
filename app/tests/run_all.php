<?php
/** Run every acceptance suite in a fresh PHP process each; aggregate pass/fail. */
declare(strict_types=1);

$php = PHP_BINARY;
$dir = __DIR__;

/**
 * Each suite with the number of assertions it is expected to contribute.
 *
 * The expected counts are a guard: deleting or skipping assertions would otherwise
 * shrink the total silently and the run would still report "0 failed". A mismatch is
 * reported as a failure, so coverage cannot quietly shrink.
 * Update a number here only together with a deliberate change to that suite.
 */
$suites = [
    'test_auth_permissions.php'  => 13,
    'test_blind_matching.php'    => 570,
    'test_handover.php'          => 22,
    'test_search_performance.php' => 4,
    'test_regressions.php'       => 161,
    'test_security_controls.php' => 36,
    'test_i18n.php'              => 68,
    'test_search.php'            => 114,
    'test_locations.php'         => 88,
    'test_custody.php'           => 143,
    'test_responses.php'         => 148,
    'test_email_policy.php'      => 119,
    'test_signup_role.php'       => 164,
    'test_account.php'           => 268,
];

$allPass = 0;
$allFail = 0;
$failedSuites = [];
$countMismatch = [];

foreach ($suites as $s => $expected) {
    echo "\n========================================\n";
    $out = [];
    $code = 0;
    exec(escapeshellarg($php) . ' ' . escapeshellarg($dir . '/' . $s) . ' 2>&1', $out, $code);
    echo implode("\n", $out) . "\n";
    $pass = 0;
    $fail = 0;
    foreach ($out as $line) {
        if (preg_match('/-- .*?: (\d+) passed, (\d+) failed --/', $line, $mm)) {
            $pass = (int)$mm[1];
            $fail = (int)$mm[2];
        }
    }
    $allPass += $pass;
    $allFail += $fail;
    if ($code !== 0) {
        $failedSuites[] = $s;
    }
    if ($pass + $fail !== $expected) {
        $countMismatch[] = sprintf('%s: expected %d assertions, ran %d', $s, $expected, $pass + $fail);
    }
}

echo "\n========================================\n";
printf("Engine: %s\n", getenv('TEST_DB_DSN') !== false && getenv('TEST_DB_DSN') !== ''
    ? 'MySQL (TEST_DB_DSN set)' : 'SQLite in-memory (default)');
printf("TOTAL: %d passed, %d failed across %d suites (%d assertions expected).\n",
    $allPass, $allFail, count($suites), array_sum($suites));
if ($failedSuites) {
    echo 'FAILED SUITES: ' . implode(', ', $failedSuites) . "\n";
}
if ($countMismatch) {
    echo "ASSERTION-COUNT GUARD FAILED:\n  " . implode("\n  ", $countMismatch) . "\n";
}
exit($allFail === 0 && !$failedSuites && !$countMismatch ? 0 : 1);
