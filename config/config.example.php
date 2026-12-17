<?php

declare(strict_types=1);

/**
 * LabPulse Local Configuration Template
 *
 * Copy this file to config/config.local.php and fill in your database
 * credentials. config/config.local.php is gitignored and must never be committed.
 */

return [
    'db' => [
        // Use 127.0.0.1 instead of localhost on Windows/XAMPP to avoid IPv6 lookup delays.
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'labpulse',
        'charset' => 'utf8mb4',
        // Default XAMPP local development credentials; use a least-privilege DB user in production.
        'user'    => 'root',
        'pass'    => '',
    ],
];
