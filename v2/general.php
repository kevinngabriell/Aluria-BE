<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers/error_handler.php';
require_once __DIR__ . '/helpers/rate_limit.php';
require_once __DIR__ . '/helpers/uuid.php';
require_once __DIR__ . '/helpers/document_common.php'; // BE-TRX-23/24: status id, company code, roman month
require_once __DIR__ . '/helpers/pagination.php';      // BE-TRX-23: resolveListPaging() for every list endpoint
require_once __DIR__ . '/helpers/sql_numeric.php';
require_once __DIR__ . '/helpers/tenant_guard.php'; // BE-TRX-15
require_once __DIR__ . '/helpers/permission.php';
require_once __DIR__ . '/helpers/route.php';
require_once __DIR__ . '/helpers/validation.php';

// CORS is owned by nginx only (dev: /opt/homebrew/etc/nginx/servers/venken-api-local.conf,
// prod: deploy/nginx/venken-api-cors.conf). PHP must not send Access-Control-* headers:
// a second source produces duplicate or wildcard ACAO values that browsers reject.

header('Content-Type: application/json');
header('X-API-Version: 2.0');

// Security headers for every API response (BE-CORE-28: they were copied into each auth file).
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

require_once __DIR__ . '/connection/db.php';
require_once __DIR__ . '/helpers/jwt.php';
require_once __DIR__ . '/helpers/auth_state.php';
require_once __DIR__ . '/helpers/session.php';
require_once __DIR__ . '/helpers/client_ip.php';

// Handlers are installed before getConn(), so a DB connection failure also leaves as the
// standard JSON envelope with an error_id (BE-CORE-30).
$uri_for_log = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
initRequestLogger($uri_for_log);

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof Exception && ($e->getCode() === 401 || $e->getCode() === 403)) {
        $http_code = $e->getCode();
        setRequestException($e);
        setRequestOutcome($http_code, $http_code === 401 ? 'ERR_AUTH' : 'ERR_FORBIDDEN', $e->getMessage());
        errorResponse($http_code, $e->getMessage());
    }
    setRequestException($e);
    setRequestOutcome(500, 'ERR_INTERNAL', $e->getMessage());
    errorResponse(500, 'An unexpected error occurred. Reference ID: ' . requestId(), logException($e));
});

// Only real problems become exceptions. Deprecations and notices are logged and the request continues,
// so a minor PHP upgrade cannot turn every endpoint into a 500.
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if ($severity & (E_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR)) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    error_log("PHP notice (severity $severity): $message in $file:$line");
    return true;
});

$conn = getConn();

/**
 * @deprecated Thin wrapper over respond() (helpers/response.php). New code: call respond() directly.
 */
function jsonResponse($code, $message, $data = []): void {
    respond((int)$code, (string)$message, $data);
}

function cleanInput(string $value): string {
    // getConn() is a per-process singleton, so this is the same connection as the global $conn,
    // without depending on a variable that only exists when index.php has run (BE-CORE-27).
    return mysqli_real_escape_string(getConn(), trim($value));
}

// BE-TRX-25: an id taken from the URL is checked once, before any SQL. The charset is strict
// enough that no quote or SQL metacharacter can get through, so even a caller that forgets to
// escape is safe. It is deliberately not a strict UUID check: older rows may carry non-UUID ids
// (uniqid() before BE-CORE-29), and a strict check would 404 them.
// Responds 404 and exits when the id is not safe; otherwise returns it unchanged.
function requireSafeIdOrNotFound($id, string $not_found_message): string {
    $id = (string)$id;
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
        jsonResponse(404, $not_found_message);
    }
    return $id;
}

function input(): array {
    return json_decode(file_get_contents('php://input'), true) ?? [];
}

function requireAuth(): array {
    try {
        $payload = JWT::fromRequest();

        // Re-check the session on every request. The token alone is not enough:
        // suspended users, inactive companies, and tokens revoked by a password
        // reset or logout-all must be rejected even before `exp`.
        $state = fetchAuthState(getConn(), (string)($payload['user_id'] ?? ''));
        if (!isAuthStateValid($state, $payload)) {
            throw new Exception('Session is no longer valid. Please log in again.', 401);
        }
        // The device session behind this token must still be open (single-device revoke, BE-CORE-24).
        if (!sessionAllowsRequest(getConn(), $payload, (int)$state['token_version'])) {
            throw new Exception('Session is no longer valid. Please log in again.', 401);
        }

        // Role, position and company come from the DB, not the token. A role change
        // or company move applies on the next request instead of after the token expires.
        $payload['app_role_id'] = $state['app_role_id'];
        $payload['company_id']  = $state['company_id'];
        $payload['position_id'] = $state['position_id'];

        // Per-user throttle and Idempotency-Key handling for every authenticated request (BE-CORE-16).
        applyAuthedRequestGuards(getConn(), (string)$payload['user_id']);

        setRequestActor($payload);
        return $payload;
    } catch (Exception $e) {
        $code = $e->getCode();
        $http_code = is_int($code) && $code >= 400 && $code < 600 ? $code : 401;
        setRequestException($e);
        setRequestOutcome($http_code, 'ERR_AUTH', $e->getMessage());
        errorResponse($http_code, $e->getMessage());
    }
}

/**
 * Id of the user acting in this request. Use it for every `*_by`, `created_by`, `action_by`,
 * `app_user_id` and similar column: those columns always hold app_user.user_id, never the
 * username or email (those live in the log tables only). `sub` equals user_id (set in
 * JWT::encode); `user_id` is the fallback for tokens issued before that claim existed.
 * See BE-CORE-33.
 */
function currentActorId(array $authUser): ?string {
    $id = $authUser['sub'] ?? $authUser['user_id'] ?? null;
    return $id === null ? null : (string)$id;
}

// generateUUID() lives in helpers/uuid.php (required at the top of this file).

/**
 * Real client IP for rate limits and logs. X-Forwarded-For is trusted only from
 * TRUSTED_PROXIES, and only the right-most untrusted entry is used (see helpers/client_ip.php).
 */
function getUserIP(): string {
    return resolveClientIP(
        $_SERVER['REMOTE_ADDR'] ?? '',
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
        trustedProxies()
    );
}

/**
 * Round a bcmath numeric string half-up to $scale decimals (bcmul/bcadd only truncate).
 * Use for line totals computed from 3-decimal unit prices so they match MySQL's ROUND.
 */

/**
 * Format a unit price for documents/exports: at least 2, at most 3 decimals (e.g. 0.78, 0.783).
 */
function formatUnitPrice($value): string {
    $formatted = number_format((float)$value, 3);
    return substr($formatted, -1) === '0' ? substr($formatted, 0, -1) : $formatted;
}

function methodNotAllowed(array $allowed): void {
    header('Allow: ' . implode(', ', $allowed));
    jsonResponse(405, 'Method Not Allowed');
}

function safeDbError($conn): array {
    $error = mysqli_error($conn);
    $errno = mysqli_errno($conn);
    if ($error !== '') {
        $exception = new Exception("Database error: [$errno] $error");
        setRequestException($exception);
        setRequestOutcome($GLOBALS['_request_http_code'], 'ERR_DATABASE', $exception->getMessage());
    }
    return APP_ENV === 'development' ? ['db_error' => $error, 'db_errno' => $errno] : [];
}
