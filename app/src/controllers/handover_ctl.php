<?php
/** Handover controllers: status view, confirm. Only verified participants. */
declare(strict_types=1);

function handover_guard(int $matchId, array $u): array
{
    $p = match_parties($matchId);
    if (!$p || $p['Status'] !== 'Verified') {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('error.handover_unavailable')]);
        exit;
    }
    if (!in_array((int)$u['User_ID'], [(int)$p['Claimant_ID'], (int)$p['Owner_ID']], true)) {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('error.handover_not_participant')]);
        exit;
    }
    return $p;
}

function ctl_handover(): void
{
    $u = require_login();
    $matchId = (int)get('match_id');
    $p = handover_guard($matchId, $u);
    $status = app()->handover->status($matchId);
    $otherId = (int)$u['User_ID'] === (int)$p['Claimant_ID'] ? (int)$p['Owner_ID'] : (int)$p['Claimant_ID'];
    $otherName = (string)pdo_one('SELECT Full_Name FROM users WHERE User_ID=:u', [':u' => $otherId]);
    // The page says different things to the two participants — the finder deposits the
    // item, the claimant collects it — so it needs to know which of them is reading.
    $isFinder = (int)$u['User_ID'] === (int)$p['Owner_ID'];
    $case = app()->custody->byMatch($matchId);
    // Both name columns are selected and ref_name() picks the right one, exactly as
    // every other screen does — building the choice into the SQL would put a display
    // decision in the data layer and make it impossible to switch language per request.
    $locRow = pdo_row(
        'SELECT l.Name, l.Name_Ar FROM reports r JOIN locations l ON l.Location_ID = r.Location_ID
          WHERE r.Report_ID = :r',
        [':r' => (int)$p['Found_Report_ID']]
    );
    $foundAt = $locRow === null ? '' : ref_name($locRow);
    render('handover', [
        'match'      => ['Match_ID' => $matchId, 'Title' => $p['Title']],
        'status'     => $status,
        'other_name' => $otherName,
        'case'       => $case,
        'stage'      => app()->custody->stage($matchId, $status),
        'is_finder'  => $isFinder,
        'found_at'   => $foundAt,
    ]);
}

function ctl_handover_confirm(): void
{
    $u = require_login();
    Csrf::check();
    $matchId = (int)get('match_id');
    handover_guard($matchId, $u);
    $res = app()->handover->confirm($matchId, (int)$u['User_ID']);
    $map = [
        'first_recorded' => ['success', t('handover.first_recorded')],
        'completed'      => ['success', t('handover.completed')],
        'duplicate'      => ['secondary', t('handover.duplicate')],
        'expired_retry'  => ['warning', t('handover.expired_retry')],
        'not_participant'=> ['danger', t('handover.not_participant')],
        'not_verified'   => ['danger', t('handover.not_verified')],
        'already_completed' => ['secondary', t('handover.already_completed')],
        // The supervised-handover gate: the item has not left the security office yet.
        'awaiting_security' => ['warning', t('handover.awaiting_security')],
    ];
    [$type, $msg] = $map[$res['result']] ?? ['secondary', t('handover.processed')];
    flash($type, $msg);
    redirect(url('handover', ['match_id' => $matchId]));
}
