<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/password_policy.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/account_security.php';


// POST /api/v2/account/change-password  (authenticated)
// Requires the current password. On success every existing token is revoked (token_version + 1),
// so the caller must log in again. This is what lets a user kick out someone holding a stolen token.
try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }

    validateJsonContentType();

    $payload = requireAuth();
    $conn    = getConn();
    $userId  = (string)$payload['user_id'];

    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    // 1. Required fields
    foreach (['current_password', 'new_password', 'new_password_confirmation'] as $field) {
        if (!isset($input[$field]) || !is_string($input[$field]) || $input[$field] === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }

    $current_password          = $input['current_password'];
    $new_password              = $input['new_password'];
    $new_password_confirmation = $input['new_password_confirmation'];

    // 2. Load the account
    $stmt = $conn->prepare(
        "SELECT user_id, email, first_name, last_name, password, phone_number
         FROM " . CORE_SCHEMA . ".app_user
         WHERE user_id = ? AND app_id = ?
         LIMIT 1"
    );
    $appId = APP_ID;
    $stmt->bind_param('ss', $userId, $appId);
    $stmt->execute();
    $user_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user_row) {
        authResponse(404, 'Account not found.');
        return;
    }

    // 3. Current password (brute-force guard: failures are logged to the auth log and counted)
    if (checkRateLimitByEmail($conn, (string)$user_row['email'], 'change_password_failed', 5, 15)) {
        authResponse(429, 'Too many failed attempts. Please try again in 15 minutes.', 'RATE_001');
        return;
    }
    if (!password_verify($current_password, (string)$user_row['password'])) {
        writeAuthLog($conn, 'change_password_failed', $userId, (string)$user_row['email']);
        authResponse(400, 'Current password is incorrect.', 'PWD_006');
        return;
    }

    // 4. Same policy as reset-password
    $policy_error = validatePasswordPolicy($new_password, $user_row['first_name'] ?? '', $user_row['last_name'] ?? '', (string)$user_row['email']);
    if ($policy_error !== null) {
        authResponse(400, $policy_error, 'PWD_004');
        return;
    }

    if ($new_password !== $new_password_confirmation) {
        authResponse(400, 'Password and confirmation do not match.', 'PWD_005');
        return;
    }

    if (password_verify($new_password, (string)$user_row['password'])) {
        authResponse(400, 'New password must be different from the current password.', 'PWD_004');
        return;
    }

    // 5. Update password and revoke all sessions in one statement
    $password_hash = password_hash($new_password, PASSWORD_BCRYPT, ['cost' => 12]);
    $now           = date('Y-m-d H:i:s');

    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".app_user
         SET password = ?, token_version = token_version + 1, updated_at = ?
         WHERE user_id = ? AND app_id = ?"
    );
    $stmt->bind_param('ssss', $password_hash, $now, $userId, $appId);
    $stmt->execute();
    $stmt->close();

    // 6. Audit log and notice to the phone on file
    writeAuthLog($conn, 'change_password_success', $userId, (string)$user_row['email']);
    sendSecurityNotice(
        $user_row['phone_number'] ?? null,
        "The password on your Aluria account was changed. If this wasn't you, contact your company administrator immediately."
    );

    authResponse(200, 'Password changed. All sessions have been signed out; please log in again.');

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
