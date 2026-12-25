<?php
/** Front-controller bootstrap: config, secure session, DB, services, helpers. */
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/routes.php';
require_once __DIR__ . '/Csrf.php';
require_once __DIR__ . '/MeuEmail.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/services/ActivityLog.php';
require_once __DIR__ . '/services/MatchingService.php';
require_once __DIR__ . '/services/HandoverService.php';
require_once __DIR__ . '/services/UploadService.php';
require_once __DIR__ . '/services/NotificationService.php';
require_once __DIR__ . '/services/CustodyService.php';
require_once __DIR__ . '/services/AttachmentService.php';
require_once __DIR__ . '/services/ResponseService.php';
require_once __DIR__ . '/Migrator.php';
require_once __DIR__ . '/search/SearchEngine.php';

error_reporting(E_ALL);
ini_set('display_errors', cfg_bool('APP_DEBUG', false) ? '1' : '0');
ini_set('log_errors', '1');

// ---- secure session cookie ----
$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name((string)cfg('SESSION_NAME', 'CLF_SESSION'));
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'secure'   => $https,
    'samesite' => 'Lax',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// ---- baseline security headers ----
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    // Everything the pages need is served from this application: Bootstrap (both the
    // left-to-right and the right-to-left build) and its JavaScript live under
    // public/assets/vendor/. The policy is therefore 'self' only - no external origin is
    // allowed at all, which also means the interface is fully styled with no internet.
    // 'unsafe-inline' is kept for style-src because Bootstrap's collapse and alert
    // components set inline styles while animating; no inline <script> is used anywhere.
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; "
         . "style-src 'self' 'unsafe-inline'; script-src 'self'; "
         . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
}

/**
 * ---- last-resort error handling ----
 *
 * Without this, ANY uncaught throwable ends the request with a zero-byte HTTP 500: a blank
 * white page, no status the person can read, no way back, and nothing on screen to report to
 * whoever is running the demonstration. `display_errors` is off in the shipped configuration —
 * correctly, because the alternative is printing a stack trace to a visitor — so "off" meant
 * "show nothing at all".
 *
 * Two handlers, because they catch different things:
 *
 *   set_exception_handler   — anything thrown and not caught. A PDOException from a value too
 *                             long for its column is the realistic case, and this project has
 *                             had two of those.
 *   register_shutdown_function — a FATAL error, which is not a throwable and which the
 *                             exception handler never sees.
 *
 * Both render the project's own error page, which already handles any status it is given.
 * The detail goes to the error log always, and to the page ONLY when APP_DEBUG is on — so a
 * visitor is never shown an exception message, and a developer is never left guessing.
 */
function clf_render_fatal(string $logLine, string $detail): void
{
    error_log($logLine);
    // Anything already buffered is a half-written page; discarding it is what lets the error
    // page be the whole response rather than appearing underneath a broken one.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    $message = cfg_bool('APP_DEBUG', false)
        ? $detail
        : (function_exists('t') ? t('error.unexpected') : 'Something went wrong on our side.');
    try {
        render('error', ['code' => 500, 'message' => $message]);
    } catch (Throwable) {
        // The renderer itself is what failed. Say so in plain text rather than returning
        // nothing, which is the state this whole block exists to prevent.
        echo '<!doctype html><meta charset="utf-8"><title>Error</title>'
           . '<p style="font:1rem system-ui;margin:3rem">'
           . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
    }
}

set_exception_handler(static function (Throwable $e): void {
    clf_render_fatal(
        sprintf('Uncaught %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()),
        sprintf('%s: %s', get_class($e), $e->getMessage())
    );
});

register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    clf_render_fatal(
        sprintf('Fatal: %s in %s:%d', $e['message'], $e['file'], $e['line']),
        sprintf('%s in %s:%d', $e['message'], $e['file'], $e['line'])
    );
});

// ---- service container ----
final class App
{
    public PDO $db;
    public ActivityLog $log;
    public Auth $auth;
    public MatchingService $matching;
    public HandoverService $handover;
    public UploadService $upload;
    public NotificationService $notify;
    public CustodyService $custody;
    public AttachmentService $attachments;
    public ResponseService $responses;

    public function __construct()
    {
        $this->db = Database::instance();
        $this->log = new ActivityLog($this->db);
        $this->auth = new Auth($this->db, $this->log);
        $this->notify = new NotificationService($this->db);
        $this->custody = new CustodyService($this->db, $this->log, $this->notify);
        // MatchingService opens the custody case in the same transaction that verifies a
        // claim, and HandoverService refuses to complete a return until that case says
        // Campus Security released the item. Both are given the service rather than
        // reaching for a global, so the test suite can drive them directly.
        $this->matching = new MatchingService($this->db, $this->log, $this->custody);
        $this->handover = new HandoverService($this->db, $this->log, $this->custody);
        $this->upload = new UploadService($this->db);
        $this->attachments = new AttachmentService($this->db);
        $this->responses = new ResponseService($this->db, $this->matching, $this->notify, $this->log);
    }
}

function app(): App
{
    static $app = null;
    if ($app === null) {
        $app = new App();
    }
    return $app;
}
function db(): PDO
{
    return app()->db;
}
