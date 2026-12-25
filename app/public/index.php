<?php
/**
 * Front controller. All requests enter here:  index.php?r=<route>
 * Apache rewrite (optional) maps /x -> index.php?r=x (see .htaccess).
 *
 * The route table itself lives in src/routes.php so that other code can ask what a
 * valid route is — see safe_internal_url() in src/helpers.php.
 */
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

foreach ([
    'auth_ctl', 'account_ctl', 'reports_ctl', 'claims_ctl', 'chat_ctl', 'handover_ctl', 'image_ctl',
    'admin_ctl', 'security_ctl', 'responses_ctl',
] as $ctl) {
    require __DIR__ . '/../src/controllers/' . $ctl . '.php';
}

// An EMPTY ?r= is the home page, not a 404. `?? 'home'` only covers a MISSING key, and
// `index.php?r=` sets the key to an empty string — which fell through to the unknown-route
// branch. Reached by truncating a URL rather than by clicking, but answering a bare
// index.php?r= with "page not found" is wrong however somebody got there.
// is_string first: `?r[]=home` makes $_GET['r'] an ARRAY, and (string) on an array is a
// warning plus the literal "Array". Three places did this cast unguarded, so one crafted
// query produced four diagnostics — harmless with display_errors off, and printed above the
// doctype with it on, which puts the browser into quirks mode.
$raw = $_GET['r'] ?? '';
$route = is_string($raw) ? trim($raw) : '';
if ($route === '') {
    $route = 'home';
}
$handler = routes()[$route] ?? null;

if ($handler === null || !function_exists($handler)) {
    http_response_code(404);
    render('error', ['code' => 404, 'message' => t('error.404')]);
    exit;
}
$handler();
