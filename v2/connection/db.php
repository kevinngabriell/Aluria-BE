<?php
require_once __DIR__ . '/../config.php';

// $reconnect = true drops the cached handle and opens a new one. Only the long-running WebSocket
// daemon needs it: its single handle can go stale ("MySQL server has gone away") after wait_timeout.
function getConn(bool $reconnect = false): mysqli {
    static $instance = null;
    if ($reconnect) $instance = null;
    if ($instance !== null) return $instance;

    $host = (APP_ENV === 'production') ? '127.0.0.1' : $_ENV['DB_HOST'] ?? '127.0.0.1';
    $port = (int)($_ENV['DB_PORT'] ?? 3306);
    $user = $_ENV['DB_USER'] ?? '';
    $pass = $_ENV['DB_PASS'] ?? '';

    // Fail fast (BE-CORE-31): an empty user fails here with a clear error, not as an opaque login failure.
    if (trim($user) === '') {
        throw new RuntimeException('DB_USER must be configured in .env', 500);
    }

    // BE-TRX-26: set the mysqli error mode explicitly instead of relying on the PHP default.
    // ERROR|STRICT makes every failing query throw mysqli_sql_exception, so callers can catch a
    // specific errno (e.g. 1062 duplicate key). Without this, a failing mysqli_query() returns false
    // and the `else` fallback branches are the only thing handling it. Set before connecting so the
    // connect failure path is covered too.
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    try {
        $instance = new mysqli($host, $user, $pass, '', $port);
    } catch (mysqli_sql_exception $e) {
        // PHP 8.1+ mysqli throws on connect failure instead of setting connect_error.
        // Log the detail and throw a generic error; the global exception handler (general.php)
        // sends the standard JSON envelope.
        error_log('Database connection failed: [' . $e->getCode() . '] ' . $e->getMessage());
        throw new RuntimeException('Database connection failed', 500, $e);
    }

    $instance->set_charset('utf8mb4');
    $instance->query("SET time_zone = '+07:00'");

    return $instance;
}
