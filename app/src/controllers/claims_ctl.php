<?php
/** Claim controllers: blind-match verification, my matches, raise dispute. */
declare(strict_types=1);

/**
 * The older claim route. Nothing in the interface posts to it any more, but it still
 * answers, so it must not be a way round the rules of the "Prove ownership" form.
 *
 * It used to call startClaim() and verifyOwnership() itself and so skipped everything
 * ResponseService::respondMine() decides first: an item somebody else had already proved
 * theirs still had answers compared against it, a blank answer cost an attempt, and the
 * response rate limit did not apply. It now hands the answer to that same method, so the
 * two routes cannot differ: the cleaning and 255-character cap of the answer, every
 * refusal and the attempt limit are the one implementation.
 */
function ctl_claim_verify(): void
{
    $u = require_login();
    Csrf::check();
    $reportId = (int)get('report_id');
    $report = pdo_row('SELECT * FROM reports WHERE Report_ID = :r', [':r' => $reportId]);
    if ($report === null || (string)$report['Report_Type'] !== 'Found') {
        flash('danger', t('val.not_found_report'));
        redirect(url('reports/view', ['id' => $reportId]));
    }

    // Link the claimant's own open Lost report when there is exactly one plausible
    // candidate, so the two reports really are joined (Figure 5.5) and both are kept
    // consistent through verification and completion.
    $lostReportId = ctype_digit((string)post('lost_report_id')) ? (int)post('lost_report_id') : null;
    if ($lostReportId === null) {
        $lostReportId = suggest_lost_report_for($reportId, (int)$u['User_ID']);
    }

    $res = app()->responses->respondMine($report, $u, [
        'message'        => '',
        'attachment_id'  => null,
        'answer'         => (string)post('answer'),
        'linked_lost_id' => $lostReportId,
    ]);
    if (!$res['ok']) {
        flash('danger', (string)$res['error']);
        redirect(url('reports/view', ['id' => $reportId]));
    }
    $map = [
        'verified'  => ['success', t('claim.verified')],
        'incorrect' => ['danger',  t('claim.incorrect', ['count' => (int)($res['attempts_left'] ?? 0)])],
        'rejected'  => ['danger',  t('claim.rejected')],
        'locked'    => ['secondary', t('claim.locked')],
        'competing' => ['warning', t('claim.competing')],
        'closed'    => ['warning', t('claim.closed')],
    ];
    [$type, $msg] = $map[$res['result']] ?? ['secondary', t('claim.unable')];
    if ($res['result'] === 'verified') {
        flash('success', $msg);
        redirect(url('chat', ['match_id' => (int)$res['match_id']]));
    }
    // Show the outcome both as an inline note on the report and as a flash, so a
    // terminal outcome (lockout, competing claim) is never lost when the inline
    // panel is no longer rendered.
    $_SESSION['_verify_feedback'][$reportId] = ['type' => $type, 'msg' => $msg];
    if (in_array($res['result'], ['rejected', 'locked', 'competing', 'closed'], true)) {
        flash($type, $msg);
    }
    redirect(url('reports/view', ['id' => $reportId]));
}

/**
 * The claimant's own open Lost report to attach to a claim, when the choice is
 * unambiguous: exactly one of their Lost reports is still open in the same category.
 * Returns null when there is no candidate or more than one (then the user picks).
 */
function suggest_lost_report_for(int $foundReportId, int $userId): ?int
{
    $rows = pdo_all(
        'SELECT l.Report_ID FROM reports l
          JOIN reports f ON f.Report_ID = :found
         WHERE l.User_ID = :uid
           AND l.Report_Type = \'Lost\'
           AND l.Status = \'Active\'
           AND l.Category_ID = f.Category_ID',
        [':found' => $foundReportId, ':uid' => $userId]
    );
    return count($rows) === 1 ? (int)$rows[0]['Report_ID'] : null;
}

function ctl_my_matches(): void
{
    $u = require_login();
    $uid = (int)$u['User_ID'];
    $asClaimant = pdo_all(
        'SELECT m.*, r.Title FROM matches_ m JOIN reports r ON r.Report_ID=m.Found_Report_ID
         WHERE m.Claimant_ID = :u ORDER BY m.Created_At DESC',
        [':u' => $uid]
    );
    $asOwner = pdo_all(
        'SELECT m.*, r.Title, usr.Full_Name AS Claimant_Name
         FROM matches_ m JOIN reports r ON r.Report_ID=m.Found_Report_ID
         JOIN users usr ON usr.User_ID=m.Claimant_ID
         WHERE r.User_ID = :u AND m.Status = \'Verified\' ORDER BY m.Verified_At DESC',
        [':u' => $uid]
    );
    // The user's own disputes, so a raised dispute and the administrator's recorded
    // outcome are both visible to the person who raised it (FR-21).
    $myDisputes = pdo_all(
        'SELECT d.*, r.Title FROM disputes d
          LEFT JOIN reports r ON r.Report_ID = d.Report_ID
         WHERE d.Raised_By_User_ID = :u ORDER BY d.Created_At DESC',
        [':u' => $uid]
    );
    render('my_matches', [
        'as_claimant'  => $asClaimant,
        'as_owner'     => $asOwner,
        'my_disputes'  => $myDisputes,
    ]);
}

function ctl_dispute_new(): void
{
    $u = require_login();
    Csrf::check();
    $matchId = ctype_digit((string)post('match_id')) ? (int)post('match_id') : null;
    $reportId = ctype_digit((string)post('report_id')) ? (int)post('report_id') : null;
    $desc = mb_substr(trim((string)post('description')), 0, 1000);
    $uid = (int)$u['User_ID'];

    if ($desc === '' || ($matchId === null && $reportId === null)) {
        flash('danger', t('msg.dispute_needs_detail'));
        redirect(url('matches/mine'));
    }

    // The subject must exist AND the person raising the dispute must be a party to it.
    // Without these checks a dispute could be filed about a stranger's case, and a
    // non-existent id raised an unhandled foreign-key error (HTTP 500).
    if ($matchId !== null) {
        $parties = match_parties($matchId);
        if ($parties === null) {
            flash('danger', t('msg.dispute_case_gone'));
            redirect(url('matches/mine'));
        }
        if (!in_array($uid, [(int)$parties['Claimant_ID'], (int)$parties['Owner_ID']], true)) {
            flash('danger', t('msg.dispute_not_yours'));
            redirect(url('matches/mine'));
        }
        // Keep the report reference consistent with the match.
        $reportId = (int)$parties['Found_Report_ID'];
    } else {
        $report = pdo_row('SELECT Report_ID, User_ID FROM reports WHERE Report_ID = :id', [':id' => $reportId]);
        if ($report === null) {
            flash('danger', t('msg.dispute_report_gone'));
            redirect(url('matches/mine'));
        }
        if ((int)$report['User_ID'] !== $uid) {
            flash('danger', t('msg.dispute_report_not_yours'));
            redirect(url('matches/mine'));
        }
    }

    // One OPEN dispute per subject per user — a double submit must not create two cases.
    // "Open" means a status the administrator has not finished with: Open or Under_Review.
    // Resolved and Dismissed are both terminal outcomes, so either one frees the user to raise
    // a new dispute if something new happens. (Blocking on `Status <> 'Resolved'` also counted a
    // Dismissed dispute, which contradicted this check's own message and the rest of the code,
    // where `open_disputes` and the resolve form both treat Open + Under_Review as the live set.)
    $already = (int)pdo_one(
        'SELECT COUNT(*) FROM disputes
          WHERE Raised_By_User_ID = :uid AND Status IN (\'Open\', \'Under_Review\')
            AND ((:mid IS NOT NULL AND Match_ID = :mid2) OR (:mid3 IS NULL AND Report_ID = :rid))',
        [':uid' => $uid, ':mid' => $matchId, ':mid2' => $matchId, ':mid3' => $matchId, ':rid' => $reportId]
    );
    if ($already > 0) {
        flash('secondary', t('msg.dispute_duplicate'));
        redirect(url('matches/mine'));
    }

    db()->prepare('INSERT INTO disputes (Match_ID, Report_ID, Raised_By_User_ID, Description) VALUES (:m,:r,:u,:d)')
        ->execute([':m' => $matchId, ':r' => $reportId, ':u' => $uid, ':d' => $desc]);
    app()->log->write($uid, 'DISPUTE_RAISED', $matchId !== null ? 'Match' : 'Report', $matchId ?? $reportId);
    flash('success', t('msg.dispute_submitted'));
    redirect(url('matches/mine'));
}

/** Shared: participant ids [claimant, owner] for a match, or null. */
function match_parties(int $matchId): ?array
{
    $row = pdo_row(
        'SELECT m.Claimant_ID, r.User_ID AS Owner_ID, m.Status, m.Found_Report_ID, r.Title
         FROM matches_ m JOIN reports r ON r.Report_ID=m.Found_Report_ID WHERE m.Match_ID = :id',
        [':id' => $matchId]
    );
    return $row ?: null;
}
