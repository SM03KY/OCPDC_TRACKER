<?php

declare(strict_types=1);

/**
 * Serves the application shell.
 *
 * The shell itself is the static app.html (markup only, no inline script). Routing it through
 * PHP is what lets the Content-Security-Policy and the other security headers be sent for the
 * page that runs the app, and what makes a signed-out visitor land on the sign-in page before
 * any of the app loads.
 */

require_once __DIR__ . '/bootstrap.php';

aip_start_session();
if (aip_load_session_user() === null) {
    header('Location: login.php');
    exit;
}

aip_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/app.html');
