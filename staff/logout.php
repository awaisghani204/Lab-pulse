<?php

declare(strict_types=1);

/**
 * LabPulse - Staff Logout Endpoint (POST /staff/logout.php)
 *
 * Logout must require POST (with a valid CSRF token) rather than GET so a
 * malicious link or <img> tag on an external site cannot trigger a cross-site
 * request that logs attendants out or performs state-changing actions.
 */

require_once __DIR__ . '/../includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method not allowed. Use POST.';
    exit;
}

start_secure_session();
verify_csrf();

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Strict',
        ]
    );
}

session_destroy();

header('Location: login.php', true, 302);
exit;
