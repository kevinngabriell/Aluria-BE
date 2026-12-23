<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/error_handler.php';
require_once __DIR__ . '/../helpers/email_verification.php';
require_once __DIR__ . '/../helpers/login_guard.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/account_security.php';
require_once __DIR__ . '/../helpers/login_notice.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/movira_content_client.php';


function exchangeSsoCode(string $code): array {
    // Transport, config check and JSON parsing live in moviraRequest() (helpers/movira_content_client.php).
    $res = moviraRequest('POST', 'sso/exchange', [], ['code' => $code]);

    // Detail upstream hanya masuk log. Client tidak pernah menerima pesan atau detail mentah dari Movira (BE-CORE-14).
    if ($res['error'] === 'unreachable') {
        errorResponse(502, 'Unable to reach the identity provider (Movira). Please try again.');
    }
    if ($res['error'] === 'invalid_json') {
        errorResponse(502, 'Identity provider returned an invalid response. Please try again.');
    }

    $http_code = $res['http_code'];
    $decoded   = $res['decoded'];

    if ($http_code !== 200 || !isset($decoded['success']) || $decoded['success'] !== true) {
        $error_code    = is_string($decoded['error']['code'] ?? null) ? $decoded['error']['code'] : 'ERR_SSO_UNKNOWN';
        $error_message = is_string($decoded['error']['message'] ?? null) ? $decoded['error']['message'] : 'SSO exchange failed';

        setRequestException(new Exception("SSO exchange failed (HTTP $http_code, $error_code): $error_message"));

        // Kegagalan yang bisa ditindaklanjuti user: kode SSO tidak valid/kedaluwarsa, akses atau status akun ditolak.
        $user_facing = [
            'ERR_SSO_001' => ['You do not have access to this application.', 403],
            'ERR_SSO_003' => ['Your account is not approved or has been suspended.', 403],
            'ERR_SSO_004' => ['The SSO code is invalid. Please try logging in again.', 401],
            'ERR_SSO_005' => ['The SSO code has expired. Please try logging in again.', 401],
            'ERR_SSO_006' => ['This SSO code has already been used. Please try logging in again.', 401],
            'ERR_SSO_007' => ['This SSO code was not issued for this application.', 401],
            'ERR_SSO_008' => ['Your company subscription is not active or has expired.', 403],
        ];
        if (isset($user_facing[$error_code])) {
            [$message, $status] = $user_facing[$error_code];
            errorResponse($status, $message, ['sso_error_code' => $error_code]);
        }

        // Sisanya masalah di sisi server (kredensial app ERR_SSO_010/011, kode tak dikenal, dll.): 502 generik.
        errorResponse(502, 'Login with Movira is temporarily unavailable. Please try again later.');
    }

    return $decoded['data'];
}

function verifySsoUserInApp($conn, array $sso_data): array {
    $app_user_id = $sso_data['app_user']['app_user_id'] ?? '';

    if ($app_user_id === '') {
        errorResponse(401, 'SSO response did not include a valid app user ID.');
    }

    $stmt = $conn->prepare(
        "SELECT u.user_id, u.username, u.email, u.first_name, u.last_name,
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
         WHERE u.user_id = ? AND u.app_id = '" . APP_ID . "'
         LIMIT 1"
    );

    if (!$stmt) {
        errorResponse(500, 'Failed to verify SSO user. Reference ID: ' . requestId());
    }

    $stmt->bind_param('s', $app_user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Akun yang tidak ada, dan akun yang milik company lain, sama-sama dijawab dengan pesan yang sama
    // supaya respons tidak membocorkan apakah app_user_id tertentu ada (BE-CORE-14).
    $sso_company_id = (string)($sso_data['company']['company_id'] ?? '');
    if (!$row || $sso_company_id === '' || $sso_company_id !== (string)$row['company_id']) {
        writeAuthLog($conn, 'sso_login_failed', $row ? $row['user_id'] : $app_user_id, $sso_data['identity']['email'] ?? '');
        errorResponse(401, 'Your account does not exist in this application. Contact your administrator.', [
            'app_user_id' => $app_user_id,
        ]);
    }

    // Aturan yang sama dengan password login: verifikasi email, status akun, status company, trial.
    $block = loginBlockReason($conn, $row);
    if ($block !== null) {
        writeAuthLog($conn, $block['log_event'] ?? 'sso_login_failed', $row['user_id'], $row['email']);
        setRequestOutcome($block['http'], $block['error_code'], $block['message']);
        errorResponse($block['http'], $block['message']);
    }

    return $row;
}

function ssoLogin($conn, $input): void {
    if (!isset($input['code']) || trim((string)$input['code']) === '') {
        authResponse(400, 'The code field is required.');
        return;
    }

    if (isset($input['error']) && $input['error'] !== '') {
        $error_code    = $input['error_code'] ?? $input['error'];
        $error_message = $input['error_description'] ?? $input['error'] ?? 'SSO authentication was denied';
        writeAuthLog($conn, 'sso_login_error', null, '');
        authResponse(401, $error_message, 'SSO_ERR');
        return;
    }

    $code = trim((string)$input['code']);

    $sso_data = exchangeSsoCode($code);

    $row = verifySsoUserInApp($conn, $sso_data);

    $days_remaining = (int)$row['days_remaining'];
    $claims = [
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
        'sso'            => true,
        'tv'             => (int)$row['token_version'], // checked against app_user.token_version in requireAuth()
    ];

    // Device session (BE-CORE-24): the token points at its own app_session row, so one device can be revoked.
    $sid = generateUUID();
    $claims['sid'] = $sid;
    createAuthSession($conn, $sid, (string)$row['user_id'], (int)$row['token_version'], getUserIP(), $_SERVER['HTTP_USER_AGENT'] ?? '');
    $token = JWT::encode($claims, JWT::ACCESS_TTL);

    $now  = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_user SET updated_at = ? WHERE user_id = ?");
    if ($stmt) {
        $stmt->bind_param('ss', $now, $row['user_id']);
        $stmt->execute();
        $stmt->close();
    }

    // Same rule as the password login: check for a new location before this sign-in is logged.
    $sso_ip         = substr(getUserIP(), 0, 45);
    $sso_new_place  = isNewLoginLocation($conn, $row['user_id'], $sso_ip);
    writeAuthLog($conn, 'sso_login_success', $row['user_id'], $row['email']);
    if ($sso_new_place) {
        sendSecurityNotice($row['phone_number'] ?? null,
            "A new sign-in to your Aluria account was made from a device or network we have not seen before. If this wasn't you, change your password immediately.");
    }

    $permissions = $sso_data['app_user']['permissions'] ?? [];

    authResponse(200, 'SSO login successful', null, [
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
        'permissions' => $permissions,
        'sso'         => true,
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            ssoLogin($conn, $input);
            break;
        case 'GET':
            $params = $_GET;
            if (empty($params)) {
                authResponse(400, 'No SSO parameters provided.');
            }
            ssoLogin($conn, $params);
            break;
        default:
            methodNotAllowed(['POST', 'GET']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred during SSO login. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
