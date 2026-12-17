<?php

declare(strict_types=1);

/**
 * LabPulse - Shared Authentication, Session, CSRF, and Output Escaping Helpers
 *
 * Pure helper library (no HTML output). Include via __DIR__ from staff/api scripts.
 */

/**
 * Start a session using secure cookie defaults if one is not already active.
 */
function start_secure_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    // Note: $isHttps is false on localhost over plain HTTP. In production, LabPulse
    // must be served over HTTPS so the session cookie always carries Secure=true.
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';

    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    session_start();
}

/**
 * Build the web path to staff/login.php relative to the application mount point.
 */
function staff_login_url(): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($scriptName !== '') {
        if (preg_match('#^(.*)/(?:staff|api)/[^/]+$#', $scriptName, $matches) === 1) {
            return $matches[1] . '/staff/login.php';
        }
        if (preg_match('#^(.*)/[^/]+$#', $scriptName, $matches) === 1) {
            return $matches[1] . '/staff/login.php';
        }
    }

    return '/staff/login.php';
}

/**
 * Ensure an authenticated staff session exists; otherwise redirect (302) to login.
 */
function require_staff(): void
{
    start_secure_session();

    if (!isset($_SESSION['staff_id']) || (int) $_SESSION['staff_id'] <= 0) {
        header('Location: ' . staff_login_url(), true, 302);
        exit;
    }
}

/**
 * Escape text safely for HTML output.
 */
function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Return the current session CSRF token, generating a 256-bit random token if absent.
 */
function csrf_token(): string
{
    start_secure_session();

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Render an escaped HTML hidden input carrying the session CSRF token.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

/**
 * Validate the submitted CSRF token in constant time; abort with HTTP 403 on mismatch.
 */
function verify_csrf(): void
{
    start_secure_session();

    $sessionToken = $_SESSION['csrf_token'] ?? null;
    $postedToken = $_POST['csrf_token'] ?? null;

    if (
        !is_string($sessionToken)
        || $sessionToken === ''
        || !is_string($postedToken)
        || !hash_equals($sessionToken, $postedToken)
    ) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden: invalid or missing CSRF token.';
        exit;
    }
}

/**
 * Store a one-time flash message in the session for Post/Redirect/Get feedback.
 */
function flash_set(string $message, string $type = 'success'): void
{
    start_secure_session();
    $_SESSION['staff_flash'] = [
        'message' => $message,
        'type'    => $type,
    ];
}

/**
 * Read and clear the current one-time session flash message, if present.
 *
 * @return ?array{message: string, type: string}
 */
function flash_get(): ?array
{
    start_secure_session();

    $flash = $_SESSION['staff_flash'] ?? null;
    unset($_SESSION['staff_flash']);

    if (!is_array($flash) || !isset($flash['message']) || !is_string($flash['message']) || $flash['message'] === '') {
        return null;
    }

    $type = isset($flash['type']) && is_string($flash['type']) ? $flash['type'] : 'info';

    return [
        'message' => $flash['message'],
        'type'    => $type,
    ];
}
