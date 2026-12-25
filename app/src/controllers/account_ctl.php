<?php
/**
 * My account (FR-38).
 *
 * The one page about the account itself rather than about items: who the account says you
 * are, what you can change about it, and what has happened to it recently.
 *
 * Three routes, not one, because two of them CHANGE DATA and one does not. Folding them
 * into a single handler that branches on a hidden `action` field would mean a single
 * mis-typed branch could run the wrong one, and the CSRF check would have to be written
 * where it is easy to forget. Separate POST routes make each change its own small,
 * readable handler with its own check — the shape `notifications/read`, `reports/close`
 * and `responses/dismiss` already use.
 *
 * Three things are deliberately NOT offered here, and the page says so in words rather
 * than showing a control that does less than it looks like:
 *
 *   - **The university email cannot be changed.** It is the address registration verified
 *     ownership of; changing it is a re-verification, not an edit. Offering a field that
 *     silently kept the old address, or one that changed it without re-verifying, would
 *     both be worse than saying no.
 *   - **The access level cannot be changed.** Only an administrator grants Security or
 *     Admin. Nothing on this page writes `users.Role`, and `test_account` asserts that in
 *     the source rather than trusting this comment.
 *   - **The account cannot be deleted.** Reports, matches, custody records and the
 *     append-only activity log all reference it; deleting the row would either break those
 *     or quietly rewrite the history of a supervised handover. A button that appeared to
 *     delete an account and did not would be the fabrication the brief rules out.
 */
declare(strict_types=1);

/** Actions the account page shows in "recent account activity", newest first. */
function account_event_actions(): array
{
    return [
        'REGISTER', 'EMAIL_VERIFIED', 'LOGIN', 'LOGIN_FAILED',
        'PASSWORD_CHANGED', 'PASSWORD_CHANGE_REFUSED', 'NAME_CHANGED',
    ];
}

/**
 * The account page.
 *
 * Everything shown is about the signed-in user and is read with their own id — there is no
 * id in the query string to tamper with, so there is no object here to reference
 * insecurely. `require_login()` has already re-read the row from the database and refused
 * a suspended or deleted account, so the session copy cannot be stale.
 */
function ctl_account(): void
{
    $u = require_login();
    $uid = (int)$u['User_ID'];

    // The columns require_login() does not carry, and deliberately not Password_Hash:
    // a hash that is never selected cannot be rendered by a later edit to the view.
    $account = pdo_row(
        'SELECT User_ID, Full_Name, Email, Role, Account_Status, Email_Verified_At, Created_At
           FROM users WHERE User_ID = :id',
        [':id' => $uid]
    );
    if ($account === null) {
        // require_login() just read this row, so this is a race, not a normal path.
        flash('danger', t('msg.account_gone'));
        redirect(url('login'));
    }

    $counts = [
        'reports'   => (int)pdo_one('SELECT COUNT(*) FROM reports WHERE User_ID = :u', [':u' => $uid]),
        'matches'   => (int)pdo_one('SELECT COUNT(*) FROM matches_ WHERE Claimant_ID = :u', [':u' => $uid]),
        'responses' => (int)pdo_one('SELECT COUNT(*) FROM report_responses WHERE Responder_ID = :u', [':u' => $uid]),
    ];

    /**
     * Recent account events, this account's only.
     *
     * Scoped by `User_ID = :u` in the query rather than filtered afterwards, so there is no
     * arrangement of the code in which another account's rows are fetched at all. The
     * action list is an allow-list: the activity log also records what somebody did with
     * REPORTS, and that belongs on the report pages, not under "your account".
     *
     * LOGIN_FAILED is included on purpose. A failed sign-in against an address that exists
     * is recorded with that account's id, so this is the one place the owner can see
     * somebody trying — which is the entire reason a real system shows this list.
     *
     * Bounded at ten by the query. The table has an index on Created_At, which is the
     * ordering, so the limit is what keeps the page cheap rather than a covering index on
     * User_ID — worth knowing before this list is ever widened.
     */
    $in = implode(',', array_fill(0, count(account_event_actions()), '?'));
    $events = pdo_all(
        'SELECT Action, Details, Created_At FROM activity_log
          WHERE User_ID = ? AND Action IN (' . $in . ')
          ORDER BY Created_At DESC, Log_ID DESC
          LIMIT 10',
        array_merge([$uid], account_event_actions())
    );

    render('account', [
        'account' => $account,
        'counts'  => $counts,
        'events'  => $events,
        // Carried back so a rejected name is redisplayed instead of silently reverting to
        // the stored one, which would look as though the submission never happened.
        'old'     => $_SESSION['_account_old'] ?? [],
    ]);
    unset($_SESSION['_account_old']);
}

/**
 * Change the display name. POST only.
 *
 * The name is the only field of the account the owner can edit, and the only one whose
 * value is theirs to assert. It is echoed to the other party in a conversation, which is
 * why the change is written to the append-only activity log together with the previous
 * name: a dispute over who collected an item is exactly when that matters.
 *
 * Whatever somebody calls themselves, it buys no authority. An item is released only at
 * the Campus Security desk, by an officer, against the custody record — not to whoever
 * sounds official in a chat window.
 */
function ctl_account_name(): void
{
    $u = require_login();
    if (!is_post()) {
        // Same reasoning as logout: a change that a bare GET could trigger is a change any
        // other page could trigger for you.
        flash('secondary', t('msg.not_allowed'));
        redirect(url('account'));
    }
    Csrf::check();

    $res = app()->auth->updateDisplayName((int)$u['User_ID'], (string)post('full_name'));
    if (!$res['ok']) {
        foreach ($res['errors'] as $er) {
            flash('danger', $er);
        }
        $_SESSION['_account_old'] = ['full_name' => (string)post('full_name')];
        redirect(url('account'));
    }
    // The session copy is refreshed by require_login() on the very next request, which is
    // the redirect below, so the top bar shows the new name immediately.
    flash($res['changed'] ? 'success' : 'secondary',
          t($res['changed'] ? 'account.name_saved' : 'account.name_unchanged'));
    redirect(url('account'));
}

/**
 * Change the project password. POST only.
 *
 * The rules live in `Auth::changePassword()`, beside registration's, so the two cannot
 * drift. This handler does the two things that are the web layer's job and not the
 * service's: it proves the request came from this application's own form, and it rotates
 * the session id on success.
 *
 * Nothing typed here is ever redisplayed. A rejected form comes back empty, because
 * repopulating a password field means writing a live credential into the HTML of a page
 * that proxies and browser history are free to keep.
 */
function ctl_account_password(): void
{
    $u = require_login();
    if (!is_post()) {
        flash('secondary', t('msg.not_allowed'));
        redirect(url('account'));
    }
    Csrf::check();

    $res = app()->auth->changePassword(
        (int)$u['User_ID'],
        (string)post('current_password'),
        (string)post('new_password'),
        (string)post('confirm_password')
    );
    if (!$res['ok']) {
        foreach ($res['errors'] as $er) {
            flash('danger', $er);
        }
        redirect(url('account'));
    }

    // A new session id after a credential changes. If somebody else held this session's
    // id — the reason to change a password in the first place — the id they hold stops
    // being the one this browser uses. The session DATA is kept, so the owner stays
    // signed in rather than being bounced to the login page for doing the right thing.
    session_regenerate_id(true);
    flash('success', t('account.password_saved'));
    redirect(url('account'));
}
