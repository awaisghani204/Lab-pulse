<?php

declare(strict_types=1);

/**
 * LabPulse - Fault Report Submission API (POST /api/submit_report.php)
 *
 * Public endpoint used by students to report faults on a lab workstation.
 */

const ALLOWED_ISSUE_TYPES = [
    'keyboard',
    'mouse',
    'monitor',
    'compiler_missing',
    'internet',
    'other',
];

const RATE_LIMIT_SECONDS = 60;

/**
 * Send a JSON response with cache/content-type headers and exit.
 *
 * @param array<string, mixed> $data
 */
function send_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        http_response_code(500);
        echo '{"error":"Server error. Please try again later."}';
        exit;
    }

    echo $json;
    exit;
}

/**
 * Validate and trim report input from $_POST without stripping or altering content.
 *
 * @return array{
 *     errors: array<string, string>,
 *     pc_number: ?int,
 *     issue_type: string,
 *     description: string
 * }
 */
function parse_and_validate_input(array $post): array
{
    $errors = [];

    $rawPc = $post['pc_number'] ?? null;
    $pcNumber = null;
    if ($rawPc === null || is_array($rawPc)) {
        $errors['pc_number'] = 'PC number is required and must be a positive integer.';
    } else {
        $validatedPc = filter_var(trim((string) $rawPc), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($validatedPc === false) {
            $errors['pc_number'] = 'PC number must be a positive integer.';
        } else {
            $pcNumber = (int) $validatedPc;
        }
    }

    $rawIssueType = $post['issue_type'] ?? null;
    $issueType = is_string($rawIssueType) ? trim($rawIssueType) : '';
    if (!in_array($issueType, ALLOWED_ISSUE_TYPES, true)) {
        $errors['issue_type'] = 'Issue type must be one of: ' . implode(', ', ALLOWED_ISSUE_TYPES) . '.';
    }

    $rawDescription = $post['description'] ?? '';
    $description = '';
    if (!is_string($rawDescription)) {
        $errors['description'] = 'Description must be plain text.';
    } else {
        // Store plain text only; output escaping happens when rendering HTML.
        $description = trim($rawDescription);
        if (mb_strlen($description, 'UTF-8') > 300) {
            $errors['description'] = 'Description must be 300 characters or fewer.';
        }
    }

    return [
        'errors'      => $errors,
        'pc_number'   => $pcNumber,
        'issue_type'  => $issueType,
        'description' => $description,
    ];
}

/**
 * Return remaining cooldown seconds if this client already reported this PC recently.
 */
function get_rate_limit_retry_after(PDO $pdo, string $clientKey, int $pcNumber): ?int
{
    // Rate limiting uses submission_log in MySQL rather than PHP sessions because
    // sessions/cookies are trivial to clear or bypass. Note: on localhost every
    // student shares 127.0.0.1, so testing with two browsers looks like the same client.
    $stmt = $pdo->prepare(
        'SELECT TIMESTAMPDIFF(SECOND, submitted_at, NOW()) AS elapsed_seconds
         FROM submission_log
         WHERE client_key = ?
           AND pc_number = ?
           AND submitted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
         ORDER BY submitted_at DESC, id DESC
         LIMIT 1'
    );
    $stmt->execute([$clientKey, $pcNumber, RATE_LIMIT_SECONDS]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    $elapsed = max(0, (int) $row['elapsed_seconds']);
    if ($elapsed >= RATE_LIMIT_SECONDS) {
        return null;
    }

    return RATE_LIMIT_SECONDS - $elapsed;
}

/**
 * Insert or increment the open report, update machine status if working, and log submission.
 *
 * @return array{
 *     status_code: int,
 *     report_id: int,
 *     pc_number: int,
 *     report_count: int,
 *     action: string,
 *     machine_status: string
 * }
 */
function persist_report(
    PDO $pdo,
    int $pcNumber,
    string $issueType,
    string $description,
    string $clientKey
): array {
    // Two students reporting the same PC and issue simultaneously can race past the
    // SELECT check before either inserts. If the INSERT fails with SQLSTATE 23000
    // (duplicate key on reports.open_key), roll back and retry the whole transaction
    // once so the second request cleanly takes the increment path.
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $pdo->beginTransaction();

        try {
            $stmtMachine = $pdo->prepare('SELECT status FROM machines WHERE pc_number = ? FOR UPDATE');
            $stmtMachine->execute([$pcNumber]);
            $machine = $stmtMachine->fetch();

            if ($machine === false) {
                $pdo->rollBack();
                send_json([
                    'error'  => 'Validation failed.',
                    'errors' => ['pc_number' => 'Selected PC does not exist.'],
                ], 422);
            }

            $stmtFind = $pdo->prepare(
                "SELECT id, report_count
                 FROM reports
                 WHERE pc_number = ? AND issue_type = ? AND status = 'open'
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmtFind->execute([$pcNumber, $issueType]);
            $openReport = $stmtFind->fetch();

            if ($openReport !== false) {
                $reportId = (int) $openReport['id'];
                $stmtUpdate = $pdo->prepare(
                    'UPDATE reports
                     SET report_count = report_count + 1,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                );
                $stmtUpdate->execute([$reportId]);

                $reportCount = (int) $openReport['report_count'] + 1;
                $action = 'incremented';
                $statusCode = 200;
            } else {
                $stmtInsert = $pdo->prepare(
                    "INSERT INTO reports (pc_number, issue_type, description, report_count, status)
                     VALUES (?, ?, ?, 1, 'open')"
                );
                $stmtInsert->execute([$pcNumber, $issueType, $description]);

                $reportId = (int) $pdo->lastInsertId();
                $reportCount = 1;
                $action = 'created';
                $statusCode = 201;
            }

            $machineStatus = (string) $machine['status'];
            if ($machineStatus === 'working') {
                $stmtMachineUpdate = $pdo->prepare(
                    "UPDATE machines SET status = 'needs_repair' WHERE pc_number = ?"
                );
                $stmtMachineUpdate->execute([$pcNumber]);
                $machineStatus = 'needs_repair';
            }

            $stmtLog = $pdo->prepare(
                'INSERT INTO submission_log (pc_number, client_key) VALUES (?, ?)'
            );
            $stmtLog->execute([$pcNumber, $clientKey]);

            $pdo->commit();

            return [
                'status_code'    => $statusCode,
                'report_id'      => $reportId,
                'pc_number'      => $pcNumber,
                'report_count'   => $reportCount,
                'action'         => $action,
                'machine_status' => $machineStatus,
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ((string) $e->getCode() === '23000' && $attempt === 0) {
                continue;
            }

            throw $e;
        }
    }

    throw new RuntimeException('Failed to persist report after retry.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    send_json(['error' => 'Method not allowed. Use POST.'], 405);
}

$parsed = parse_and_validate_input($_POST);
$errors = $parsed['errors'];
$pcNumber = $parsed['pc_number'];
$issueType = $parsed['issue_type'];
$description = $parsed['description'];

$pdo = null;

try {
    $pdo = require __DIR__ . '/../config/db.php';

    if ($pcNumber !== null) {
        $stmtExists = $pdo->prepare('SELECT 1 FROM machines WHERE pc_number = ?');
        $stmtExists->execute([$pcNumber]);
        if ($stmtExists->fetchColumn() === false) {
            $errors['pc_number'] = 'Selected PC does not exist.';
        }
    }

    if ($errors !== []) {
        send_json([
            'error'  => 'Validation failed.',
            'errors' => $errors,
        ], 422);
    }

    $clientKey = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $retryAfter = get_rate_limit_retry_after($pdo, $clientKey, $pcNumber);
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        send_json([
            'error'       => 'Please wait before submitting another report for this PC.',
            'retry_after' => $retryAfter,
        ], 429);
    }

    $result = persist_report($pdo, $pcNumber, $issueType, $description, $clientKey);
    $statusCode = $result['status_code'];
    unset($result['status_code']);

    send_json($result, $statusCode);
} catch (PDOException $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('POST /api/submit_report.php PDO error: ' . $e->getMessage());
    send_json(['error' => 'Server error. Please try again later.'], 500);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('POST /api/submit_report.php unexpected error: ' . $e->getMessage());
    send_json(['error' => 'Server error. Please try again later.'], 500);
}
