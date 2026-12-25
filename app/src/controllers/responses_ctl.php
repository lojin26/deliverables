<?php
/**
 * Interactive report responses (FR-29 … FR-34).
 *
 * Every handler begins with require_login() and every state-changing one then calls
 * Csrf::check(). The authorisation that matters is one level deeper, in ResponseService
 * and AttachmentService, so that a future route cannot forget it.
 *
 * One rule shows up repeatedly below and is worth stating once: a request that names a
 * response the caller has nothing to do with is answered exactly like a request that
 * names a response that does not exist. Otherwise the error messages become a way to
 * discover which ids are real.
 */
declare(strict_types=1);

/** The report, or a 404 page. */
function respond_report_or_404(int $reportId): array
{
    $r = pdo_row(
        'SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                l.Name AS Location, l.Name_Ar AS Location_Ar
           FROM reports r
           JOIN categories c ON c.Category_ID = r.Category_ID
           JOIN locations  l ON l.Location_ID = r.Location_ID
          WHERE r.Report_ID = :r',
        [':r' => $reportId]
    );
    if ($r === null) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('error.404')]);
        exit;
    }
    return $r;
}

// ------------------------------------------------------------------ respond

/**
 * Submit a response to a report. One handler for both directions, because the guard
 * work — logged in, CSRF, not your own report, not a duplicate, image validated — is
 * identical and only the payload differs.
 */
function ctl_report_respond(): void
{
    $u = require_login();
    Csrf::check();
    $reportId = (int)post('report_id');
    $report = respond_report_or_404($reportId);

    $refusal = app()->responses->refuseReason($report, $u);
    if ($refusal !== '') {
        flash('danger', t('respond.refuse.' . $refusal));
        redirect(url('reports/view', ['id' => $reportId]));
    }

    // The image first: if it is rejected, nothing else is written, so the person is not
    // told their response was sent when half of it was dropped.
    $attachmentId = null;
    if (isset($_FILES['image'])) {
        $up = app()->attachments->store($_FILES['image'], (int)$u['User_ID']);
        if (!$up['ok']) {
            flash('danger', (string)$up['error']);
            redirect(url('reports/view', ['id' => $reportId]));
        }
        $attachmentId = $up['attachment_id'];
    }

    $intOrNull = static function (string $field): ?int {
        $v = (string)post($field);
        return ctype_digit($v) && (int)$v > 0 ? (int)$v : null;
    };

    if ((string)$report['Report_Type'] === 'Lost') {
        $res = app()->responses->respondFoundIt($report, $u, [
            'message'           => (string)post('message'),
            'attachment_id'     => $attachmentId,
            'location_id'       => $intOrNull('location_id'),
            'found_on'          => (string)post('found_on'),
            'clue'              => (string)post('clue'),
            'clue_prompt'       => (string)post('clue_prompt'),
            'existing_found_id' => $intOrNull('existing_found_id'),
            'title'             => (string)post('title'),
            'description'       => (string)post('description'),
        ]);
        if (!$res['ok']) {
            flash('danger', (string)$res['error']);
            redirect(url('reports/view', ['id' => $reportId]));
        }
        flash('success', t('respond.sent'));
        redirect(url('reports/view', ['id' => $reportId]));
    }

    // A Found report: this is a claim, and it resolves immediately.
    $res = app()->responses->respondMine($report, $u, [
        'message'        => (string)post('message'),
        'attachment_id'  => $attachmentId,
        'answer'         => (string)post('answer'),
        'linked_lost_id' => $intOrNull('linked_lost_id'),
    ]);
    if (!$res['ok']) {
        flash('danger', (string)$res['error']);
        redirect(url('reports/view', ['id' => $reportId]));
    }
    $map = [
        'verified'  => ['success', t('claim.verified')],
        'incorrect' => ['danger',  t('claim.incorrect', ['count' => (int)$res['attempts_left']])],
        'rejected'  => ['danger',  t('claim.rejected')],
        'locked'    => ['secondary', t('claim.locked')],
        'competing' => ['warning', t('claim.competing')],
        'closed'    => ['warning', t('claim.closed')],
    ];
    [$type, $msg] = $map[$res['result']] ?? ['secondary', t('respond.sent_claim')];
    flash($type, $msg);
    if ($res['result'] === 'verified') {
        redirect(url('chat', ['match_id' => (int)$res['match_id']]));
    }
    // Keep the outcome on the report page too, so a terminal result is not lost.
    $_SESSION['_verify_feedback'][$reportId] = ['type' => $type, 'msg' => $msg];
    redirect(url('reports/view', ['id' => $reportId]));
}

// ------------------------------------------------- the owner's response list

function ctl_report_responses(): void
{
    $u = require_login();
    $reportId = (int)get('id');
    $report = respond_report_or_404($reportId);
    if ((int)$report['User_ID'] !== (int)$u['User_ID'] && ($u['Role'] ?? '') !== 'Admin') {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('respond.err.not_yours')]);
        exit;
    }
    $responses = app()->responses->forReport($reportId);
    // Each row is paired with what this viewer may be told about it. The decision is
    // made here, once, rather than in the template where it would be easy to print the
    // wrong field.
    $view = [];
    foreach ($responses as $r) {
        $verified = (string)$r['Status'] === ResponseService::VERIFIED;
        $view[] = [
            'row'      => $r,
            'summary'  => app()->responses->safeSummary($r, $report),
            'verified' => $verified,
            // Before verification: no message, no image, no name. After: all three, and
            // by then they are also in the private conversation.
            'message'  => $verified ? (string)($r['Message'] ?? '') : null,
            'image_id' => $verified && $r['Attachment_ID'] !== null ? (int)$r['Attachment_ID'] : null,
            'who'      => $verified ? (string)$r['Responder_Name'] : t('respond.from_someone'),
        ];
    }
    render('report_responses', [
        'report'    => $report,
        'responses' => $view,
        'is_lost'   => (string)$report['Report_Type'] === 'Lost',
    ]);
}

/** The responses this user has sent. */
function ctl_my_responses(): void
{
    $u = require_login();
    render('my_responses', ['rows' => app()->responses->byResponder((int)$u['User_ID'])]);
}

// --------------------------------------------- the owner verifies a finder

function ctl_response_verify(): void
{
    $u = require_login();
    $responseId = (int)get('id');
    $resp = app()->responses->byId($responseId);
    if ($resp === null) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('respond.err.not_found')]);
        exit;
    }
    $report = respond_report_or_404((int)$resp['Report_ID']);
    if ((int)$report['User_ID'] !== (int)$u['User_ID']) {
        // Answered exactly like a response that does not exist — the rule at the top of this
        // file. A 403 here told anybody which response ids are real.
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('respond.err.not_found')]);
        exit;
    }

    /*
     * A response that is already settled has nothing left to verify.
     *
     * This checked only that the response exists and that the report is yours, never its
     * STATUS — so after verifying, rejecting, dismissing or cancelling, the page kept serving a
     * complete, working "Prove the item is yours" form. The service refused the submission, as
     * it should, but by then the owner had read the question and typed an answer. The list page
     * gates its link correctly; reaching the route any other way — back button, history, a
     * bookmark — did not.
     */
    if (!in_array((string)$resp['Status'], ResponseService::OPEN_STATES, true)) {
        flash('secondary', t('respond.err.already_settled'));
        redirect(url('reports/responses', ['id' => (int)$report['Report_ID']]));
    }

    if (is_post()) {
        Csrf::check();
        $res = app()->responses->verifyFoundItResponse($responseId, $u, (string)post('answer'));
        flash($res['result'] === 'verified' ? 'success' : ($res['ok'] ? 'danger' : 'warning'), $res['message']);
        if ($res['result'] === 'verified') {
            redirect(url('chat', ['match_id' => (int)$res['match_id']]));
        }
        redirect(url('reports/responses', ['id' => (int)$report['Report_ID']]));
    }

    // The hint the finder chose to show. It is the ONLY thing from the finder's side
    // that the owner sees before answering.
    $prompt = pdo_one(
        'SELECT Clue_Prompt FROM found_item_security WHERE Report_ID = :r',
        [':r' => (int)$resp['Linked_Report_ID']]
    );
    render('response_verify', [
        'report'   => $report,
        'response' => $resp,
        'prompt'   => $prompt === false ? null : $prompt,
    ]);
}

// ------------------------------------------------------- dismiss / withdraw

function ctl_response_dismiss(): void
{
    $u = require_login();
    Csrf::check();
    $responseId = (int)post('response_id');
    $res = app()->responses->dismiss($responseId, $u);
    flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? t('respond.dismissed') : (string)$res['error']);
    $resp = app()->responses->byId($responseId);
    redirect($resp === null ? url('dashboard') : url('reports/responses', ['id' => (int)$resp['Report_ID']]));
}

function ctl_response_cancel(): void
{
    $u = require_login();
    Csrf::check();
    $res = app()->responses->cancel((int)post('response_id'), $u);
    flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? t('respond.cancelled') : (string)$res['error']);
    redirect(url('responses/mine'));
}

// ------------------------------------------------------------------- abuse

function ctl_abuse_report(): void
{
    $u = require_login();
    Csrf::check();
    $responseId = ctype_digit((string)post('response_id')) ? (int)post('response_id') : null;
    $messageId  = ctype_digit((string)post('message_id'))  ? (int)post('message_id')  : null;
    $res = app()->responses->reportAbuse($u, $responseId, $messageId, (string)post('reason'));
    flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? t('abuse.sent') : (string)$res['error']);
    redirect(safe_internal_url((string)post('back'), 'dashboard'));
}

/** The administrator's queue of reported interactions. */
function ctl_admin_abuse(): void
{
    $admin = require_admin();
    if (is_post()) {
        Csrf::check();
        $id = (int)post('abuse_id');
        $action = (string)post('action');
        $map = ['review' => 'Reviewed', 'dismiss' => 'Dismissed', 'action' => 'Actioned'];
        if (isset($map[$action])) {
            // Guarded on the current status so a stale page cannot re-decide a closed
            // item, and rowCount() is checked so the success message is only shown when
            // something actually changed — the same fault this project fixed in disputes.
            $s = db()->prepare(
                "UPDATE abuse_reports SET Status = :s, Reviewed_By = :u, Reviewed_At = :t, Review_Note = :n
                  WHERE Abuse_ID = :a AND Status = 'Open'"
            );
            $s->execute([
                ':s' => $map[$action], ':u' => (int)$admin['User_ID'], ':t' => gmdate('Y-m-d H:i:s'),
                ':n' => mb_substr(trim((string)post('note')), 0, 500) ?: null, ':a' => $id,
            ]);
            flash($s->rowCount() > 0 ? 'success' : 'warning',
                $s->rowCount() > 0 ? t('abuse.updated') : t('msg.not_allowed'));
            app()->log->write((int)$admin['User_ID'], 'ABUSE_' . strtoupper($action), 'Abuse', $id);
        } else {
            flash('danger', t('msg.not_allowed'));
        }
        redirect(url('admin/abuse'));
    }
    $rows = pdo_all(
        'SELECT a.*, u.Full_Name AS Reporter_Name, rv.Full_Name AS Reviewer_Name,
                rr.Report_ID AS Subject_Report_ID
           FROM abuse_reports a
           JOIN users u ON u.User_ID = a.Reporter_ID
           LEFT JOIN users rv ON rv.User_ID = a.Reviewed_By
           LEFT JOIN report_responses rr ON rr.Response_ID = a.Response_ID
          ORDER BY CASE WHEN a.Status = \'Open\' THEN 0 ELSE 1 END, a.Created_At DESC'
    );
    render('admin_abuse', ['rows' => $rows]);
}

// -------------------------------------------------------------- attachments

/**
 * Stream an attachment, after asking the database who is allowed to see it.
 *
 * There is no other way to reach these bytes: they live outside the web root under a
 * random name, and this is the only handler that opens them. A viewer who is not
 * permitted gets 404 rather than 403, so the endpoint cannot be used to learn which
 * attachment ids exist.
 */
function ctl_attachment(): void
{
    $u = require_login();
    $id = (int)get('id');
    $file = app()->attachments->resolveForView($id, $u);
    if ($file === null) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('error.404')]);
        exit;
    }
    // Content-Type comes from what WE recorded at upload time, never from the file on
    // disk and never from the request, and nosniff stops a browser second-guessing it.
    header('Content-Type: ' . $file['mime']);
    header('Content-Length: ' . (string)filesize($file['path']));
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=0, no-store');
    readfile($file['path']);
    exit;
}
