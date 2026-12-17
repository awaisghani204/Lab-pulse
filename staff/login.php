<?php

declare(strict_types=1);

/**
 * LabPulse - Staff Login Page (GET/POST /staff/login.php)
 */

require_once __DIR__ . '/../includes/auth.php';

const MAX_LOGIN_FAILURES = 5;
const LOGIN_LOCKOUT_SECONDS = 300;
// Structurally valid cost-10 bcrypt hash used when a username is not found so
// password_verify() runs full bcrypt timing and does not leak valid usernames.
const DUMMY_PASSWORD_HASH = '$2y$10$vuVJKIhrAzW9uvnqiii..u01Os7QzIfsxEiakxfUTjgYZ08VgbJVO';

/**
 * Store a one-time flash error in the session and redirect (PRG pattern).
 */
function redirect_with_login_error(string $message): void
{
    $_SESSION['login_flash_error'] = $message;
    header('Location: login.php', true, 302);
    exit;
}

start_secure_session();

// Already logged-in attendants go straight to the staff dashboard.
if (!empty($_SESSION['staff_id']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Location: dashboard.php', true, 302);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();

    $lockedUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
    if ($lockedUntil > time()) {
        redirect_with_login_error('Too many failed login attempts. Please try again later.');
    }

    // Clear expired lockout state so the user starts a fresh 5-attempt window.
    if ($lockedUntil > 0) {
        unset($_SESSION['login_locked_until'], $_SESSION['login_failures']);
    }

    $username = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? trim($_POST['password']) : '';

    if ($username === '' || $password === '') {
        redirect_with_login_error('Please enter both username and password.');
    }

    try {
        $pdo = require __DIR__ . '/../config/db.php';
        $stmt = $pdo->prepare('SELECT id, password_hash FROM staff WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $staff = $stmt->fetch();

        $hashToVerify = $staff !== false ? (string) $staff['password_hash'] : DUMMY_PASSWORD_HASH;
        $verified = password_verify($password, $hashToVerify);

        if ($staff === false || !$verified) {
            $failures = (int) ($_SESSION['login_failures'] ?? 0) + 1;
            $_SESSION['login_failures'] = $failures;

            if ($failures >= MAX_LOGIN_FAILURES) {
                $_SESSION['login_locked_until'] = time() + LOGIN_LOCKOUT_SECONDS;
                redirect_with_login_error('Too many failed login attempts. Please try again later.');
            }

            redirect_with_login_error('Invalid username or password.');
        }

        // Prevent session fixation by regenerating the session ID upon authentication.
        session_regenerate_id(true);
        $_SESSION['staff_id'] = (int) $staff['id'];
        $_SESSION['staff_username'] = $username;
        unset($_SESSION['login_failures'], $_SESSION['login_locked_until'], $_SESSION['login_flash_error']);

        header('Location: dashboard.php', true, 302);
        exit;
    } catch (PDOException $e) {
        error_log('Staff login PDO error: ' . $e->getMessage());
        redirect_with_login_error('Unable to sign in right now. Please try again later.');
    } catch (Throwable $e) {
        error_log('Staff login unexpected error: ' . $e->getMessage());
        redirect_with_login_error('Unable to sign in right now. Please try again later.');
    }
}

$flashError = null;
if (isset($_SESSION['login_flash_error']) && is_string($_SESSION['login_flash_error'])) {
    $flashError = $_SESSION['login_flash_error'];
    unset($_SESSION['login_flash_error']);
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Login — LabPulse</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .login-wrap {
            max-width: 420px;
            margin: 3rem auto;
            padding: 0 1rem;
        }
        .login-card {
            background-color: var(--bg-surface);
            border: 1px solid var(--border-subtle);
            border-radius: var(--radius);
            padding: 1.5rem;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.06);
        }
        .login-card h1 {
            margin: 0 0 0.25rem;
            font-size: 1.5rem;
        }
        .login-subtitle {
            margin: 0 0 1.25rem;
            color: var(--text-muted);
            font-size: 0.9375rem;
        }
        .login-error {
            margin: 0 0 1rem;
            padding: 0.75rem 0.875rem;
            border-radius: 8px;
            border: 1px solid var(--fault-border);
            background-color: var(--fault-bg);
            color: var(--fault-text);
            font-size: 0.9375rem;
            font-weight: 500;
        }
        .login-field {
            margin-bottom: 1rem;
        }
        .login-field label {
            display: block;
            margin-bottom: 0.375rem;
            font-weight: 600;
            font-size: 0.9375rem;
        }
        .login-field input {
            width: 100%;
            min-height: 44px;
            padding: 0.5rem 0.75rem;
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            font: inherit;
        }
        .login-submit {
            width: 100%;
            margin-top: 0.25rem;
        }
        .back-link {
            display: inline-block;
            margin-top: 1rem;
            color: var(--primary);
            font-size: 0.9rem;
            text-decoration: none;
        }
        .back-link:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <main class="login-wrap">
        <section class="login-card" aria-labelledby="login-heading">
            <h1 id="login-heading">LabPulse Staff Login</h1>
            <p class="login-subtitle">Sign in to manage and resolve lab fault reports.</p>

            <?php if ($flashError !== null): ?>
                <div class="login-error" role="alert"><?= h($flashError) ?></div>
            <?php endif; ?>

            <form method="post" action="login.php">
                <?= csrf_field() ?>

                <div class="login-field">
                    <label for="username">Username</label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        autocomplete="username"
                        required
                    >
                </div>

                <div class="login-field">
                    <label for="password">Password</label>
                    <input
                        type="password"
                        id="password"
                        name="password"
                        autocomplete="current-password"
                        required
                    >
                </div>

                <button type="submit" class="btn btn-primary login-submit">Sign In</button>
            </form>

            <a class="back-link" href="../index.php">&larr; Back to student lab grid</a>
        </section>
    </main>
</body>
</html>
