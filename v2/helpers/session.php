<?php
// Active sessions (BE-CORE-24). Each sign-in gets a row in app_session, and its token carries that
// row's id as the `sid` claim. Tokens are still signed and stateless. This table adds what they
// lack: a list of devices, and revoking one device at a time.
//
// A session is active when all of these hold:
//   - it is not revoked (revoked_at IS NULL) and not expired,
//   - its token_version equals the user's current token_version. Password reset and logout-all bump
//     that counter, so every session of the user ends at once, with no extra write.
// Tokens without a `sid` claim (issued before this table existed) are not checked here. They still
// obey token_version and `exp`, and they do not appear in the list.

require_once __DIR__ . '/jwt.php';

const SESSION_LAST_SEEN_THROTTLE_SECONDS = 300;

/** Store a new session at sign-in. $sid is also placed in the token as the `sid` claim. */
function createAuthSession($conn, string $sid, string $userId, int $tokenVersion, string $ip, string $userAgent): void {
    $appId     = APP_ID;
    $now       = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + JWT::ACCESS_TTL);
    $ip        = substr($ip, 0, 45);
    $userAgent = substr($userAgent, 0, 500);

    $stmt = $conn->prepare(
        "INSERT INTO " . CORE_SCHEMA . ".app_session
            (session_id, user_id, app_id, token_version, ip_address, user_agent, created_at, last_seen_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param('sssisssss', $sid, $userId, $appId, $tokenVersion, $ip, $userAgent, $now, $now, $expiresAt);
    $stmt->execute();
    $stmt->close();
}

/**
 * Whether a token's session may be used, given the user's current token_version. Tokens without
 * `sid` are allowed here (see the header). Refreshes last_seen_at at most once per throttle window.
 */
function sessionAllowsRequest($conn, array $claims, int $currentTokenVersion): bool {
    $sid = $claims['sid'] ?? null;
    if ($sid === null || $sid === '') {
        return true;
    }

    $userId = (string)($claims['user_id'] ?? '');
    $appId  = APP_ID;
    $stmt   = $conn->prepare(
        "SELECT token_version, revoked_at, expires_at >= NOW() AS not_expired
         FROM " . CORE_SCHEMA . ".app_session
         WHERE session_id = ? AND user_id = ? AND app_id = ?
         LIMIT 1"
    );
    $stmt->bind_param('sss', $sid, $userId, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || $row['revoked_at'] !== null || (int)$row['not_expired'] !== 1) {
        return false;
    }
    if ((int)$row['token_version'] !== $currentTokenVersion) {
        return false;
    }

    $seconds = SESSION_LAST_SEEN_THROTTLE_SECONDS;
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".app_session SET last_seen_at = NOW()
         WHERE session_id = ? AND last_seen_at < DATE_SUB(NOW(), INTERVAL ? SECOND)"
    );
    $stmt->bind_param('si', $sid, $seconds);
    $stmt->execute();
    $stmt->close();

    return true;
}

/**
 * Same rule as sessionAllowsRequest(), but on the row that fetchAuthState() already read (R2-BE-47:
 * one query per request). $state carries sess_* columns (null when the token has no session).
 */
function sessionStateAllowsRequest(?array $state, array $claims): bool {
    $sid = $claims['sid'] ?? null;
    if ($sid === null || $sid === '') {
        return true; // tokens without `sid` are not checked here (see the header)
    }
    if ($state === null || ($state['sess_id'] ?? null) === null) {
        return false;
    }
    if ($state['sess_revoked_at'] !== null || (int)$state['sess_not_expired'] !== 1) {
        return false;
    }
    return (int)$state['sess_token_version'] === (int)$state['token_version'];
}

/** Refreshes last_seen_at at most once per throttle window. Call only after the request is allowed. */
function touchAuthSession($conn, string $sid): void {
    $seconds = SESSION_LAST_SEEN_THROTTLE_SECONDS;
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".app_session SET last_seen_at = NOW()
         WHERE session_id = ? AND last_seen_at < DATE_SUB(NOW(), INTERVAL ? SECOND)"
    );
    $stmt->bind_param('si', $sid, $seconds);
    $stmt->execute();
    $stmt->close();
}

/** Active sessions of a user, newest first. Only sessions of the current token_version are shown. */
function listActiveSessions($conn, string $userId, int $currentTokenVersion, ?string $currentSid): array {
    $appId = APP_ID;
    $stmt  = $conn->prepare(
        "SELECT session_id, ip_address, user_agent, created_at, last_seen_at, expires_at
         FROM " . CORE_SCHEMA . ".app_session
         WHERE user_id = ? AND app_id = ? AND token_version = ? AND revoked_at IS NULL AND expires_at >= NOW()
         ORDER BY last_seen_at DESC"
    );
    $stmt->bind_param('ssi', $userId, $appId, $currentTokenVersion);
    $stmt->execute();
    $result = $stmt->get_result();

    $sessions = [];
    while ($row = $result->fetch_assoc()) {
        $sessions[] = [
            'session_id'   => $row['session_id'],
            'ip_address'   => $row['ip_address'],
            'user_agent'   => $row['user_agent'],
            'created_at'   => $row['created_at'],
            'last_seen_at' => $row['last_seen_at'],
            'expires_at'   => $row['expires_at'],
            'is_current'   => $currentSid !== null && $row['session_id'] === $currentSid,
        ];
    }
    $stmt->close();
    return $sessions;
}

/**
 * Revoke one session. Only the owner can revoke it: another user's session id returns false,
 * which the caller reports as "not found" so ids cannot be probed.
 */
function revokeOwnSession($conn, string $userId, string $sid): bool {
    $appId = APP_ID;
    $now   = date('Y-m-d H:i:s');
    $stmt  = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".app_session SET revoked_at = ?
         WHERE session_id = ? AND user_id = ? AND app_id = ? AND revoked_at IS NULL"
    );
    $stmt->bind_param('ssss', $now, $sid, $userId, $appId);
    $stmt->execute();
    $ok = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}
