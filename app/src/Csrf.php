<?php
/** CSRF protection: per-session token, verified on every state-changing POST. */
declare(strict_types=1);

final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    /** Hidden input for forms. */
    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }

    /**
     * Validate a submitted token (constant-time), and refuse a request that is not a POST.
     *
     * Two things changed here, both because of what somebody actually SEES when this fires.
     *
     * **It now answers the project's own error page**, not `exit('…')`. The old form sent one
     * unstyled sentence as the entire response body: no layout, no navigation, no link back,
     * and in Arabic a line of right-to-left text rendered left-to-right because there was no
     * `<html dir>` around it. Correct, and unusable.
     *
     * **It now refuses a non-POST request first.** Fifteen POST-only routes call this with no
     * `is_post()` guard of their own, so following one of them from the address bar, a
     * bookmark, browser history or a copied link reached a token check that could only fail —
     * and the person was shown "Invalid or missing CSRF token" for a request that carried no
     * form at all. Saying plainly that the action needs a button is both true and useful. The
     * security property is unchanged: a GET still cannot perform the action.
     *
     * Still 400, and still before any state is touched.
     */
    public static function check(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::refuse('csrf.needs_post');
        }
        /*
         * A POST that exceeded post_max_size, told apart from a forged one.
         *
         * PHP discards the whole body when the upload is larger than post_max_size: $_POST and
         * $_FILES both arrive EMPTY, with no entry in $_FILES to carry UPLOAD_ERR_INI_SIZE and
         * nothing anywhere to say what happened. The token is therefore missing, and this check
         * fired — so somebody who attached an 9 MB photograph was told "Invalid or missing CSRF
         * token", which is true, useless, and blames them for the wrong thing.
         *
         * The signature is unambiguous: a POST whose Content-Length is positive but whose body
         * parsed to nothing at all. Saying so lets the person do the one thing that will work.
         */
        $declared = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($declared > 0 && $_POST === [] && $_FILES === []) {
            self::refuse('csrf.body_too_large');
        }
        $sent = (string)($_POST['_csrf'] ?? '');
        $have = (string)($_SESSION['_csrf'] ?? '');
        if ($have === '' || !hash_equals($have, $sent)) {
            self::refuse('csrf.invalid');
        }
    }

    /**
     * Render the refusal as a real page and stop.
     *
     * Falls back to the bare sentence only when the view layer is genuinely unavailable —
     * the test harness loads Csrf without the renderer — so this can never be the reason a
     * request dies with no output at all.
     */
    private static function refuse(string $key): never
    {
        http_response_code(400);
        $message = function_exists('t') ? t($key) : 'Invalid or missing CSRF token. Please go back and try again.';
        if (function_exists('render')) {
            render('error', ['code' => 400, 'message' => $message]);
            exit;
        }
        exit($message);
    }
}
