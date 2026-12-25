<?php
/**
 * The application's route table: route name => controller function.
 *
 * Kept here rather than inside the front controller so that other code can ask what a
 * valid route is. `safe_internal_url()` uses it to guarantee that a redirect target
 * supplied in a query string (the language switcher's `back` parameter) names a real
 * page of this application and can never become an off-site redirect.
 */
declare(strict_types=1);

function routes(): array
{
    return [
        'home'             => 'ctl_home',
        'register'         => 'ctl_register',
        'login'            => 'ctl_login',
        'logout'           => 'ctl_logout',
        'verify-email'     => 'ctl_verify_email',
        'lang'             => 'ctl_lang',
        'dashboard'        => 'ctl_dashboard',
        // My account (FR-38). The page is a GET; the two things it can change are their
        // own POST routes, each with its own CSRF check, because a change a bare GET could
        // trigger is a change any other page could trigger on your behalf.
        'account'          => 'ctl_account',
        'account/name'     => 'ctl_account_name',
        'account/password' => 'ctl_account_password',
        'reports/new'      => 'ctl_report_new',
        'reports/mine'     => 'ctl_my_reports',
        'reports/view'     => 'ctl_report_view',
        'reports/close'    => 'ctl_report_close',
        'search'           => 'ctl_search',
        'claim/verify'     => 'ctl_claim_verify',
        'matches/mine'     => 'ctl_my_matches',
        'dispute/new'      => 'ctl_dispute_new',
        'chat'             => 'ctl_chat',
        'chat/send'        => 'ctl_chat_send',
        'handover'         => 'ctl_handover',
        'handover/confirm' => 'ctl_handover_confirm',
        // Interactive responses to a report (FR-29 … FR-34).
        'reports/respond'    => 'ctl_report_respond',
        'reports/responses'  => 'ctl_report_responses',
        'responses/mine'     => 'ctl_my_responses',
        'responses/verify'   => 'ctl_response_verify',
        'responses/dismiss'  => 'ctl_response_dismiss',
        'responses/cancel'   => 'ctl_response_cancel',
        'abuse/report'       => 'ctl_abuse_report',
        // The only route that serves an uploaded attachment, and it authorises every read.
        'attachment'         => 'ctl_attachment',
        'notifications'    => 'ctl_notifications',
        'notifications/read' => 'ctl_notifications_read',
        // MEU Campus Security. Every one of these is behind require_security(), and the
        // custody service additionally refuses an officer acting on their own case.
        'security'              => 'ctl_security_dashboard',
        'security/case'         => 'ctl_security_case',
        'security/receive'      => 'ctl_security_receive',
        'security/verify'       => 'ctl_security_verify',
        'security/release'      => 'ctl_security_release',
        'security/history'      => 'ctl_security_history',
        'security/issue'        => 'ctl_security_issue',
        'image'            => 'ctl_image',
        'admin'            => 'ctl_admin',
        'admin/users'      => 'ctl_admin_users',
        'admin/reports'    => 'ctl_admin_reports',
        'admin/disputes'   => 'ctl_admin_disputes',
        'admin/activity'   => 'ctl_admin_activity',
        'admin/settings'   => 'ctl_admin_settings',
        'admin/abuse'      => 'ctl_admin_abuse',
    ];
}

/** The route names this application answers to. */
function known_routes(): array
{
    return array_keys(routes());
}
