<?php

declare(strict_types=1);

/**
 * LabPulse Database Connection Factory
 *
 * Usage:
 *   $pdo = require __DIR__ . '/../config/db.php';
 *
 * Reads credentials from config/config.local.php and returns a shared PDO
 * instance configured for exceptions, native prepared statements, and
 * associative array fetches.
 */

if (!function_exists('labpulse_connect_db')) {
    /**
     * Create (or return the request-cached) PDO connection for LabPulse.
     *
     * @throws RuntimeException When config/config.local.php is missing or invalid.
     * @throws PDOException When connecting to MySQL/MariaDB fails.
     */
    function labpulse_connect_db(): PDO
    {
        static $pdo = null;
        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $configPath = __DIR__ . '/config.local.php';
        if (!is_file($configPath)) {
            throw new RuntimeException(
                'Missing config/config.local.php. Copy config/config.example.php to config/config.local.php and configure your database credentials.'
            );
        }

        $config = require $configPath;
        if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
            throw new RuntimeException('Invalid database configuration in config/config.local.php.');
        }

        $db = $config['db'];
        $host = isset($db['host']) && is_string($db['host']) && $db['host'] !== '' ? $db['host'] : null;
        $name = isset($db['name']) && is_string($db['name']) && $db['name'] !== '' ? $db['name'] : null;
        $user = isset($db['user']) && is_string($db['user']) && $db['user'] !== '' ? $db['user'] : null;
        $pass = $db['pass'] ?? '';
        $port = isset($db['port']) ? (int) $db['port'] : 3306;
        $charset = isset($db['charset']) && is_string($db['charset']) && $db['charset'] !== '' ? $db['charset'] : 'utf8mb4';

        if ($host === null || $name === null || $user === null || !is_string($pass) || $port <= 0) {
            throw new RuntimeException('Incomplete or invalid database credentials in config/config.local.php.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
        } catch (PDOException $e) {
            // Log server-side and rethrow without $e as previous so constructor credentials stay out of stack traces.
            error_log('LabPulse DB connection failed: ' . $e->getMessage());
            throw new PDOException('Database connection failed.');
        }

        return $pdo;
    }
}

return labpulse_connect_db();
