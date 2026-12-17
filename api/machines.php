<?php

declare(strict_types=1);

/**
 * LabPulse - Read-only Lab Grid API (GET /api/machines.php)
 *
 * Public endpoint: students need to view the live lab workstation grid without logging in.
 */

/**
 * Send a JSON response with security/cache headers and terminate execution.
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

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    send_json(['error' => 'Method not allowed. Use GET.'], 405);
}

$roomId = null;
if (array_key_exists('room_id', $_GET)) {
    $validated = filter_var($_GET['room_id'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($validated === false) {
        send_json(['error' => 'Invalid room_id. Must be a positive integer.'], 422);
    }
    $roomId = (int) $validated;
}

try {
    $pdo = require __DIR__ . '/../config/db.php';

    // Public endpoint: no session or auth check because students load the grid anonymously.
    // The subquery aggregates open reports per PC first so the LEFT JOIN never duplicates
    // machine rows, and COALESCE converts NULL counts (machines with no open reports) to 0.
    $whereClause = $roomId !== null ? 'WHERE m.lab_room_id = :room_id' : '';
    $sql = "
        SELECT
            m.pc_number,
            m.lab_room_id AS room_id,
            r.name AS room_name,
            m.row_pos,
            m.col_pos,
            m.status,
            COALESCE(open_rep.open_reports, 0) AS open_reports
        FROM machines AS m
        INNER JOIN lab_rooms AS r
            ON r.id = m.lab_room_id
        LEFT JOIN (
            SELECT
                pc_number,
                COUNT(*) AS open_reports
            FROM reports
            WHERE status = 'open'
            GROUP BY pc_number
        ) AS open_rep
            ON open_rep.pc_number = m.pc_number
        {$whereClause}
        ORDER BY m.row_pos ASC, m.col_pos ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($roomId !== null ? [':room_id' => $roomId] : []);
    $rows = $stmt->fetchAll();

    $machines = array_map(
        static fn (array $row): array => [
            'pc_number'    => (int) $row['pc_number'],
            'room_id'      => (int) $row['room_id'],
            'room_name'    => (string) $row['room_name'],
            'row_pos'      => (int) $row['row_pos'],
            'col_pos'      => (int) $row['col_pos'],
            'status'       => (string) $row['status'],
            'open_reports' => (int) $row['open_reports'],
        ],
        $rows
    );

    send_json([
        'machines'     => $machines,
        'generated_at' => gmdate('c'),
    ]);
} catch (PDOException $e) {
    error_log('GET /api/machines.php failed: ' . $e->getMessage());
    send_json(['error' => 'Server error. Please try again later.'], 500);
} catch (Throwable $e) {
    error_log('GET /api/machines.php unexpected error: ' . $e->getMessage());
    send_json(['error' => 'Server error. Please try again later.'], 500);
}
