<?php
/** Auth controllers: home, register, login, logout. */
declare(strict_types=1);

function ctl_home(): void
{
    if (is_logged_in()) {
        redirect(url('dashboard'));
    }
    render('home');
}

function ctl_register(): void
{
    if (is_logged_in()) {
        redirect(url('dashboard'));
    }
    if (is_post()) {
        Csrf::check();
        // No role argument, and deliberately none read from the request. A tampered `role`
        // field in the POST body is simply never looked at — see Auth::PUBLIC_SIGNUP_ROLE.
        $res = app()->auth->register(
            (string)post('full_name'),
            (string)post('email'),
            (string)post('password')
        );
        if ($res['ok']) {
            if ($res['needs_verification']) {
                $sent = deliver_verification_link((string)post('email'), (string)$res['verify_token']);
                flash('success', t($sent ? 'msg.registered_verify' : 'msg.registered_logfile'));
            } else {
                flash('success', t('msg.registered'));
            }
            redirect(url('login'));
        }
        foreach ($res['errors'] as $er) {
            flash('danger', $er);
        }
        // Redisplay keeps the name and the address the person typed, so a rejected submission
        // does not make them start again. It carries NO role, because the form has no role to
        // carry — redisplaying one was the last place a role could have crept back in.
        render('register', ['old' => [
            'full_name' => post('full_name'),
            'email'     => post('email'),
        ]]);
        return;
    }
    render('register', ['old' => []]);
}

function ctl_login(): void
{
    if (is_logged_in()) {
        redirect(url('dashboard'));
    }
    if (is_post()) {
        Csrf::check();
        $res = app()->auth->login((string)post('email'), (string)post('password'));
        if ($res['ok']) {
            session_regenerate_id(true);
            $_SESSION['user'] = $res['user'];
            flash('success', t('msg.welcome_back', ['name' => $res['user']['Full_Name']]));
            redirect(url('dashboard'));
        }
        flash('danger', $res['error']);
        render('login', ['old' => ['email' => post('email')]]);
        return;
    }
    render('login', ['old' => []]);
}

function ctl_logout(): void
{
    // Logging out changes state, so it is POST-only with a CSRF token. Accepting a bare
    // GET let any third-party page (an <img src> is enough) end the user's session.
    // The only logout control in the UI is the POST form in views/layout.php.
    if (!is_post()) {
        flash('secondary', t('msg.use_logout_button'));
        redirect(url(is_logged_in() ? 'dashboard' : 'home'));
    }
    Csrf::check();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    redirect(url('home'));
}

/**
 * Consume an email-verification link: index.php?r=verify-email&token=…  (FR-01, NFR-03)
 *
 * Only reachable while logged out; a valid token activates the Pending account so the
 * owner of the mailbox — and only they — can complete registration.
 */
function ctl_verify_email(): void
{
    $res = app()->auth->verifyEmailToken((string)get('token'));
    if ($res['ok']) {
        flash('success', t('msg.email_verified', ['email' => (string)($res['email'] ?? '')]));
    } else {
        flash('danger', (string)$res['error']);
    }
    redirect(url('login'));
}

/**
 * Deliver the verification link.
 *
 * Live use: set a working mail transport in php.ini (sendmail_path / SMTP) and the mail
 * is sent to the university address. Where no transport is configured — which is the case
 * for this project's demonstration environment — the link is appended to
 * app/data/verification-links.log instead, so the flow can still be demonstrated
 * end-to-end with fictional accounts. The log lives outside the web root and holds
 * nothing but the one-time link.
 *
 * @return bool true when the message was handed to the mail transport
 */
function deliver_verification_link(string $email, string $token): bool
{
    $link = base_url() . url('verify-email', ['token' => $token]);
    $subject = 'Verify your Campus Lost & Found account';
    $body = "Welcome to Campus Lost & Found.\n\n"
          . "Open this link to verify that this mailbox is yours:\n$link\n\n"
          . "The link is valid for 24 hours and can be used once.\n";
    $headers = 'From: no-reply@' . (allowed_email_domains()[0] ?? 'localhost');

    $sent = false;
    if (ini_get('sendmail_path') !== '' || ini_get('SMTP') !== '') {
        $sent = @mail($email, $subject, $body, $headers);
    }
    if (!$sent) {
        $dir = app_root() . '/data';
        @mkdir($dir, 0770, true);
        @file_put_contents(
            $dir . '/verification-links.log',
            gmdate('c') . "\t" . $email . "\t" . $link . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
    return $sent;
}

/** Absolute base URL of the application (scheme + host + directory of index.php). */
function base_url(): string
{
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https://' : 'http://') . $host . base_path();
}

/**
 * Switch the interface language: index.php?r=lang&set=ar&back=<route>
 *
 * The visitor returns to the page they were reading. `back` is passed through
 * safe_internal_url(), which only accepts a route that exists in this application's own
 * route table, so the parameter cannot be used to redirect anywhere else.
 */
function ctl_lang(): void
{
    $requested = (string)get('set');
    if (is_supported_lang($requested)) {
        set_lang($requested);
        flash('secondary', t('lang.changed'));
    }
    redirect(safe_internal_url((string)get('back'), is_logged_in() ? 'dashboard' : 'home'));
}
