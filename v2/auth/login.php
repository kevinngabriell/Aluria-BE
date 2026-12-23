<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/email_verification.php';
require_once __DIR__ . '/../helpers/login_guard.php';
require_once __DIR__ . '/../helpers/password_timing.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/account_security.php';
require_once __DIR__ . '/../helpers/login_notice.php';
require_once __DIR__ . '/../helpers/session.php';


function loginUser($conn, $input): void {
    // 1. Required field validation
    if (!isset($input['email']) || trim((string)$input['email']) === '') {
        authResponse(400, 'The email field is required.');
        return;
    }
    if (!isset($input['password']) || trim((string)$input['password']) === '') {
        authResponse(400, 'The password field is required.');
        return;
    }

    // 2. Sanitize
    $email    = strtolower(strip_tags(trim($input['email'])));
    $password = $input['password'];

    // 3. IP rate limit — 20 requests per minute
    $ip = getUserIP();
    if (checkRateLimitByIP($conn, $ip, 'login', 20, 1)) {
        writeAuthLog($conn, 'login_failed', null, $email);
        authResponse(429, 'Too many login attempts. Please try again later.', 'RATE_002');
        return;
    }

    // 4. Email rate limit — 5 failed per 15 minutes
    if (checkRateLimitByEmail($conn, $email, 'login_failed', 5, 15)) {
        // Tell the owner their account is being attacked (once per cooldown). The reply is the same
        // whether or not the email exists, so this does not reveal accounts.
        notifyAccountLockout($conn, $email, substr(getUserIP(), 0, 45));
        authResponse(429, 'Too many login attempts. Please try again in 15 minutes.', 'RATE_001');
        return;
    }

    // 5. Look up user with company and subscription data
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.username, u.email, u.first_name, u.last_name, u.password,
                u.account_status, u.app_role_id, u.company_id, u.position_id, u.language,
                u.token_version, u.email_verified_at, u.phone_number,
                c.company_name, c.status AS company_status,
                p.position_name,
                GREATEST(COALESCE(DATEDIFF(s.next_billing_date, NOW()), 0), 0) AS days_remaining
         FROM " . CORE_SCHEMA . ".app_user u
         JOIN " . CORE_SCHEMA . ".app_company c ON c.company_id = u.company_id
         LEFT JOIN " . CORE_SCHEMA . ".app_position p ON p.position_id = u.position_id
         LEFT JOIN " . CORE_SCHEMA . ".app_subscription s
               ON s.app_company_id = u.company_id
              AND s.app_id = u.app_id
              AND s.subscription_status = 'active'
         WHERE u.email = ? AND u.app_id = '" . APP_ID . "'
         LIMIT 1"
    );

    if (!$stmt) {
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    $stmt->bind_param('s', $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // 6. User not found — same message as wrong password (prevent enumeration).
    // The dummy verify takes as long as a real one, so timing does not reveal the email (BE-CORE-22).
    if (!$row) {
        password_verify($password, DUMMY_BCRYPT_HASH);
        writeAuthLog($conn, 'login_failed', null, $email);
        authResponse(401, 'Invalid email or password', 'AUTH_001');
        return;
    }

    // 7. Verify password
    if (!password_verify($password, $row['password'])) {
        writeAuthLog($conn, 'login_failed', $row['user_id'], $email);
        authResponse(401, 'Invalid email or password', 'AUTH_001');
        return;
    }

    // 7b–9b. Email verified, account/company status, trial (shared with SSO, see helpers/login_guard.php)
    $block = loginBlockReason($conn, $row);
    if ($block !== null) {
        if ($block['log_event'] !== null) {
            writeAuthLog($conn, $block['log_event'], $row['user_id'], $email);
        }
        authResponse($block['http'], $block['message'], $block['error_code']);
        return;
    }

    // 10. Build JWT payload. Lifetime is JWT::ACCESS_TTL (10 hours).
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
    createAuthSession($conn, $sid, (string)$row['user_id'], (int)$row['token_version'], getUserIP(), $_SERVER['HTTP_USER_AGENT'] ?? '');
    $token = JWT::encode($claims, JWT::ACCESS_TTL);

    // 11. Update last-login timestamp
    $now  = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_user SET updated_at = ? WHERE user_id = ?");
    if ($stmt) {
        $stmt->bind_param('ss', $now, $row['user_id']);
        $stmt->execute();
        $stmt->close();
    }

    // 12. Audit log. Check for a new location first: once logged, this sign-in would count as seen.
    $login_ip       = substr(getUserIP(), 0, 45);
    $new_location   = isNewLoginLocation($conn, $row['user_id'], $login_ip);
    writeAuthLog($conn, 'login_success', $row['user_id'], $email);
    if ($new_location) {
        sendSecurityNotice($row['phone_number'] ?? null,
            "A new sign-in to your Aluria account was made from a device or network we have not seen before. If this wasn't you, change your password immediately.");
    }

    authResponse(200, 'Login successful', null, [
        'token'   => $token,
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
        ],
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            loginUser($conn, $input);
            break;
        default:
            methodNotAllowed(['POST']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
