<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/otp_guard.php';
require_once __DIR__ . '/../helpers/login_session.php';
require_once __DIR__ . '/../helpers/password_policy.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/account_security.php';


function resetPassword($conn, $input): void {
    // 1. Required field validation
    $required = ['email', 'otp_code', 'new_password', 'new_password_confirmation'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }

    $email                     = strtolower(strip_tags(trim($input['email'])));
    $otp_code                  = strip_tags(trim($input['otp_code']));
    $new_password              = $input['new_password'];
    $new_password_confirmation = $input['new_password_confirmation'];

    if (!validateEmailAddress($email)) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }
    if (!validateOtpCode($otp_code)) {
        authResponse(400, 'The otp_code field must be a 6-digit numeric code.');
        return;
    }

    // 2. IP rate limit — 10 per hour. Counted before any work, so parallel bursts cannot exceed it.
    $ip = getUserIP();
    if (consumeRateLimit($conn, 'reset_password:ip:' . $ip, 10, 60)) {
        authResponse(429, 'Too many attempts. Please try again later.', 'RATE_003');
        return;
    }

    // Channel the code was sent on (D16). Must match the request made in auth/forgot-password.php.
    $channel = strtolower(trim((string)($input['channel'] ?? 'whatsapp')));
    if (!in_array($channel, ['whatsapp', 'email'], true)) {
        authResponse(400, 'The channel field must be whatsapp or email.');
        return;
    }

    // 3. Look up user
    $stmt = $conn->prepare(
        "SELECT user_id, first_name, last_name, phone_number, email_verified_at
         FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // The code is accepted only for the destination it was sent to (R2-BE-22): the phone on file now,
    // or the verified email. A phone changed after the request makes the old code invalid.
    $destination = null;
    if ($user_row) {
        if ($channel === 'email' && !empty($user_row['email_verified_at'])) {
            $destination = $email;
        } elseif ($channel === 'whatsapp' && !empty($user_row['phone_number'])) {
            $destination = normalizeIndonesianPhone((string)$user_row['phone_number']);
        }
    }

    if (!$user_row || $destination === null) {
        writeAuthLog($conn, 'reset_password_failed', null, $email);
        authResponse(400, 'Invalid or expired OTP code.', 'PWD_002');
        return;
    }

    // Shared OTP check (helpers/otp.php, BE-CORE-28), bound to this app and destination (R2-BE-22).
    $otp = verifyAndConsumeOtp($conn, $email, 'forgot_password', $otp_code, otpChannelBinding($destination));
    if ($otp->status === OtpResult::INVALID) {
        writeAuthLog($conn, 'reset_password_failed', $user_row['user_id'], $email);
        authResponse(400, 'Invalid or expired OTP code.', 'PWD_002');
        return;
    }
    if ($otp->status === OtpResult::RATE_LIMITED) {
        authResponse(429, 'Too many OTP attempts. Request a new code.', 'PWD_003');
        return;
    }
    $otp_id = $otp->otp_id;

    // 5. Password policy
    $policy_error = validatePasswordPolicy($new_password, $user_row['first_name'] ?? '', $user_row['last_name'] ?? '', $email);
    if ($policy_error !== null) {
        authResponse(400, $policy_error, 'PWD_004');
        return;
    }

    // 6. Confirmation match
    if ($new_password !== $new_password_confirmation) {
        authResponse(400, 'Password and confirmation do not match.', 'PWD_005');
        return;
    }

    $password_hash = password_hash($new_password, PASSWORD_BCRYPT, ['cost' => 12]);
    $now = date('Y-m-d H:i:s');

    // 7. Transaction
    $conn->begin_transaction();

    try {
        // token_version + 1 revokes every access token issued before the reset,
        // so whoever held the old session (e.g. a stolen token) is signed out.
        $stmt = $conn->prepare(
            "UPDATE " . CORE_SCHEMA . ".app_user
             SET password = ?, token_version = token_version + 1, updated_at = ?
             WHERE user_id = ?"
        );
        $stmt->bind_param('sss', $password_hash, $now, $user_row['user_id']);
        $stmt->execute();
        $stmt->close();

        // Single-use: if a parallel request already consumed this OTP, roll back the password change.
        if (!markOtpUsed($conn, $otp_id, $now)) {
            throw new OtpUnavailableException('OTP already used');
        }

        $conn->commit();

    } catch (OtpUnavailableException $e) {
        $conn->rollback();
        writeAuthLog($conn, 'reset_password_failed', $user_row['user_id'], $email);
        authResponse(400, 'Invalid or expired OTP code.', 'PWD_002');
        return;
    } catch (Exception $e) {
        $conn->rollback();
        writeAuthLog($conn, 'reset_password_failed', $user_row['user_id'], $email);
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    // The owner proved control of the account: drop the failed-sign-in counts from every IP (R2-BE-42).
    clearLoginLockout($conn, $email);

    // 8. Audit log
    writeAuthLog($conn, 'reset_password_success', $user_row['user_id'], $email);
    // Notice to the phone on file, like change-password (BE-CORE-09). The reset itself is already committed.
    sendSecurityNotice(
        $user_row['phone_number'] ?? null,
        "The password on your Aluria account was reset. If this wasn't you, contact your company administrator immediately."
    );

    authResponse(200, 'Password reset successful. Please log in with your new password.');
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            resetPassword($conn, $input);
            break;
        default:
            methodNotAllowed(['POST']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
