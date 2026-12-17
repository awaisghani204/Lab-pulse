<?php

declare(strict_types=1);

/**
 * LabPulse - Manual Workstation Status Update Action (POST /staff/update_machine.php)
 *
 * Rule: An attendant's manual status change overrides automatic status sync.
 * While a PC is set to under_maintenance, resolving its reports does not
 * automatically change it back to working. Conversely, setting a PC to working
 * manually does not close its open reports—each fault report must still be
 * resolved individually so unresolved issues stay visible until actually fixed.
 */

require_once __DIR__ . '/../includes/auth.php';

const ALLOWED_MACHINE_STATUSES = [
    'working'           => 'Working',
    'needs_repair'      => 'Needs repair',
    'under_maintenance' => 'Under maintenance',
];

require_staff();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method not allowed. Use POST.';
    exit;
}

verify_csrf();

$rawPc = $_POST['pc_number'] ?? null;
$validatedPc = is_array($rawPc)
    ? false
    : filter_var(trim((string) $rawPc), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

$rawStatus = $_POST['status'] ?? null;
$status = is_string($rawStatus) ? trim($rawStatus) : '';

if ($validatedPc === false) {
    flash_set('Invalid PC number.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
}

if (!array_key_exists($status, ALLOWED_MACHINE_STATUSES)) {
    flash_set('Invalid machine status selected.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
}

$pcNumber = (int) $validatedPc;
$pdo = null;

try {
    $pdo = require __DIR__ . '/../config/db.php';
    $pdo->beginTransaction();

    $stmtLock = $pdo->prepare('SELECT status FROM machines WHERE pc_number = ? FOR UPDATE');
    $stmtLock->execute([$pcNumber]);
    $machine = $stmtLock->fetch();

    if ($machine === false) {
        $pdo->rollBack();
        flash_set('Machine not found.', 'error');
        header('Location: dashboard.php', true, 302);
        exit;
    }

    $stmtUpdate = $pdo->prepare(
        'UPDATE machines
         SET status = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE pc_number = ?'
    );
    $stmtUpdate->execute([$status, $pcNumber]);

    $pdo->commit();

    $label = ALLOWED_MACHINE_STATUSES[$status];
    flash_set("PC {$pcNumber} set to {$label}.", 'success');

    header('Location: dashboard.php', true, 302);
    exit;
} catch (PDOException $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('staff/update_machine.php PDO error: ' . $e->getMessage());
    flash_set('Could not update machine status. Please try again.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('staff/update_machine.php unexpected error: ' . $e->getMessage());
    flash_set('Could not update machine status. Please try again.', 'error');
    header('Location: dashboard.php', true, 302);
    exit;
}
