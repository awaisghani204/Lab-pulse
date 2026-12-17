<?php

declare(strict_types=1);

/**
 * LabPulse - Attendant Dashboard (GET /staff/dashboard.php)
 *
 * Authenticated staff page displaying summary metrics and fault reports
 * with status filtering. Resolution actions submit to staff/resolve.php.
 */

require_once __DIR__ . '/../includes/auth.php';

require_staff();

const ALLOWED_STATUS_FILTERS = ['open', 'resolved', 'all'];

const ISSUE_TYPE_LABELS = [
    'keyboard'         => 'Keyboard',
    'mouse'            => 'Mouse',
    'monitor'          => 'Monitor',
    'compiler_missing' => 'Compiler missing',
    'internet'         => 'Internet',
    'other'            => 'Other',
];

const MACHINE_STATUS_LABELS = [
    'working'           => 'Working',
    'needs_repair'      => 'Needs repair',
    'under_maintenance' => 'Under maintenance',
];

/**
 * Validate the requested status filter against an explicit whitelist.
 */
function resolve_status_filter(mixed $raw): string
{
    if (!is_string($raw)) {
        return 'open';
    }
    $trimmed = trim($raw);
    return in_array($trimmed, ALLOWED_STATUS_FILTERS, true) ? $trimmed : 'open';
}

/**
 * Map a database issue_type ENUM value to a human-readable label.
 */
function format_issue_label(string $issueType): string
{
    return ISSUE_TYPE_LABELS[$issueType] ?? $issueType;
}

/**
 * Format a MySQL TIMESTAMP string into a readable local date/time.
 */
function format_timestamp(?string $timestamp): string
{
    if ($timestamp === null || $timestamp === '') {
        return '—';
    }
    $unix = strtotime($timestamp);
    if ($unix === false) {
        return '—';
    }
    return date('d M Y, H:i', $unix);
}

/**
 * Load dashboard summary counts and filtered fault reports using prepared statements.
 *
 * @return array{
 *     open_reports_count: int,
 *     needs_repair_count: int,
 *     under_maintenance_count: int,
 *     reports: array<int, array<string, mixed>>
 * }
 */
function load_dashboard_data(PDO $pdo, string $statusFilter): array
{
    $stmtOpenCount = $pdo->prepare('SELECT COUNT(*) FROM reports WHERE status = ?');
    $stmtOpenCount->execute(['open']);
    $openReportsCount = (int) $stmtOpenCount->fetchColumn();

    $stmtMachineCounts = $pdo->prepare(
        'SELECT
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS needs_repair_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS under_maintenance_count
         FROM machines'
    );
    $stmtMachineCounts->execute(['needs_repair', 'under_maintenance']);
    $machineRow = $stmtMachineCounts->fetch() ?: [];

    $needsRepairCount = (int) ($machineRow['needs_repair_count'] ?? 0);
    $underMaintenanceCount = (int) ($machineRow['under_maintenance_count'] ?? 0);

    $whereSql = $statusFilter !== 'all' ? 'WHERE r.status = ?' : '';
    $reportsSql = "
        SELECT
            r.id,
            r.pc_number,
            lr.name AS room_name,
            r.issue_type,
            r.description,
            r.report_count,
            r.status,
            r.created_at,
            r.updated_at,
            r.resolved_at
        FROM reports AS r
        INNER JOIN machines AS m
            ON m.pc_number = r.pc_number
        INNER JOIN lab_rooms AS lr
            ON lr.id = m.lab_room_id
        {$whereSql}
        ORDER BY r.report_count DESC, r.created_at ASC, r.id ASC
    ";

    $stmtReports = $pdo->prepare($reportsSql);
    $stmtReports->execute($statusFilter !== 'all' ? [$statusFilter] : []);
    $reports = $stmtReports->fetchAll();

    $stmtMachines = $pdo->prepare(
        'SELECT
            m.pc_number,
            lr.name AS room_name,
            m.status,
            m.updated_at
         FROM machines AS m
         INNER JOIN lab_rooms AS lr
             ON lr.id = m.lab_room_id
         ORDER BY m.pc_number ASC'
    );
    $stmtMachines->execute();
    $machines = $stmtMachines->fetchAll();

    return [
        'open_reports_count'      => $openReportsCount,
        'needs_repair_count'      => $needsRepairCount,
        'under_maintenance_count' => $underMaintenanceCount,
        'reports'                 => $reports,
        'machines'                => $machines,
    ];
}

$statusFilter = resolve_status_filter($_GET['status'] ?? null);
$staffUsername = (string) ($_SESSION['staff_username'] ?? 'Attendant');
$flash = flash_get();

$openReportsCount = 0;
$needsRepairCount = 0;
$underMaintenanceCount = 0;
$reports = [];
$machines = [];
$loadError = null;

try {
    $pdo = require __DIR__ . '/../config/db.php';
    $data = load_dashboard_data($pdo, $statusFilter);
    $openReportsCount = $data['open_reports_count'];
    $needsRepairCount = $data['needs_repair_count'];
    $underMaintenanceCount = $data['under_maintenance_count'];
    $reports = $data['reports'];
    $machines = $data['machines'];
} catch (PDOException $e) {
    error_log('staff/dashboard.php PDO error: ' . $e->getMessage());
    $loadError = 'Could not load reports. Please try again later.';
} catch (Throwable $e) {
    error_log('staff/dashboard.php unexpected error: ' . $e->getMessage());
    $loadError = 'Could not load reports. Please try again later.';
}

$filterTitles = [
    'open'     => 'Open fault reports',
    'resolved' => 'Resolved fault reports',
    'all'      => 'All fault reports',
];
$tableCaption = $filterTitles[$statusFilter];

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LabPulse: Attendant Dashboard</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <header class="site-header">
        <div class="container header-inner">
            <div>
                <h1>LabPulse: Attendant Dashboard</h1>
                <p class="subtitle">Signed in as <strong><?= h($staffUsername) ?></strong></p>
            </div>
            <div class="header-actions">
                <a href="../index.php" class="btn btn-secondary">Student Grid</a>
                <form method="post" action="logout.php" class="logout-form">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-secondary">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main class="container main-content">
        <?php if ($flash !== null): ?>
            <?php
            $flashClass = $flash['type'] === 'error'
                ? 'status-banner--error'
                : ($flash['type'] === 'success' ? 'status-banner--success' : '');
            ?>
            <div class="status-banner <?= h($flashClass) ?>" role="status" aria-live="polite"><?= h($flash['message']) ?></div>
        <?php endif; ?>

        <?php if ($loadError !== null): ?>
            <div class="status-banner status-banner--error" role="alert"><?= h($loadError) ?></div>
        <?php endif; ?>

        <section class="summary-section" aria-labelledby="summary-heading">
            <h2 id="summary-heading" class="section-heading">Summary</h2>
            <div class="summary-grid">
                <article class="summary-card summary-card--open">
                    <p class="summary-label">Open Reports</p>
                    <p class="summary-value"><?= h($openReportsCount) ?></p>
                </article>
                <article class="summary-card summary-card--fault">
                    <p class="summary-label">Machines Needing Repair</p>
                    <p class="summary-value"><?= h($needsRepairCount) ?></p>
                </article>
                <article class="summary-card summary-card--maint">
                    <p class="summary-label">Machines Under Maintenance</p>
                    <p class="summary-value"><?= h($underMaintenanceCount) ?></p>
                </article>
            </div>
        </section>

        <section class="reports-section" aria-labelledby="reports-heading">
            <div class="reports-header">
                <h2 id="reports-heading" class="section-heading">Fault Reports</h2>
                <nav class="status-tabs" aria-label="Filter reports by status">
                    <a
                        href="dashboard.php?status=open"
                        class="status-tab"
                        <?= $statusFilter === 'open' ? 'aria-current="page"' : '' ?>
                    >Open</a>
                    <a
                        href="dashboard.php?status=resolved"
                        class="status-tab"
                        <?= $statusFilter === 'resolved' ? 'aria-current="page"' : '' ?>
                    >Resolved</a>
                    <a
                        href="dashboard.php?status=all"
                        class="status-tab"
                        <?= $statusFilter === 'all' ? 'aria-current="page"' : '' ?>
                    >All</a>
                </nav>
            </div>

            <?php if ($loadError === null && $reports === []): ?>
                <p class="empty-state">No reports match this filter.</p>
            <?php elseif ($reports !== []): ?>
                <div class="table-scroll">
                    <table class="reports-table">
                        <caption><?= h($tableCaption) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col">PC number</th>
                                <th scope="col">Room name</th>
                                <th scope="col">Issue type</th>
                                <th scope="col">Description</th>
                                <th scope="col">Report count</th>
                                <th scope="col">First reported</th>
                                <th scope="col">Last updated</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reports as $report): ?>
                                <?php
                                $descriptionText = trim((string) $report['description']);
                                $isOpen = ((string) $report['status']) === 'open';
                                ?>
                                <tr>
                                    <td>PC <?= h($report['pc_number']) ?></td>
                                    <td><?= h($report['room_name']) ?></td>
                                    <td><?= h(format_issue_label((string) $report['issue_type'])) ?></td>
                                    <td>
                                        <?php if ($descriptionText !== ''): ?>
                                            <?= h($descriptionText) ?>
                                        <?php else: ?>
                                            <span class="text-muted">No description</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= h($report['report_count']) ?></td>
                                    <td><?= h(format_timestamp((string) $report['created_at'])) ?></td>
                                    <td><?= h(format_timestamp((string) $report['updated_at'])) ?></td>
                                    <td>
                                        <?php if ($isOpen): ?>
                                            <form method="post" action="resolve.php" class="inline-action-form">
                                                <input type="hidden" name="report_id" value="<?= h($report['id']) ?>">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-primary btn-sm">Mark resolved</button>
                                            </form>
                                        <?php else: ?>
                                            Resolved on <?= h(format_timestamp($report['resolved_at'] !== null ? (string) $report['resolved_at'] : null)) ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="reports-section machines-section" aria-labelledby="machines-heading">
            <h2 id="machines-heading" class="section-heading">Workstations</h2>
            <?php if ($loadError === null && $machines === []): ?>
                <p class="empty-state">No workstations found.</p>
            <?php elseif ($machines !== []): ?>
                <div class="table-scroll">
                    <table class="reports-table">
                        <caption>Manual workstation status controls</caption>
                        <thead>
                            <tr>
                                <th scope="col">PC number</th>
                                <th scope="col">Room name</th>
                                <th scope="col">Current status</th>
                                <th scope="col">Last updated</th>
                                <th scope="col">Update status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($machines as $machine): ?>
                                <?php $currentStatus = (string) $machine['status']; ?>
                                <tr>
                                    <td>PC <?= h($machine['pc_number']) ?></td>
                                    <td><?= h($machine['room_name']) ?></td>
                                    <td><?= h(MACHINE_STATUS_LABELS[$currentStatus] ?? $currentStatus) ?></td>
                                    <td><?= h(format_timestamp((string) $machine['updated_at'])) ?></td>
                                    <td>
                                        <form method="post" action="update_machine.php" class="inline-action-form machine-status-form">
                                            <input type="hidden" name="pc_number" value="<?= h($machine['pc_number']) ?>">
                                            <?= csrf_field() ?>
                                            <label for="machine-status-<?= h($machine['pc_number']) ?>" class="sr-only">
                                                Status for PC <?= h($machine['pc_number']) ?>
                                            </label>
                                            <select
                                                id="machine-status-<?= h($machine['pc_number']) ?>"
                                                name="status"
                                                class="status-select"
                                            >
                                                <?php foreach (MACHINE_STATUS_LABELS as $statusValue => $statusLabel): ?>
                                                    <option
                                                        value="<?= h($statusValue) ?>"
                                                        <?= $currentStatus === $statusValue ? 'selected' : '' ?>
                                                    ><?= h($statusLabel) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-secondary btn-sm">Update status</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
