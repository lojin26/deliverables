<?php
/** Authorizing image stream (FR-06, NFR-04). Protected images reach only verified viewers. */
declare(strict_types=1);

function ctl_image(): void
{
    $u = require_login();
    $id = (int)get('id');
    $img = app()->upload->resolveForView($id, $u);
    if ($img === null) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo t('upload.unavailable');
        return;
    }
    header('Content-Type: ' . $img['mime']);
    header('Content-Length: ' . (string)filesize($img['path']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($img['path']);
}
