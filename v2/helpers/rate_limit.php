<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/idempotency.php';

/**
 * Atomic fixed-window counter (BE-CORE-08).
 *
 * Increments the counter for $scope in the current window and returns TRUE when this request
 * is over $max, i.e. the caller must reject it. The request is counted before any work is done.
 * The upsert takes a row lock, so N parallel requests are serialized and at most $max of them
 * pass per window, however many arrive at once.
 *
 * Requires CORE_SCHEMA.rate_limit_counter (see docs/migrations/v63_atomic_otp_rate_limit.md).
 */
function consumeRateLimit($conn, string $scope, int $max, int $window_minutes): bool {
    $window_seconds = $window_minutes * 60;
    $window_start   = intdiv(time(), $window_seconds) * $window_seconds;

    $stmt = $conn->prepare(
        "INSERT INTO " . CORE_SCHEMA . ".rate_limit_counter (scope_key, window_start, cnt)
         VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE cnt = LAST_INSERT_ID(cnt + 1)"
    );
    $stmt->bind_param('si', $scope, $window_start);
    $stmt->execute();
    $is_new_row = $stmt->affected_rows === 1; // 1 = new row inserted, 2 = existing row incremented
    $stmt->close();

    // LAST_INSERT_ID(expr) in the upsert returns the post-increment value on this connection.
    $count = $is_new_row ? 1 : (int)$conn->query('SELECT LAST_INSERT_ID()')->fetch_row()[0];

    // Occasional cleanup of windows older than a day, so the table does not grow forever.
    // Bounded (LIMIT 500) and index-backed (window_start, migration 2026-12-25_rate_limit_counter_window_index.sql),
    // so one request never scans or locks the whole table (R2-BE-46).
    if (random_int(1, 100) === 1) {
        $stmt = $conn->prepare("DELETE FROM " . CORE_SCHEMA . ".rate_limit_counter WHERE window_start < ? LIMIT 500");
        $cutoff = time() - 86400;
        $stmt->bind_param('i', $cutoff);
        $stmt->execute();
        $stmt->close();
    }

    return $count > $max;
}

/**
 * Gives back one unit taken by consumeRateLimit() in the current window. Used when an attempt that was
 * counted turns out to be legitimate (e.g. a successful login after the counter was taken before the
 * password check). Never goes below zero.
 */
function releaseRateLimit($conn, string $scope, int $window_minutes): void {
    $window_seconds = $window_minutes * 60;
    $window_start   = intdiv(time(), $window_seconds) * $window_seconds;
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".rate_limit_counter SET cnt = cnt - 1
         WHERE scope_key = ? AND window_start = ? AND cnt > 0"
    );
    $stmt->bind_param('si', $scope, $window_start);
    $stmt->execute();
    $stmt->close();
}

/** Current count of a scope in the window, without counting this call. */
function currentRateLimitCount($conn, string $scope, int $window_minutes): int {
    $window_seconds = $window_minutes * 60;
    $window_start   = intdiv(time(), $window_seconds) * $window_seconds;
    $stmt = $conn->prepare(
        "SELECT cnt FROM " . CORE_SCHEMA . ".rate_limit_counter WHERE scope_key = ? AND window_start = ? LIMIT 1"
    );
    $stmt->bind_param('si', $scope, $window_start);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['cnt'] ?? 0);
}

// LEGACY: check-then-act over the audit `log` table. Racy: the row is written only after the request
// finishes, so parallel requests all pass. New code must use consumeRateLimit(). Still used only by
// profile/index.php and subscription/public.php (R2-BE-26: login, send-otp, forgot-password and verify-email
// moved to consumeRateLimit()).
function checkRateLimitByEmail($conn, string $email, string $action, int $max, int $window_minutes): bool {
    $pattern = $action . '%';
    $stmt    = $conn->prepare(
        "SELECT COUNT(*) AS cnt FROM " . CORE_SCHEMA . ".log
         WHERE actor_username = ? AND module = 'auth' AND action LIKE ? AND app_id = ?
           AND occurred_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)"
    );
    if (!$stmt) return false;
    $app_id = APP_ID;
    $stmt->bind_param('sssi', $email, $pattern, $app_id, $window_minutes);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['cnt'] ?? 0) >= $max;
}

function checkRateLimitByIP($conn, string $ip, string $action_prefix, int $max, int $window_minutes): bool {
    $pattern = $action_prefix . '%';
    $stmt    = $conn->prepare(
        "SELECT COUNT(*) AS cnt FROM " . CORE_SCHEMA . ".log
         WHERE ip_address = ? AND module = 'auth' AND action LIKE ? AND app_id = ?
           AND occurred_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)"
    );
    if (!$stmt) return false;
    $app_id = APP_ID;
    $stmt->bind_param('sssi', $ip, $pattern, $app_id, $window_minutes);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['cnt'] ?? 0) >= $max;
}

// ── Per-user throttle for all authenticated API requests (BE-CORE-16 / BE-HLP-01) ─────────────

const API_RATE_LIMIT_PER_MINUTE       = 300; // every authenticated request, per user
const API_HEAVY_RATE_LIMIT_PER_MINUTE = 60;  // dashboard, analytics, search, reports, export: per user
const IDEMPOTENCY_TTL_SECONDS         = 86400;

// Modules whose queries scan a lot of ledger data. Matched on the module segment or an "export" segment.
// BE-52: trial-balance, vat-report, dan cash-flow ikut dibatasi (laporan berat yang dibaca berulang).
const API_HEAVY_MODULES = [
    'dashboard', 'analytics', 'search',
    'sales-report', 'ar-ap-report', 'profit-loss', 'balance-sheet',
    'general-ledger', 'cash-book', 'cogs-report',
    'trial-balance', 'vat-report', 'cash-flow',
];

function isHeavyApiRoute(string $module, array $parts): bool {
    return in_array($module, API_HEAVY_MODULES, true) || in_array('export', $parts, true);
}

/**
 * Counts the request against the user's windows. Fails open on a counter error (logged), so a missing
 * rate_limit_counter table cannot take the whole API down; the migration must still be applied.
 */
function enforceApiRateLimit($conn, string $user_id, bool $heavy): void {
    $msg = 'Rate limit exceeded. Please try again later.';
    try {
        if (consumeRateLimit($conn, 'api:user:' . $user_id, API_RATE_LIMIT_PER_MINUTE, 1)) {
            jsonResponse(429, $msg);
        }
        if ($heavy && consumeRateLimit($conn, 'api-heavy:user:' . $user_id, API_HEAVY_RATE_LIMIT_PER_MINUTE, 1)) {
            jsonResponse(429, $msg);
        }
    } catch (Throwable $e) {
        error_log('[rate_limit] counter unavailable, request allowed: ' . $e->getMessage());
    }
}

/**
 * Rejects a request whose body is not JSON. Only applies when there is a body, so body-less POST
 * actions (e.g. logout) still work. $exempt is for routes that take multipart or signed payloads.
 */
function enforceJsonRequestBody(bool $exempt): void {
    if ($exempt) return;
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST', 'PUT', 'PATCH'], true)) return;

    $body = file_get_contents('php://input');
    if ($body === false || $body === '') return;

    $content_type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!str_contains($content_type, 'application/json')) {
        jsonResponse(415, 'Content-Type must be application/json');
    }
    // R2-BE-82: a broken JSON body is the client's error (400), not a server fault (500).
    if (json_decode($body, true) === null && json_last_error() !== JSON_ERROR_NONE) {
        jsonResponse(400, 'Request body is not valid JSON');
    }
}

function validateJsonContentType(): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) return;

    $content_type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!str_contains($content_type, 'application/json')) {
        jsonResponse(415, 'Content-Type must be application/json');
    }
}

function applyAuthedRequestGuards($conn, string $user_id): void {
    static $applied = false;
    if ($applied) return; // requireAuth() can run more than once in a request
    $applied = true;

    enforceApiRateLimit($conn, $user_id, !empty($GLOBALS['_api_heavy']));
    beginIdempotentRequest($conn, $user_id);
}
