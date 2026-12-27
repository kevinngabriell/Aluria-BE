<?php
// Shared steps of a successful sign-in (D12, D16). Used by auth/login.php (password) and by
// auth/verify-login-otp.php (owner's OTP check after the password). Nothing here reads the HTTP body.
//
// Token contract (FE-C1): the token is NOT in the response body any more. It is set as the httpOnly
// cookie aluria_token (helpers/auth_cookie.php). The body carries the user and company only.

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/auth_response.php';
require_once __DIR__ . '/auth_log.php';
require_once __DIR__ . '/auth_cookie.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/login_notice.php';
require_once __DIR__ . '/account_security.php';
require_once __DIR__ . '/subscription.php';

/**
 * Rate-limit scope for failed password attempts on one account from one IP (R2-BE-42). The email part is
 * a hash with a fixed length, so reset-password can clear every IP of one account with a prefix match.
 */
function loginPairPrefix(string $email): string {
    return 'login:pair:' . hash('sha256', strtolower(trim($email))) . ':';
}

function loginPairScope(string $email, string $ip): string {
    return loginPairPrefix($email) . $ip;
}

/** Drops the failed-sign-in counts of one account, from every IP (called after a successful password reset). */
function clearLoginLockout($conn, string $email): void {
    $pattern = loginPairPrefix($email) . '%';
    $stmt    = $conn->prepare("DELETE FROM " . CORE_SCHEMA . ".rate_limit_counter WHERE scope_key LIKE ?");
    $stmt->bind_param('s', $pattern);
    $stmt->execute();
    $stmt->close();
}

/**
 * The account row used at sign-in, with company and subscription data.
 * $by is 'email' or 'user_id'. Returns null when there is no such account in this app.
 */
function fetchLoginUser($conn, string $by, string $value): ?array {
    $column = match ($by) {
        'email'   => 'u.email',
        'user_id' => 'u.user_id',
        default   => throw new InvalidArgumentException('fetchLoginUser: unknown key'),
    };

    $stmt = $conn->prepare(
        "SELECT u.user_id, u.username, u.email, u.first_name, u.last_name, u.password,
                u.account_status, u.app_role_id, u.company_id, u.position_id, u.language,
                u.token_version, u.email_verified_at, u.phone_number,
                c.company_name, c.status AS company_status,
                p.position_name, r.role_name,
                GREATEST(COALESCE(DATEDIFF(s.next_billing_date, NOW()), 0), 0) AS days_remaining
         FROM " . CORE_SCHEMA . ".app_user u
         JOIN " . CORE_SCHEMA . ".app_company c ON c.company_id = u.company_id
         LEFT JOIN " . CORE_SCHEMA . ".app_position p ON p.position_id = u.position_id
         LEFT JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id
         LEFT JOIN " . CORE_SCHEMA . ".app_subscription s
               ON s.app_company_id = u.company_id
              AND s.app_id = u.app_id
              AND s.subscription_status = 'active'
         WHERE $column = ? AND u.app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    if (!$stmt) {
        throw new Exception('Authentication service unavailable', 503);
    }
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ?: null;
}

/**
 * Creates the device session and the access token, sets the httpOnly cookie, writes the audit entries
 * and answers 200. Call only after every sign-in check has passed.
 */
function completeLogin($conn, array $row, string $email, string $ip, string $user_agent): void {
    // Build the token claims. Lifetime is JWT::ACCESS_TTL (10 hours).
    $days_remaining = (int)$row['days_remaining'];
    $claims         = [
        'user_id'        => $row['user_id'],
        'username'       => $row['username'],
        'email'          => $row['email'],
        'first_name'     => $row['first_name'],
        'last_name'      => $row['last_name'],
        'app_id'         => APP_ID,
        'app_role_id'    => $row['app_role_id'],
        'company_id'     => $row['company_id'],
        'position_id'    => $row['position_id'],
        'days_remaining' => $days_remaining,
        'language'       => $row['language'] ?? 'id',
        'tv'             => (int)$row['token_version'], // checked against app_user.token_version in requireAuth()
    ];

    // Device session (BE-CORE-24): the token points at its own app_session row, so one device can be revoked.
    $sid = generateUUID();
    $claims['sid'] = $sid;
    createAuthSession($conn, $sid, (string)$row['user_id'], (int)$row['token_version'], $ip, $user_agent);
    $token = JWT::encode($claims, JWT::ACCESS_TTL);
    setAuthCookie($token, JWT::ACCESS_TTL);

    // Update last-login timestamp
    $now  = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_user SET updated_at = ? WHERE user_id = ?");
    if ($stmt) {
        $stmt->bind_param('ss', $now, $row['user_id']);
        $stmt->execute();
        $stmt->close();
    }

    // Audit log. Check for a new location first: once logged, this sign-in would count as seen.
    $login_ip     = substr($ip, 0, 45);
    $new_location = isNewLoginLocation($conn, $row['user_id'], $login_ip);
    writeAuthLog($conn, 'login_success', $row['user_id'], $email);
    if ($new_location) {
        sendSecurityNotice($row['phone_number'] ?? null,
            "A new sign-in to your Aluria account was made from a device or network we have not seen before. If this wasn't you, change your password immediately.");
    }

    authResponse(200, 'Login successful', null, [
        'user'    => [
            'user_id'       => $row['user_id'],
            'first_name'    => $row['first_name'],
            'last_name'     => $row['last_name'],
            'email'         => $row['email'],
            'position_id'   => $row['position_id'],
            'position_name' => $row['position_name'],
            'language'      => $row['language'] ?? 'id',
        ],
        'company' => [
            'company_id'     => $row['company_id'],
            'company_name'   => $row['company_name'],
            'days_remaining' => $days_remaining,
            // R2-BE-38 / D3: 'full' | 'grace' | 'read_only'. In read_only, writes answer 403 SUB_READ_ONLY.
            'subscription_access' => subscriptionAccessMode($conn, (string)$row['company_id']),
        ],
    ]);
}
