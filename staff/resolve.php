<?php

declare(strict_types=1);

/**
 * LabPulse - Resolve Fault Report Action (POST /staff/resolve.php)
 *
 * Marks one open report as resolved and automatically restores the machine
 * from needs_repair to working when no open reports remain for that PC.
 */

require_once __DIR__ . '/../includes/auth.php';

require_staff();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method not allowed. Use POST.';
    exit;
}

verify_csrf();

$rawReportId = $_POST['report_id'] ?? null;
$validatedId = is_array($rawReportId)
    ? false
    : filter_var(trim((string) $rawReportId), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($validatedId === false) {
    flash_set('Invalid report ID.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
}

$reportId = (int) $validatedId;
$pdo = null;

try {
    $pdo = require __DIR__ . '/../config/db.php';
    $pdo->beginTransaction();

    $stmtReport = $pdo->prepare('SELECT pc_number, status FROM reports WHERE id = ? FOR UPDATE');
    $stmtReport->execute([$reportId]);
    $report = $stmtReport->fetch();

    if ($report === false) {
        $pdo->rollBack();
        flash_set('Report not found.', 'error');
        header('Location: dashboard.php', true, 302);
        exit;
    }

    if ((string) $report['status'] === 'resolved') {
        $pdo->rollBack();
        flash_set('That report was already resolved.', 'info');
        header('Location: dashboard.php', true, 302);
        exit;
    }

    $stmtResolve = $pdo->prepare(
        "UPDATE reports
         SET status = 'resolved',
             resolved_at = NOW(),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?"
    );
    $stmtResolve->execute([$reportId]);

    $pcNumber = (int) $report['pc_number'];

    // Lock the machine row before checking remaining open reports so concurrent
    // submissions cannot insert a new open fault before status sync completes.
    $stmtMachine = $pdo->prepare('SELECT status FROM machines WHERE pc_number = ? FOR UPDATE');
    $stmtMachine->execute([$pcNumber]);
    $machine = $stmtMachine->fetch();

    $stmtRemaining = $pdo->prepare('SELECT COUNT(*) FROM reports WHERE pc_number = ? AND status = ?');
    $stmtRemaining->execute([$pcNumber, 'open']);
    $remainingOpen = (int) $stmtRemaining->fetchColumn();

    $machineRestored = false;
    // Only auto-restore machines in needs_repair; never override manual under_maintenance.
    if ($remainingOpen === 0 && $machine !== false && (string) $machine['status'] === 'needs_repair') {
        $stmtUpdateMachine = $pdo->prepare(
            "UPDATE machines
             SET status = 'working',
                 updated_at = CURRENT_TIMESTAMP
             WHERE pc_number = ?"
        );
        $stmtUpdateMachine->execute([$pcNumber]);
        $machineRestored = true;
    }

    $pdo->commit();

    $message = "Report #{$reportId} marked resolved.";
    if ($machineRestored) {
        $message .= " PC {$pcNumber} is now working.";
    }
    flash_set($message, 'success');

    header('Location: dashboard.php', true, 302);
    exit;
} catch (PDOException $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('staff/resolve.php PDO error: ' . $e->getMessage());
    flash_set('Could not update the report. Please try again.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('staff/resolve.php unexpected error: ' . $e->getMessage());
    flash_set('Could not update the report. Please try again.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
}
