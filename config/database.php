<?php
require_once __DIR__ . '/app.php';

$host = (string) env('DB_HOST', '127.0.0.1');
$port = (string) env('DB_PORT', '3306');
$db   = (string) env('DB_NAME', 'finalyearproject_db');
$user = (string) env('DB_USER', 'root');
$pass = (string) env('DB_PASS', '');

try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_BOTH,
        ]
    );
    // Same rules as a default MySQL 8 production server, so invalid data
    // fails loudly in development instead of being silently truncated.
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(503);
    exit(APP_DEBUG
        ? 'Database connection failed: ' . htmlspecialchars($e->getMessage())
        : 'The service is temporarily unavailable. Please try again shortly.');
}
