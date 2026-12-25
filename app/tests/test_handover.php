<?php
/** Acceptance: dual-confirmation handover with the 3600 s window (FR-15..17, NFR-06/07). >= 10 cases. */
declare(strict_types=1);
require __DIR__ . '/harness.php';
echo "== Handover ==\n";

$CLUE = 'blue leather keychain with a dolphin';
$OWNER = 102; $CLAIMANT = 101; $STRANGER = 105;

/**
 * A verified match on found report 502 (claimant 101), already processed by Campus
 * Security, returned as [db, handover, matchId].
 *
 * The security steps are part of the setup now rather than part of the test. Since the
 * supervised-handover change a confirmation RECORDS a handover that an officer has
 * already supervised, so every case below — which is about the confirmation mechanics
 * and the one-hour window — needs the item to have been received and released first.
 * The gate itself is tested separately, in group 13.
 */
function verified(): array
{
    [$db, $h, $mid] = verified_unreleased();
    security_process($db, $mid, 'released');
    return [$db, $h, $mid];
}

/** The same, stopped BEFORE Campus Security does anything. Used by the gate tests. */
function verified_unreleased(): array
{
    $db = fresh_db();
    $custody = new CustodyService($db);
    $m = new MatchingService($db, null, $custody);
    $c = $m->startClaim(502, 101);
    $m->verifyOwnership((int)$c['Match_ID'], 'blue leather keychain with a dolphin');
    return [$db, new HandoverService($db, null, $custody), (int)$c['Match_ID']];
}
function report502(PDO $db): string { return (string)$db->query("SELECT Status FROM reports WHERE Report_ID=502")->fetchColumn(); }
$t0 = strtotime('2026-07-01 10:00:00 UTC');

// 1. single confirmation leaves the case open (not completed)
[$db, $h, $mid] = verified();
T::eq('1 single confirmation -> first_recorded', 'first_recorded', $h->confirm($mid, $OWNER, $t0)['result']);
T::eq('1b report not completed on single confirm', 'Matched', report502($db));

// 2. repeated click by the SAME user -> duplicate, still open
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);
T::eq('2 same user clicks again -> duplicate', 'duplicate', $h->confirm($mid, $OWNER, $t0 + 5)['result']);
T::eq('2b still not completed', 'Matched', report502($db));

// 3. owner first then claimant within window -> completed
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);
T::eq('3 owner->claimant -> completed', 'completed', $h->confirm($mid, $CLAIMANT, $t0 + 600)['result']);
T::eq('3b report Completed', 'Completed', report502($db));

// 4. reversed order: claimant first then owner -> completed
[$db, $h, $mid] = verified();
$h->confirm($mid, $CLAIMANT, $t0);
T::eq('4 claimant->owner -> completed', 'completed', $h->confirm($mid, $OWNER, $t0 + 600)['result']);

// 5. boundary 3599 s -> completed
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);
$r = $h->confirm($mid, $CLAIMANT, $t0 + 3599);
T::eq('5 second at 3599 s -> completed', 'completed', $r['result']);
T::eq('5b elapsed 3599', 3599, $r['elapsed'] ?? -1);

// 6. boundary 3600 s (inclusive) -> completed
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);
$r = $h->confirm($mid, $CLAIMANT, $t0 + 3600);
T::eq('6 second at 3600 s -> completed (inclusive)', 'completed', $r['result']);

// 7. boundary 3601 s -> NOT completed (expired, retry); report stays Matched
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);
$r = $h->confirm($mid, $CLAIMANT, $t0 + 3601);
T::eq('7 second at 3601 s -> expired_retry', 'expired_retry', $r['result']);
T::eq('7b report NOT completed after expiry', 'Matched', report502($db));
T::eq('7c attempt 1 Expired', 'Expired', $db->query("SELECT Status FROM handover_attempts WHERE Match_ID=$mid AND Attempt_No=1")->fetchColumn());

// 8. expired attempt then retry with two fresh confirmations -> completed; stale not reused
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);                 // attempt1 first
$h->confirm($mid, $CLAIMANT, $t0 + 3601);        // expires attempt1, opens attempt2 (this becomes first of #2)
$r = $h->confirm($mid, $OWNER, $t0 + 3601 + 300); // second of attempt2, within window
T::eq('8 retry completes', 'completed', $r['result']);
T::eq('8b report Completed after retry', 'Completed', report502($db));
$staleReused = (int)$db->query("SELECT COUNT(*) FROM confirmations c JOIN handover_attempts a ON a.Attempt_ID=c.Attempt_ID WHERE a.Status='Completed' AND c.Confirmed_At='2026-07-01 10:00:00'")->fetchColumn();
T::eq('8c stale (t0) confirmation NOT part of the completed attempt', 0, $staleReused);

// 9. unrelated user cannot confirm
[$db, $h, $mid] = verified();
T::eq('9 stranger confirm -> not_participant', 'not_participant', $h->confirm($mid, $STRANGER, $t0)['result']);

// 10. concurrent submissions (same instant) by the two participants -> exactly one completion
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);                 // first
$r = $h->confirm($mid, $CLAIMANT, $t0);          // second, same instant, elapsed 0
T::eq('10 concurrent -> completed once', 'completed', $r['result']);
T::eq('10b exactly one completed attempt', 1, (int)$db->query("SELECT COUNT(*) FROM handover_attempts WHERE Match_ID=$mid AND Status='Completed'")->fetchColumn());

// 11. time-based expiry when the second participant NEVER confirms (ghosting)
[$db, $h, $mid] = verified();
$h->confirm($mid, $OWNER, $t0);                 // first confirm; clock starts
// no second confirmation; evaluate well after the window
$st = $h->status($mid, $t0 + 7200);
T::check('11 ghosted attempt expires lazily', in_array($st['state'] ?? '', ['Expired', 'none'], true), 'state=' . ($st['state'] ?? ''));
T::eq('11b attempt 1 marked Expired after window', 'Expired', $db->query("SELECT Status FROM handover_attempts WHERE Match_ID=$mid AND Attempt_No=1")->fetchColumn());
// and a fresh attempt can then be started by a confirmation
T::eq('11c fresh confirm after ghost -> first_recorded', 'first_recorded', $h->confirm($mid, $OWNER, $t0 + 7300)['result']);

T::summary('handover');
exit(T::$fail === 0 ? 0 : 1);
