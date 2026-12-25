<?php
/**
 * The supervised handover through MEU Campus Security (FR-23 … FR-28, NFR-17).
 *
 * The suite is organised around the question "what must NOT be possible". A workflow
 * that exists to keep students from meeting strangers is only worth having if the
 * shortcuts are closed, so most of what follows is an attempt to take a shortcut,
 * together with the assertion that it failed.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== Campus Security custody ==\n";

const CLUE     = 'blue leather keychain with a dolphin';
const FINDER   = 102;      // owner of found report 502
const CLAIMANT = 101;
const OFFICER  = 201;      // Khaled Mansour, seeded as Role='Security'
const OFFICER2 = 202;      // Rania Haddad
const STRANGER = 105;
const ADMIN    = 1;

/** A verified claim on report 502, with its custody case open. */
function newCase(): array
{
    $db = fresh_db();
    $custody = new CustodyService($db);
    $m = new MatchingService($db, null, $custody);
    $c = $m->startClaim(502, CLAIMANT);
    $m->verifyOwnership((int)$c['Match_ID'], CLUE);
    $mid = (int)$c['Match_ID'];
    return [$db, $custody, new HandoverService($db, null, $custody), $mid,
            $custody->byMatch($mid)];
}

function userRow(PDO $db, int $id): array
{
    return pdo_row_on($db, 'SELECT User_ID, Full_Name, Role FROM users WHERE User_ID = :u', [':u' => $id]);
}

// ===========================================================================
// 1. A case opens automatically when ownership is verified
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
T::check('1.1 verifying ownership opens a custody case', $case !== null);
T::eq('1.2 it starts awaiting deposit at Campus Security', 'Awaiting_Deposit', (string)$case['Status']);
T::check('1.3 it has a human reference of the documented shape',
    (bool)preg_match('/^MEU-LF-\d{4}-\d{6}$/', (string)$case['Reference']), (string)$case['Reference']);
T::eq('1.4 nothing has been received yet', null, $case['Received_At']);
T::eq('1.5 the blind-matching outcome is untouched — the claim is still Verified', 'Verified',
    (string)$db->query('SELECT Status FROM matches_ WHERE Match_ID = ' . $mid)->fetchColumn());
T::eq('1.6 opening the case is idempotent', null, $custody->openCase($mid));
T::eq('1.7 so there is exactly one case for the match', 1,
    (int)$db->query('SELECT COUNT(*) FROM custody WHERE Match_ID = ' . $mid)->fetchColumn());
T::eq('1.8 the reference is reproducible from the match id alone',
    (string)$case['Reference'], CustodyService::reference($mid, (string)$case['Created_At']));

// ===========================================================================
// 2. Who may act — the role, and the conflict of interest
// ===========================================================================
$cid = (int)$case['Custody_ID'];
$detail = $custody->caseDetail($cid);

T::eq('2.1 a student may not receive an item',   'not_officer', $custody->receive($cid, userRow($db, CLAIMANT))['result']);
T::eq('2.2 nor may the finder',                  'not_officer', $custody->receive($cid, userRow($db, FINDER))['result']);
T::eq('2.3 nor an unrelated student',            'not_officer', $custody->receive($cid, userRow($db, STRANGER))['result']);
T::eq('2.4 an officer may',                      'ok',          $custody->receive($cid, userRow($db, OFFICER))['result']);
T::eq('2.5 refuseReason names the role problem', 'not_officer',  $custody->refuseReason($detail, userRow($db, STRANGER)));
T::eq('2.6 and passes a genuine officer',        '',             $custody->refuseReason($detail, userRow($db, OFFICER)));
T::eq('2.7 an administrator may act too (they grant the role and must be able to unstick a case)',
    '', $custody->refuseReason($detail, userRow($db, ADMIN)));

// An officer who is a participant must hand the case to a colleague.
[$db2, $cu2, $h2, $mid2, $case2] = newCase();
$db2->exec('UPDATE users SET Role = \'Security\' WHERE User_ID = ' . CLAIMANT);
$d2 = $cu2->caseDetail((int)$case2['Custody_ID']);
T::eq('2.8 an officer may not process a case in which they are the claimant',
    'own_case', $cu2->refuseReason($d2, userRow($db2, CLAIMANT)));
T::eq('2.9 nor one in which they are the finder', 'own_case', (function (PDO $db, CustodyService $c, array $d): string {
    $db->exec('UPDATE users SET Role = \'Security\' WHERE User_ID = ' . FINDER);
    return $c->refuseReason($d, pdo_row_on($db, 'SELECT User_ID, Role FROM users WHERE User_ID = ' . FINDER));
})($db2, $cu2, $d2));
T::eq('2.10 and the transition itself refuses, not only the check',
    'own_case', $cu2->receive((int)$case2['Custody_ID'], userRow($db2, CLAIMANT))['result']);

// Nobody can register themselves as an officer.
//
// UPDATED for the unified signup. This group used to pass 'Security' as register()'s fourth
// argument and assert the role was "forced back" to Student — which was true, and depended on
// an allow-list inside register(). The requirement changed: there is no role parameter any
// more, so the protection is no longer a check that could be edited away but the absence of
// the thing being checked. The assertions below are deliberately STRONGER than the ones they
// replace: 2.11a proves the parameter does not exist, and 2.12/2.13 prove that calling with an
// extra argument anyway — which PHP permits for a user-defined function, and which is exactly
// how old code would keep calling this — still produces an ordinary account.
$db3 = fresh_db();
$auth = new Auth($db3);
T::eq('2.11a register() takes no role parameter at all', 3,
    (new ReflectionMethod(Auth::class, 'register'))->getNumberOfParameters());
// @phpstan-ignore-next-line  — the extra argument is the point of the test.
$r = $auth->register('Imposter', 'imposter@meu.edu.jo', 'Passw0rd!', 'Security');
T::check('2.11 registration succeeded', $r['ok'] === true);
T::eq('2.12 and the account is ordinary — a role argument is not read, it is not there', 'Student',
    (string)$db3->query('SELECT Role FROM users WHERE Email = \'imposter@meu.edu.jo\'')->fetchColumn());
T::eq('2.13 the same for Admin', 'Student', (function (PDO $db): string {
    (new Auth($db))->register('Imposter2', 'imposter2@meu.edu.jo', 'Passw0rd!', 'Admin');
    return (string)$db->query('SELECT Role FROM users WHERE Email = \'imposter2@meu.edu.jo\'')->fetchColumn();
})($db3));

// ===========================================================================
// 3. Deposit
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];
$res = $custody->receive($cid, userRow($db, OFFICER), 'small box, no damage');
T::eq('3.1 an officer records the deposit', 'ok', $res['result']);
$after = $custody->byId($cid);
T::eq('3.2 custody becomes Received',          'Received', (string)$after['Status']);
T::eq('3.3 the receiving officer is recorded', OFFICER,    (int)$after['Received_By']);
T::check('3.4 the date and time are recorded', $after['Received_At'] !== null);
T::eq('3.5 the administrative note is kept',   'small box, no damage', (string)$after['Receive_Note']);

// A second deposit must not be recordable: the audit trail would claim it arrived twice.
$dup = $custody->receive($cid, userRow($db, OFFICER2));
T::eq('3.6 a duplicate deposit is refused', 'already_received', $dup['result']);
T::eq('3.7 and does not change who received it', OFFICER, (int)$custody->byId($cid)['Received_By']);
T::eq('3.8 exactly one RECEIVED event was written', 1,
    (int)$db->query("SELECT COUNT(*) FROM custody_events WHERE Custody_ID = $cid AND Action = 'RECEIVED'")->fetchColumn());

// ===========================================================================
// 4. Collection — identity first, then release
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];

T::eq('4.1 an item that was never deposited cannot be released', 'not_received',
    $custody->release($cid, userRow($db, OFFICER))['result']);
T::eq('4.2 nor can identity be verified before it arrives', 'not_received',
    $custody->verifyIdentity($cid, userRow($db, OFFICER))['result']);
T::eq('4.3 custody is unchanged by those attempts', 'Awaiting_Deposit', (string)$custody->byId($cid)['Status']);

$custody->receive($cid, userRow($db, OFFICER));
T::eq('4.4 releasing without checking the claimant\'s ID is refused', 'identity_not_verified',
    $custody->release($cid, userRow($db, OFFICER))['result']);
T::eq('4.5 and the item is still held', 'Received', (string)$custody->byId($cid)['Status']);

T::eq('4.6 the officer records the in-person ID check', 'ok',
    $custody->verifyIdentity($cid, userRow($db, OFFICER))['result']);
$v = $custody->byId($cid);
T::check('4.7 the check is timestamped',     $v['Identity_Verified_At'] !== null);
T::eq('4.8 and attributed to the officer',   OFFICER, (int)$v['Identity_Verified_By']);
T::eq('4.9 verifying twice is refused',      'already_verified',
    $custody->verifyIdentity($cid, userRow($db, OFFICER2))['result']);

T::eq('4.10 now the release is accepted', 'ok',
    $custody->release($cid, userRow($db, OFFICER2), 'handed over at the desk')['result']);
$rel = $custody->byId($cid);
T::eq('4.11 custody becomes Released',     'Released', (string)$rel['Status']);
T::eq('4.12 the releasing officer is recorded, and may differ from the one who received it',
    OFFICER2, (int)$rel['Released_By']);
T::check('4.13 the release is timestamped', $rel['Released_At'] !== null);

// A release is never repeated. This is the irreversible step.
T::eq('4.14 a second release is refused', 'already_released',
    $custody->release($cid, userRow($db, OFFICER))['result']);
T::eq('4.15 and the first release stands untouched', OFFICER2, (int)$custody->byId($cid)['Released_By']);
T::eq('4.16 exactly one RELEASED event exists', 1,
    (int)$db->query("SELECT COUNT(*) FROM custody_events WHERE Custody_ID = $cid AND Action = 'RELEASED'")->fetchColumn());
T::eq('4.17 a deposit cannot be recorded after a release either', 'already_released',
    $custody->receive($cid, userRow($db, OFFICER))['result']);

// The database refuses the invalid combination on its own, independently of the service.
T::check('4.18 the schema itself refuses a release with no deposit', (function (PDO $db): bool {
    try {
        $db->exec("INSERT INTO custody (Match_ID, Reference, Status, Released_At)
                   VALUES (99999, 'MEU-LF-2026-099999', 'Released', '2026-01-01 00:00:00')");
        return false;                     // it was accepted — the constraint is not doing its job
    } catch (PDOException) {
        return true;
    }
})($db));

// ===========================================================================
// 5. The gate: no completion without Campus Security
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];

T::eq('5.1 the finder cannot confirm before the item is deposited', 'awaiting_security',
    $h->confirm($mid, FINDER, 1000)['result']);
T::eq('5.2 nor can the claimant', 'awaiting_security', $h->confirm($mid, CLAIMANT, 1000)['result']);
T::eq('5.3 BOTH of them confirming still completes nothing', 'awaiting_security',
    $h->confirm($mid, CLAIMANT, 1001)['result']);
T::eq('5.4 no handover attempt was even created', 0,
    (int)$db->query('SELECT COUNT(*) FROM handover_attempts WHERE Match_ID = ' . $mid)->fetchColumn());
T::eq('5.5 and the report is still only Matched', 'Matched',
    (string)$db->query('SELECT Status FROM reports WHERE Report_ID = 502')->fetchColumn());

$custody->receive($cid, userRow($db, OFFICER));
T::eq('5.6 a deposit alone does not open the gate', 'awaiting_security', $h->confirm($mid, FINDER, 1002)['result']);
$custody->verifyIdentity($cid, userRow($db, OFFICER));
T::eq('5.7 nor does the identity check', 'awaiting_security', $h->confirm($mid, FINDER, 1003)['result']);
$custody->release($cid, userRow($db, OFFICER));
T::eq('5.8 only the recorded RELEASE opens it', 'first_recorded', $h->confirm($mid, FINDER, 1004)['result']);
T::eq('5.9 and the second participant then completes the case', 'completed',
    $h->confirm($mid, CLAIMANT, 1005)['result']);
T::eq('5.10 the report reaches Completed', 'Completed',
    (string)$db->query('SELECT Status FROM reports WHERE Report_ID = 502')->fetchColumn());

// The gate cannot be disabled by constructing the service without the dependency.
[$db6, , , $mid6] = newCase();
$bare = new HandoverService($db6);          // no CustodyService passed
T::eq('5.11 a HandoverService built with no custody service still enforces the gate',
    'awaiting_security', $bare->confirm($mid6, FINDER, 1000)['result']);

// ===========================================================================
// 6. The one-hour window, unchanged, measured from the FIRST confirmation
// ===========================================================================
/** A case released by security and ready for its two confirmations. */
function released(): array
{
    [$db, $custody, $h, $mid, $case] = newCase();
    $cid = (int)$case['Custody_ID'];
    $custody->receive($cid, userRow($db, OFFICER));
    $custody->verifyIdentity($cid, userRow($db, OFFICER));
    $custody->release($cid, userRow($db, OFFICER));
    return [$db, $custody, $h, $mid, $cid];
}
$T0 = strtotime('2026-07-01 10:00:00 UTC');

[$db, , $h, $mid] = released();
$h->confirm($mid, FINDER, $T0);
T::eq('6.1 the second confirmation at 3599 s completes the case', 'completed',
    $h->confirm($mid, CLAIMANT, $T0 + 3599)['result']);

[$db, , $h, $mid] = released();
$h->confirm($mid, FINDER, $T0);
T::eq('6.2 at exactly 3600 s it still completes — the window is inclusive', 'completed',
    $h->confirm($mid, CLAIMANT, $T0 + 3600)['result']);

[$db, , $h, $mid] = released();
$h->confirm($mid, FINDER, $T0);
T::eq('6.3 at 3601 s the window has expired and a fresh attempt starts', 'expired_retry',
    $h->confirm($mid, CLAIMANT, $T0 + 3601)['result']);
T::eq('6.4 the expired attempt is recorded as Expired', 'Expired',
    (string)$db->query("SELECT Status FROM handover_attempts WHERE Match_ID = $mid AND Attempt_No = 1")->fetchColumn());
T::eq('6.5 the retry can then complete normally', 'completed',
    $h->confirm($mid, FINDER, $T0 + 3700)['result']);

// An expired window must never cause a second PHYSICAL handover.
[$db, $custody, $h, $mid, $cid] = released();
$h->confirm($mid, FINDER, $T0);
$h->confirm($mid, CLAIMANT, $T0 + 4000);        // expired -> fresh attempt
$h->confirm($mid, FINDER, $T0 + 4100);          // completes the retry
T::eq('6.6 an expired confirmation window never produces a second release', 'Released',
    (string)$custody->byId($cid)['Status']);
T::eq('6.7 and still exactly one RELEASED event', 1,
    (int)$db->query("SELECT COUNT(*) FROM custody_events WHERE Custody_ID = $cid AND Action = 'RELEASED'")->fetchColumn());
T::eq('6.8 the item is not released again on request either', 'already_released',
    $custody->release($cid, userRow($db, OFFICER))['result']);

// ===========================================================================
// 7. Two officers acting at the same moment
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];
$a = $custody->receive($cid, userRow($db, OFFICER));
$b = $custody->receive($cid, userRow($db, OFFICER2));
T::check('7.1 of two deposits, exactly one succeeds',
    ($a['result'] === 'ok') !== ($b['result'] === 'ok'), "{$a['result']} / {$b['result']}");
$custody->verifyIdentity($cid, userRow($db, OFFICER));
$c1 = $custody->release($cid, userRow($db, OFFICER));
$c2 = $custody->release($cid, userRow($db, OFFICER2));
T::check('7.2 of two releases, exactly one succeeds',
    ($c1['result'] === 'ok') !== ($c2['result'] === 'ok'), "{$c1['result']} / {$c2['result']}");
T::eq('7.3 one deposit event and one release event in the audit trail', [1, 1], [
    (int)$db->query("SELECT COUNT(*) FROM custody_events WHERE Custody_ID = $cid AND Action='RECEIVED'")->fetchColumn(),
    (int)$db->query("SELECT COUNT(*) FROM custody_events WHERE Custody_ID = $cid AND Action='RELEASED'")->fetchColumn(),
]);

// ===========================================================================
// 8. The derived stage
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];
// Section 8 confirms at the REAL clock, not the simulated $T0 used for the window
// tests. stage() is read through HandoverService::status(), which expires an attempt
// lazily against time() — so a confirmation stamped months in the past would be swept
// away by the very call that asks what stage the case is at, and the stage would read
// 'confirming' forever. The window arithmetic is section 6's job; this section is about
// the derived stage, so it keeps one clock.
$NOW = time();
$stageKey = static fn(CustodyService $c, HandoverService $h, int $mid): string
    => $c->stage($mid, $h->status($mid))['key'];

T::eq('8.1 awaiting deposit',       'awaiting_deposit', $stageKey($custody, $h, $mid));
T::eq('8.2 the finder must act',    'finder',  $custody->stage($mid, $h->status($mid))['actor']);
T::check('8.3 and it happens at Campus Security', $custody->stage($mid, $h->status($mid))['at_security']);
$custody->receive($cid, userRow($db, OFFICER));
T::eq('8.4 received by security',   'received', $stageKey($custody, $h, $mid));
T::eq('8.5 now the claimant must act', 'claimant', $custody->stage($mid, $h->status($mid))['actor']);
$custody->verifyIdentity($cid, userRow($db, OFFICER));
T::eq('8.6 an identity check does not advance the stage — the item is still held',
    'received', $stageKey($custody, $h, $mid));
$custody->release($cid, userRow($db, OFFICER));
T::eq('8.7 released, awaiting the two confirmations', 'confirming', $stageKey($custody, $h, $mid));
T::eq('8.8 both of them must act now', 'both', $custody->stage($mid, $h->status($mid))['actor']);
$h->confirm($mid, FINDER, $NOW);
T::eq('8.9 one confirmation is still the confirming stage', 'confirming', $stageKey($custody, $h, $mid));
$h->confirm($mid, CLAIMANT, $NOW + 10);
T::eq('8.10 both confirmations complete it', 'completed', $stageKey($custody, $h, $mid));
T::eq('8.11 and nothing more is required', 'none', $custody->stage($mid, $h->status($mid))['actor']);

// A dispute is shown ALONGSIDE the stage, not instead of it: the item is still
// physically wherever it is, and hiding that would help nobody.
[$db, $custody, $h, $mid, $case] = newCase();
$db->prepare('INSERT INTO disputes (Match_ID, Raised_By_User_ID, Description, Status) VALUES (:m, :u, :d, \'Open\')')
   ->execute([':m' => $mid, ':u' => CLAIMANT, ':d' => 'The item is not mine after all.']);
$st = $custody->stage($mid, $h->status($mid));
T::check('8.12 an open dispute is flagged', $st['disputed'] === true);
T::eq('8.13 while the real physical stage is still reported', 'awaiting_deposit', $st['key']);
T::eq('8.14 together with the dispute status', 'Open', $st['dispute_status']);

// ===========================================================================
// 9. Notifications
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];
$notify = new NotificationService($db);
$kinds = static fn(PDO $db, int $uid): array => array_column(
    $db->query("SELECT Body_Key FROM notifications WHERE User_ID = $uid ORDER BY Notification_ID")->fetchAll(),
    'Body_Key');

T::check('9.1 verifying ownership notifies the finder to deposit the item',
    in_array('notify.deposit_required', $kinds($db, FINDER), true), implode(',', $kinds($db, FINDER)));
T::check('9.2 and tells the claimant to wait',
    in_array('notify.await_deposit', $kinds($db, CLAIMANT), true), implode(',', $kinds($db, CLAIMANT)));
$custody->receive($cid, userRow($db, OFFICER));
T::check('9.3 the deposit tells the claimant it is ready for collection',
    in_array('notify.item_received', $kinds($db, CLAIMANT), true), implode(',', $kinds($db, CLAIMANT)));
T::check('9.4 and confirms to the finder that it arrived',
    in_array('notify.deposit_recorded', $kinds($db, FINDER), true), implode(',', $kinds($db, FINDER)));
$custody->verifyIdentity($cid, userRow($db, OFFICER));
$custody->release($cid, userRow($db, OFFICER));
T::check('9.5 the release notifies both participants',
    in_array('notify.released', $kinds($db, CLAIMANT), true)
    && in_array('notify.released', $kinds($db, FINDER), true));
T::check('9.6 an unrelated student is notified of nothing', $kinds($db, STRANGER) === []);
T::check('9.7 unread counts are per user', $notify->unreadCount(CLAIMANT) > 0 && $notify->unreadCount(STRANGER) === 0);
$notify->markAllRead(CLAIMANT);
T::eq('9.8 marking read clears only that user\'s notifications', 0, $notify->unreadCount(CLAIMANT));
T::check('9.9 the finder\'s are untouched', $notify->unreadCount(FINDER) > 0);

// The message is stored as a key, so it renders in whichever language is being read.
set_lang('en');
$en = $notify->recent(FINDER, 5);
set_lang('ar');
$ar = $notify->recent(FINDER, 5);
set_lang('en');
T::check('9.10 the same notification renders in English and in Arabic',
    $en !== [] && $ar !== [] && $en[0]['text'] !== $ar[0]['text'],
    ($en[0]['text'] ?? '') . ' || ' . ($ar[0]['text'] ?? ''));
T::check('9.11 and neither rendering leaves a raw key or placeholder on the page',
    !preg_match('/notify\.|:ref|:office/', ($en[0]['text'] ?? '') . ($ar[0]['text'] ?? '')),
    ($en[0]['text'] ?? ''));

// ===========================================================================
// 10. The audit trail
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];
$custody->receive($cid, userRow($db, OFFICER), 'boxed');
$custody->verifyIdentity($cid, userRow($db, OFFICER2));
$custody->release($cid, userRow($db, OFFICER), 'collected');
$events = $custody->events($cid);

T::eq('10.1 four events were recorded', 4, count($events));
T::eq('10.2 in workflow order', ['CASE_OPENED', 'RECEIVED', 'IDENTITY_VERIFIED', 'RELEASED'],
    array_column($events, 'Action'));
T::eq('10.3 each records the status it moved to',
    ['Awaiting_Deposit', 'Received', 'Received', 'Released'], array_column($events, 'To_Status'));
T::eq('10.4 the receiving officer is attributed', OFFICER,  (int)$events[1]['Actor_ID']);
T::eq('10.5 the identity check is attributed to the officer who made it', OFFICER2, (int)$events[2]['Actor_ID']);
T::eq('10.6 the note is preserved', 'boxed', (string)$events[1]['Note']);
T::check('10.7 every event is timestamped', (function (array $e): bool {
    foreach ($e as $x) { if (trim((string)$x['Created_At']) === '') { return false; } }
    return true;
})($events));
// Append-only: the application contains no statement that edits or deletes one.
$src = '';
foreach (glob(dirname(__DIR__) . '/src/**/*.php') as $f) { $src .= file_get_contents($f); }
foreach (glob(dirname(__DIR__) . '/src/*.php') as $f) { $src .= file_get_contents($f); }
T::check('10.8 nothing in the application updates a custody event',
    !preg_match('/UPDATE\s+custody_events/i', $src));
T::check('10.9 and nothing deletes one', !preg_match('/DELETE\s+FROM\s+custody_events/i', $src));
T::check('10.10 nor is a completed handover\'s custody row editable by a user route',
    !preg_match('/UPDATE\s+custody\s+SET[^;]*Released_At\s*=\s*NULL/i', $src));

// ===========================================================================
// 11. Finding a case by its reference
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$ref = (string)$case['Reference'];
T::eq('11.1 the exact reference finds the case', (int)$case['Custody_ID'],
    (int)$custody->byReference($ref)['Custody_ID']);
T::eq('11.2 lower case works',       (int)$case['Custody_ID'], (int)$custody->byReference(strtolower($ref))['Custody_ID']);
T::eq('11.3 so does it without dashes', (int)$case['Custody_ID'],
    (int)$custody->byReference(str_replace('-', '', $ref))['Custody_ID']);
T::eq('11.4 and with spaces, as read off a slip', (int)$case['Custody_ID'],
    (int)$custody->byReference(str_replace('-', ' ', $ref))['Custody_ID']);
T::eq('11.5 an unknown reference finds nothing', null, $custody->byReference('MEU-LF-2026-999999'));
T::eq('11.6 so does an empty one',               null, $custody->byReference('   '));
// The reference is an index, not a credential: knowing it grants nothing.
T::eq('11.7 knowing the reference does not let a stranger act on the case', 'not_officer',
    $custody->receive((int)$custody->byReference($ref)['Custody_ID'], userRow($db, STRANGER))['result']);

// ===========================================================================
// 12. What an officer must NOT be able to see
// ===========================================================================
$detail = $custody->caseDetail((int)$case['Custody_ID']);
T::check('12.1 a case carries no secret ownership clue', !array_key_exists('Secret_Clue', $detail));
T::check('12.2 nor the clue prompt',                     !array_key_exists('Clue_Prompt', $detail));
T::check('12.3 nor any password hash',                   !array_key_exists('Password_Hash', $detail));
$codeOf = static function (string $path): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $tok) {
        if (is_array($tok)) {
            if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
            $out .= $tok[1];
        } else { $out .= $tok; }
    }
    return $out;
};
$custodyCode = $codeOf(dirname(__DIR__) . '/src/services/CustodyService.php')
             . $codeOf(dirname(__DIR__) . '/src/controllers/security_ctl.php');
foreach (['found_item_security', 'Secret_Clue', 'Clue_Prompt', 'Password_Hash', 'messages'] as $forbidden) {
    T::check("12.4 the custody code never names `$forbidden`", stripos($custodyCode, $forbidden) === false);
}
T::check('12.5 the custody service never calls the ownership rule',
    !str_contains($custodyCode, 'clueMatches') && !str_contains($custodyCode, 'verifyOwnership'));
// A dashboard queue must not leak another student's details beyond the two names needed.
$dash = $custody->dashboard();
T::check('12.6 a dashboard row carries no clue', (function (array $d): bool {
    foreach (array_merge($d['awaiting'], $d['held'], $d['released']) as $row) {
        if (array_key_exists('Secret_Clue', $row) || array_key_exists('Password_Hash', $row)) { return false; }
    }
    return true;
})($dash));

// ===========================================================================
// 13. The dashboard queues
// ===========================================================================
[$db, $custody, $h, $mid, $case] = newCase();
$cid = (int)$case['Custody_ID'];
$d = $custody->dashboard();
T::eq('13.1 a new case appears in the awaiting-deposit queue', 1, $d['counts']['awaiting']);
T::eq('13.2 and nowhere else',                                 0, $d['counts']['held']);
$custody->receive($cid, userRow($db, OFFICER));
$d = $custody->dashboard();
T::eq('13.3 after the deposit it is held',   1, $d['counts']['held']);
T::eq('13.4 and awaiting its identity check', 1, $d['counts']['ready']);
T::eq('13.5 and no longer awaiting deposit', 0, $d['counts']['awaiting']);
$custody->verifyIdentity($cid, userRow($db, OFFICER));
$custody->release($cid, userRow($db, OFFICER));
$d = $custody->dashboard();
T::eq('13.6 after the release it is held no longer', 0, $d['counts']['held']);
T::eq('13.7 and counts as released today',           1, $d['counts']['released_today']);
T::check('13.8 it needs attention until both participants confirm', $d['counts']['attention'] >= 1);
$h->confirm($mid, FINDER, time());
$h->confirm($mid, CLAIMANT, time() + 10);
$d = $custody->dashboard();
T::eq('13.9 once confirmed it is a completed handover', 1, $d['counts']['completed']);
T::eq('13.10 and needs attention no more',              0, $d['counts']['attention']);

// History and its filters.
T::eq('13.11 history returns the case',        1, count($custody->history()));
T::eq('13.12 filtered by status',              1, count($custody->history('Released')));
T::eq('13.13 a status with no cases is empty', 0, count($custody->history('Awaiting_Deposit')));
T::eq('13.14 a date range before the case is empty', 0, count($custody->history('', '2020-01-01', '2020-12-31')));
T::check('13.15 a range containing it is not', count($custody->history('', '2020-01-01', '2099-12-31')) === 1);

// ---------------------------------------------------------------------------
// 14. EVERY Campus Security action applies the conflict-of-interest rule.
//
//     refuseReason() returns 'own_case' when the acting officer is the finder or the
//     claimant, and security_case_or_fail() is the controller-side guard that applies it.
//     Three of the four security actions called that guard; ctl_security_issue() wrote its
//     own 404 check instead and skipped the conflict half — so an officer correctly refused
//     at receive, verify and release could still file a "[Security issue]" dispute into the
//     administrator's queue about their own case, carrying the authority of the role they
//     had just been disqualified from using.
//
//     Checked over the token stream, so a comment naming the guard cannot satisfy it.
// ---------------------------------------------------------------------------
$secSrc = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/security_ctl.php');
$secCode = '';
foreach (token_get_all($secSrc) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    $secCode .= is_array($tok) ? $tok[1] : $tok;
}
$unguarded = [];
$actions = 0;
if (preg_match_all('/function\s+(ctl_security_\w+)\s*\([^)]*\)\s*:\s*void\s*\{/', $secCode, $m, PREG_OFFSET_CAPTURE)) {
    foreach ($m[1] as $i => $fn) {
        $start = $m[0][$i][1];
        $end   = ($i + 1 < count($m[0])) ? $m[0][$i + 1][1] : strlen($secCode);
        $body  = substr($secCode, $start, $end - $start);
        // Only the actions that CHANGE something, which is what the rule governs.
        if (!preg_match('/Csrf::check\(\)/', $body)) {
            continue;
        }
        $actions++;
        if (!str_contains($body, 'security_case_or_fail(')) {
            $unguarded[] = $fn[0];
        }
    }
}
T::check('14.1 the scan found the security actions', $actions >= 4, $actions . ' action(s)');
T::eq('14.2 every state-changing security action applies the conflict guard', [], $unguarded);
T::check('14.3 and the guard really is the one that calls refuseReason()',
    (bool)preg_match('/function\s+security_case_or_fail\b[\s\S]*?refuseReason\(/', $secCode));
// Plain substring checks over the comment-stripped source. The first version used a
// DOUBLE-quoted PHP pattern in which "\$uid" is an escaped dollar, so the regex engine saw a
// bare $ — the end-of-string anchor — and could never match the line sitting right there.
$custodyCode = '';
foreach (token_get_all((string)file_get_contents(dirname(__DIR__) . '/src/services/CustodyService.php')) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    $custodyCode .= is_array($tok) ? $tok[1] : $tok;
}
T::check('14.4 refuseReason() compares the actor against the claimant',
    str_contains($custodyCode, '$uid === (int)$case[\'Claimant_ID\']'));
T::check('14.5 and against the finder',
    str_contains($custodyCode, '$uid === (int)$case[\'Finder_ID\']'));
T::check('14.6 and returns own_case when either matches',
    str_contains($custodyCode, "return 'own_case';"));

T::summary('custody');
exit(T::$fail === 0 ? 0 : 1);
