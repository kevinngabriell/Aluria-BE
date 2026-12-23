<?php
// Security notices for sign-ins (BE-CORE-24). Delivery goes through sendSecurityNotice() in
// helpers/account_security.php (WhatsApp to the phone on file). The caller must load that file
// and helpers/whatsapp.php. The DB rules here take the IP as a parameter, so tests can call them
// without the HTTP request context.

const LOGIN_NEW_LOCATION_WINDOW_DAYS  = 30;
const LOCKOUT_NOTICE_COOLDOWN_MINUTES = 15;

/**
 * True when the user has signed in before, but never from this IP within the last 30 days.
 * A first-ever sign-in is not "new": it is the account's first use, so no notice is sent.
 * Call BEFORE writing this sign-in to the log, or the sign-in will count as its own history.
 */
function isNewLoginLocation($conn, string $userId, string $ip): bool {
    $appId = APP_ID;
    $days  = LOGIN_NEW_LOCATION_WINDOW_DAYS;
    $stmt  = $conn->prepare(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(ip_address = ? AND occurred_at > DATE_SUB(NOW(), INTERVAL ? DAY)), 0) AS seen_recently
         FROM " . CORE_SCHEMA . ".log
         WHERE resource_id = ? AND action IN ('login_success', 'sso_login_success') AND app_id = ?"
    );
    if (!$stmt) {
        return false; // fail quiet: a missing notice is better than a failed sign-in
    }
    $stmt->bind_param('siss', $ip, $days, $userId, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int)$row['total'] > 0 && (int)$row['seen_recently'] === 0;
}

/**
 * Notify the owner of a locked account. Only for a known email, so the reply looks the same for
 * unknown emails. At most one notice per cooldown window, so an attacker cannot make the phone ring.
 */
function notifyAccountLockout($conn, string $email, string $ip): void {
    $appId = APP_ID;
    $cooldown = LOCKOUT_NOTICE_COOLDOWN_MINUTES;

    $stmt = $conn->prepare(
        "SELECT COUNT(*) FROM " . CORE_SCHEMA . ".log
         WHERE actor_username = ? AND action = 'account_lockout_notice' AND app_id = ?
           AND occurred_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)"
    );
    $stmt->bind_param('ssi', $email, $appId, $cooldown);
    $stmt->execute();
    $recent = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($recent > 0) {
        return;
    }

    $stmt = $conn->prepare(
        "SELECT user_id, phone_number FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = ? LIMIT 1"
    );
    $stmt->bind_param('ss', $email, $appId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare(
        "INSERT INTO " . CORE_SCHEMA . ".log
            (action, module, description, actor_type, actor_username, resource_id, ip_address, user_agent, occurred_at, app_id)
         VALUES ('account_lockout_notice', 'auth', 'account_lockout_notice', 'app', ?, ?, ?, '', ?, ?)"
    );
    $ipShort = substr($ip, 0, 45);
    $stmt->bind_param('sssss', $email, $user['user_id'], $ipShort, $now, $appId);
    $stmt->execute();
    $stmt->close();

    sendSecurityNotice($user['phone_number'] ?? null,
        "Too many failed sign-in attempts on your Aluria account. Sign-in is paused for 15 minutes. If this wasn't you, change your password once the pause ends.");
}
