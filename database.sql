-- ============================================================================
-- Project:      LabPulse (University Computer Lab Fault-Tracking System)
-- File:         database.sql
-- Purpose:      Builds the complete LabPulse database schema from scratch,
--               inserts initial seed data, and provides verification queries.
-- Requirements: MySQL 5.7+ or MariaDB 10.2+ (required for STORED generated columns)
-- Usage:        Select or create your target database first (e.g., USE labpulse;),
--               then import/run this file. Safe to run repeatedly from scratch.
-- ============================================================================

-- Drop tables in reverse dependency order so re-running is safe without
-- disabling foreign key checks.
DROP TABLE IF EXISTS submission_log;
DROP TABLE IF EXISTS staff;
DROP TABLE IF EXISTS reports;
DROP TABLE IF EXISTS machines;
DROP TABLE IF EXISTS lab_rooms;

-- ----------------------------------------------------------------------------
-- Table 1: lab_rooms
-- Stores the university computer lab rooms that contain monitored workstations.
-- Enforces unique room names so multiple labs can be supported cleanly.
-- ----------------------------------------------------------------------------
CREATE TABLE lab_rooms (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lab_rooms_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table 2: machines
-- Represents physical lab PCs identified by their human-visible PC number and
-- mapped to a (row_pos, col_pos) cell in a lab room's visual grid.
-- ----------------------------------------------------------------------------
CREATE TABLE machines (
    pc_number SMALLINT UNSIGNED NOT NULL,
    lab_room_id INT UNSIGNED NOT NULL,
    row_pos TINYINT UNSIGNED NOT NULL,
    col_pos TINYINT UNSIGNED NOT NULL,
    status ENUM('working', 'needs_repair', 'under_maintenance') NOT NULL DEFAULT 'working',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pc_number),
    UNIQUE KEY uq_machines_room_grid (lab_room_id, row_pos, col_pos),
    CONSTRAINT fk_machines_lab_room
        FOREIGN KEY (lab_room_id) REFERENCES lab_rooms (id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table 3: reports
-- Tracks student-submitted fault reports for each PC along with resolution state.
-- Preserves resolved reports for audit history while deduplicating active faults.
-- ----------------------------------------------------------------------------
CREATE TABLE reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    pc_number SMALLINT UNSIGNED NOT NULL,
    issue_type ENUM('keyboard', 'mouse', 'monitor', 'compiler_missing', 'internet', 'other') NOT NULL,
    description VARCHAR(300) NOT NULL DEFAULT '',
    report_count INT UNSIGNED NOT NULL DEFAULT 1,
    status ENUM('open', 'resolved') NOT NULL DEFAULT 'open',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    resolved_at TIMESTAMP NULL DEFAULT NULL,
    -- Key design decision: MySQL and MariaDB allow multiple NULL values in a
    -- UNIQUE index. When status = 'open', open_key holds '<pc_number>|<issue_type>',
    -- ensuring only one open report can exist per PC and issue type. Once resolved,
    -- open_key evaluates to NULL, keeping resolved history intact while allowing
    -- the same PC to break again later and receive a brand-new open report.
    open_key VARCHAR(40) GENERATED ALWAYS AS (
        IF(status = 'open', CONCAT(pc_number, '|', issue_type), NULL)
    ) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reports_open_key (open_key),
    KEY idx_reports_status (status),
    KEY idx_reports_pc_status (pc_number, status),
    CONSTRAINT fk_reports_machine
        FOREIGN KEY (pc_number) REFERENCES machines (pc_number)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table 4: staff
-- Stores lab attendant accounts for authenticating into the staff dashboard.
-- Only PHP password_hash() digests are persisted; never store plain-text passwords.
-- ----------------------------------------------------------------------------
CREATE TABLE staff (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(50) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_staff_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table 5: submission_log
-- Logs recent report submissions by hashed client key and PC for server-side
-- rate limiting, avoiding raw IP storage while backing up frontend cooldowns.
-- ----------------------------------------------------------------------------
CREATE TABLE submission_log (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    pc_number SMALLINT UNSIGNED NOT NULL,
    client_key VARCHAR(64) NOT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_submission_log_rate_limit (client_key, pc_number, submitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Seed Data
-- ============================================================================

INSERT INTO lab_rooms (name) VALUES ('Computer Lab 1');

SET @lab_room_id = LAST_INSERT_ID();

-- 20 workstations arranged in a 4-row by 5-column visual grid (PCs 1 to 20).
INSERT INTO machines (pc_number, lab_room_id, row_pos, col_pos, status) VALUES
    -- Row 1: PCs 1 to 5
    (1,  @lab_room_id, 1, 1, 'working'),
    (2,  @lab_room_id, 1, 2, 'working'),
    (3,  @lab_room_id, 1, 3, 'working'),
    (4,  @lab_room_id, 1, 4, 'working'),
    (5,  @lab_room_id, 1, 5, 'working'),
    -- Row 2: PCs 6 to 10
    (6,  @lab_room_id, 2, 1, 'working'),
    (7,  @lab_room_id, 2, 2, 'working'),
    (8,  @lab_room_id, 2, 3, 'working'),
    (9,  @lab_room_id, 2, 4, 'working'),
    (10, @lab_room_id, 2, 5, 'working'),
    -- Row 3: PCs 11 to 15
    (11, @lab_room_id, 3, 1, 'working'),
    (12, @lab_room_id, 3, 2, 'working'),
    (13, @lab_room_id, 3, 3, 'working'),
    (14, @lab_room_id, 3, 4, 'working'),
    (15, @lab_room_id, 3, 5, 'working'),
    -- Row 4: PCs 16 to 20
    (16, @lab_room_id, 4, 1, 'working'),
    (17, @lab_room_id, 4, 2, 'working'),
    (18, @lab_room_id, 4, 3, 'working'),
    (19, @lab_room_id, 4, 4, 'working'),
    (20, @lab_room_id, 4, 5, 'working');

-- ----------------------------------------------------------------------------
-- Creating the First Staff User (Commented Example)
-- Never commit or seed a real or placeholder password hash directly in SQL.
--
-- Option A: Run this one-line PHP command once in your terminal to generate a hash:
--   php -r "echo password_hash('ReplaceWithAStrongPassword', PASSWORD_DEFAULT) . PHP_EOL;"
--
-- Then paste the generated hash into the SQL statement below and execute it:
--   INSERT INTO staff (username, password_hash)
--   VALUES ('attendant', '<paste_generated_password_hash_here>');
--
-- Option B: Or run this short one-time PHP script with your PDO connection:
--   <?php
--   $hash = password_hash('ReplaceWithAStrongPassword', PASSWORD_DEFAULT);
--   $stmt = $pdo->prepare('INSERT INTO staff (username, password_hash) VALUES (?, ?)');
--   $stmt->execute(['attendant', $hash]);
-- ----------------------------------------------------------------------------

-- ============================================================================
-- Verification Queries (Commented - uncomment individually to test)
-- ============================================================================

-- 1. Count machines per room (expected: Computer Lab 1 -> 20):
-- SELECT r.id, r.name, COUNT(m.pc_number) AS machine_count
-- FROM lab_rooms AS r
-- LEFT JOIN machines AS m ON m.lab_room_id = r.id
-- GROUP BY r.id, r.name;

-- 2. Show the 4x5 visual grid layout ordered by room, row, and column:
-- SELECT r.name AS lab_room, m.row_pos, m.col_pos, m.pc_number, m.status
-- FROM machines AS m
-- INNER JOIN lab_rooms AS r ON r.id = m.lab_room_id
-- ORDER BY r.id, m.row_pos, m.col_pos;

-- 3. Prove open_key prevents duplicate open reports for the same PC and issue type:
--    Step 3a: Insert an initial open report (expected: succeeds, open_key = '1|keyboard'):
-- INSERT INTO reports (pc_number, issue_type, description)
-- VALUES (1, 'keyboard', 'Spacebar key is stuck');
--
--    Step 3b: Insert a duplicate open report for PC 1 / keyboard
--    (expected: FAILS with ERROR 1062 Duplicate entry '1|keyboard' for key 'uq_reports_open_key'):
-- INSERT INTO reports (pc_number, issue_type, description)
-- VALUES (1, 'keyboard', 'Several keys are unresponsive');

-- 4. Prove resolved reports preserve history for the same PC and issue type:
--    (expected: SUCCEEDS because open_key evaluates to NULL when status = 'resolved';
--     you can run this multiple times for historical incidents and both rows remain):
-- INSERT INTO reports (pc_number, issue_type, description, status, resolved_at)
-- VALUES (1, 'keyboard', 'Replaced loose USB keyboard earlier this semester', 'resolved', CURRENT_TIMESTAMP);
--
--    Optional cleanup after running verification tests 3 and 4:
-- DELETE FROM reports WHERE pc_number = 1;
