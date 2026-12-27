<?php
// Server-side session state for JWT auth.
//
// JWTs are stateless, so a signed token stays valid until `exp` unless the server
// checks something else. This helper is that check. The DB is the source of truth for:
//   - account_status   (suspend / disable / pending take effect immediately)
//   - company status   (an inactive company locks out all its users)
//   - app_role_id, company_id, position_id (role changes apply on the next request)
//   - token_version    (bumped on password reset and logout-all to revoke old tokens)
//
// Tokens carry `tv` = token_version at login time. Tokens issued before this column
// existed have no `tv` claim and are treated as 0, which matches the column default.

/**
 * Load the current auth state for a user. Returns null if the user or their company
 * does not exist in this app. Throws a 503 Exception if the query itself fails, so
 * a DB outage is not reported as a revoked session.
 */
function fetchAuthState(mysqli $conn, string $userId, ?string $sid = null): ?array {
    // R2-BE-47: the device session (app_session row of the token's `sid`) comes in the same query, so a
    // request reads the user, company and session in one round trip. sess_* are null without a session.
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.account_status, u.app_role_id, u.company_id, u.position_id,
                u.token_version, c.status AS company_status,
                s.session_id AS sess_id, s.token_version AS sess_token_version,
                s.revoked_at AS sess_revoked_at, (s.expires_at >= NOW()) AS sess_not_expired
         FROM " . CORE_SCHEMA . ".app_user u
         JOIN " . CORE_SCHEMA . ".app_company c ON c.company_id = u.company_id
         LEFT JOIN " . CORE_SCHEMA . ".app_session s
                ON s.session_id = ? AND s.user_id COLLATE utf8mb4_0900_ai_ci = u.user_id
               AND s.app_id COLLATE utf8mb4_0900_ai_ci = u.app_id
         WHERE u.user_id = ? AND u.app_id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        throw new Exception('Authentication service unavailable', 503);
    }

    $appId = APP_ID;
    $sidValue = $sid ?? '';
    $stmt->bind_param('sss', $sidValue, $userId, $appId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new Exception('Authentication service unavailable', 503);
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ?: null;
}

/**
 * Whether the token is still valid for the given DB state. Used by HTTP requireAuth()
 * and by the WebSocket server, so both apply the same rules.
 */
function isAuthStateValid(?array $state, array $claims): bool {
    if ($state === null) return false;
    if ($state['account_status'] !== 'verified') return false;
    // Allow-list, same as account_status: only an active company lets its users in. Any other
    // value (inactive, suspended, or a status added later) locks them out.
    if (($state['company_status'] ?? null) !== 'active') return false;
    return (int)$state['token_version'] === (int)($claims['tv'] ?? 0);
}

/**
 * Revoke every token issued to this user (logout-all, or after a password reset).
 */
function revokeUserSessions(mysqli $conn, string $userId): void {
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".app_user
         SET token_version = token_version + 1
         WHERE user_id = ? AND app_id = ?"
    );
    if (!$stmt) {
        throw new Exception('Authentication service unavailable', 503);
    }
    $appId = APP_ID;
    $stmt->bind_param('ss', $userId, $appId);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        throw new Exception('Authentication service unavailable', 503);
    }
}
