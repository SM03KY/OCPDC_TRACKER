<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

aip_start_session();
aip_send_security_headers();

$destination = aip_load_session_user() !== null ? 'app.php' : 'login.php';
header('Location: ' . $destination);
exit;
