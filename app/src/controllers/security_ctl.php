<?php
/**
 * MEU Campus Security officer pages (FR-23 … FR-28).
 *
 * Every handler here begins with require_security(), and every state-changing handler
 * then calls Csrf::check(). The authorisation that actually matters, though, is one
 * level further in: CustodyService refuses an officer who is the finder or the claimant
 * of the case they are trying to process, and re-checks the role inside the same
 * transaction that performs the transition. A controller guard alone would be a guard
 * that a future route could forget.
 *
 * What an officer is NOT given here: any route to a private conversation, to a secret
 * ownership clue, or to user administration. The queries in CustodyService select the
 * item, the two names and the custody record — the clue table is never joined.
 */
declare(strict_types=1);

/** Load a case for an officer action, or fail with the right message. */
function security_case_or_fail(int $custodyId, array $officer): array
{
    $case = app()->custody->caseDetail($custodyId);
    if ($case === null) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('error.case_not_found')]);
        exit;
    }
    $refusal = app()->custody->refuseReason($case, $officer);
    if ($refusal !== '') {
        http_response_code(403);
        render('error', [
            'code' => 403,
            'message' => $refusal === 'own_case' ? t('error.own_case') : t('error.security_only'),
        ]);
        exit;
    }
    return $case;
}

/** Map a CustodyService result to a flash message. */
function security_flash(string $result, string $okKey): void
{
    $map = [
        'ok'                    => ['success', $okKey],
        'already_received'      => ['secondary', 'security.msg.already_received'],
        'already_released'      => ['secondary', 'security.msg.already_released'],
        'already_verified'      => ['secondary', 'security.msg.already_verified'],
        'not_received'          => ['danger',   'security.msg.not_received'],
        'identity_not_verified' => ['danger',   'security.msg.identity_required'],
        'own_case'              => ['danger',   'security.msg.own_case'],
        'not_officer'           => ['danger',   'security.msg.not_officer'],
        'not_found'             => ['danger',   'error.case_not_found'],
    ];
    [$type, $key] = $map[$result] ?? ['secondary', 'security.msg.processed'];
    flash($type, t($key));
}

// ---------------------------------------------------------------- dashboard

function ctl_security_dashboard(): void
{
    $u = require_security();
    $ref = trim((string)get('ref'));
    $found = null;
    if ($ref !== '') {
        $found = app()->custody->byReference($ref);
        if ($found === null) {
            flash('warning', t('security.msg.ref_not_found', ['ref' => $ref]));
        } else {
            redirect(url('security/case', ['id' => (int)$found['Custody_ID']]));
        }
    }
    render('security_dashboard', [
        'officer' => $u,
        'data'    => app()->custody->dashboard(),
        'ref'     => $ref,
    ]);
}

// ---------------------------------------------------------------- one case

function ctl_security_case(): void
{
    $u = require_security();
    $id = (int)get('id');
    $case = app()->custody->caseDetail($id);
    if ($case === null) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('error.case_not_found')]);
        exit;
    }
    // A case the officer may not act on is still VISIBLE to them — they can see that it
    // exists and who is handling it — but every action button is withheld and the server
    // refuses the action anyway. Hiding it entirely would make a stuck case unexplainable.
    $refusal = app()->custody->refuseReason($case, $u);
    render('security_case', [
        'officer'  => $u,
        'case'     => $case,
        'events'   => app()->custody->events($id),
        'refusal'  => $refusal,
        'handover' => app()->handover->status((int)$case['Match_ID']),
    ]);
}

// ---------------------------------------------------------------- actions

function ctl_security_receive(): void
{
    $u = require_security();
    Csrf::check();
    $id = (int)post('custody_id');
    security_case_or_fail($id, $u);
    $res = app()->custody->receive($id, $u, trim((string)post('note')));
    security_flash($res['result'], 'security.msg.received');
    redirect(url('security/case', ['id' => $id]));
}

function ctl_security_verify(): void
{
    $u = require_security();
    Csrf::check();
    $id = (int)post('custody_id');
    security_case_or_fail($id, $u);
    $res = app()->custody->verifyIdentity($id, $u);
    security_flash($res['result'], 'security.msg.identity_verified');
    redirect(url('security/case', ['id' => $id]));
}

function ctl_security_release(): void
{
    $u = require_security();
    Csrf::check();
    $id = (int)post('custody_id');
    security_case_or_fail($id, $u);
    $res = app()->custody->release($id, $u, trim((string)post('note')));
    security_flash($res['result'], 'security.msg.released');
    redirect(url('security/case', ['id' => $id]));
}

// ---------------------------------------------------------------- history

function ctl_security_history(): void
{
    $u = require_security();
    $status = (string)get('status');
    $from = (string)get('from');
    $to = (string)get('to');
    render('security_history', [
        'officer' => $u,
        'rows'    => app()->custody->history($status, $from, $to),
        'filters' => ['status' => $status, 'from' => $from, 'to' => $to],
    ]);
}

// ---------------------------------------------------------------- raise an issue

/**
 * An officer reporting a problem to the administrator.
 *
 * It creates an ordinary dispute, so it lands in the administrator's existing queue and
 * inherits the audit trail and the decision rules already built for disputes, rather
 * than inventing a second, parallel escalation path that nobody would monitor.
 */
function ctl_security_issue(): void
{
    $u = require_security();
    Csrf::check();
    $id = (int)post('custody_id');
    // security_case_or_fail(), the same guard the other three actions use, rather than the
    // 404 check alone. It also applies CustodyService::refuseReason(), which is the
    // conflict-of-interest rule: an officer may not act on a case in which they are the
    // finder or the claimant. This route had only the 404 half, so an officer who WAS a
    // party — correctly refused at receive, verify and release — could still file a
    // "[Security issue]" dispute into the administrator's queue about their own case,
    // carrying the authority of the role they were disqualified from using.
    $case = security_case_or_fail($id, $u);
    $text = trim((string)post('description'));
    if ($text === '' || mb_strlen($text) > 1000) {
        flash('danger', t('val.dispute_text'));
        redirect(url('security/case', ['id' => $id]));
    }
    db()->prepare(
        'INSERT INTO disputes (Match_ID, Report_ID, Raised_By_User_ID, Description, Status)
         VALUES (:m, :r, :u, :d, \'Open\')'
    )->execute([
        ':m' => (int)$case['Match_ID'],
        ':r' => (int)$case['Found_Report_ID'],
        ':u' => (int)$u['User_ID'],
        ':d' => '[' . t('security.issue_prefix') . ' ' . $case['Reference'] . '] ' . $text,
    ]);
    app()->log->write((int)$u['User_ID'], 'SECURITY_ISSUE', 'Custody', $id, (string)$case['Reference']);
    flash('success', t('security.msg.issue_raised'));
    redirect(url('security/case', ['id' => $id]));
}

// ---------------------------------------------------------------- notifications

function ctl_notifications(): void
{
    $u = require_login();
    render('notifications', [
        'items' => app()->notify->recent((int)$u['User_ID']),
    ]);
}

function ctl_notifications_read(): void
{
    $u = require_login();
    Csrf::check();
    app()->notify->markAllRead((int)$u['User_ID']);
    redirect(url('notifications'));
}
