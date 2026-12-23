<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/auth_log.php';


function requestPasswordReset($conn, $input): void {
    // 1. Required field validation
    if (!isset($input['email']) || trim((string)$input['email']) === '') {
        authResponse(400, 'The email field is required.');
        return;
    }

    $email = strtolower(strip_tags(trim($input['email'])));

    if (!validateEmailAddress($email)) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }

    // 2. IP rate limit — 10 per hour
    $ip = getUserIP();
    if (checkRateLimitByIP($conn, $ip, 'forgot_password', 10, 60)) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }

    // 3. Email rate limit — 3 per hour
    if (checkRateLimitByEmail($conn, $email, 'forgot_password', 3, 60)) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }

    // Anti-enumeration: this response is returned whether or not the email exists
    $generic_message = 'If this email is registered, a WhatsApp message with your reset code has been sent to the phone number on file.';

    // 4. Look up user
    $stmt = $conn->prepare(
        "SELECT user_id, phone_number
         FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user_row || empty($user_row['phone_number'])) {
        writeAuthLog($conn, 'forgot_password_requested', null, $email);
        authResponse(200, $generic_message);
        return;
    }

    $now = date('Y-m-d H:i:s');

    // 5. Invalidate any previously issued, still-unused codes for this email
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".otp_codes SET used_at = ?
         WHERE identifier = ? AND purpose = 'forgot_password' AND used_at IS NULL"
    );
    $stmt->bind_param('ss', $now, $email);
    $stmt->execute();
    $stmt->close();

    // 6. Generate and store a new OTP
    $otp_id    = 'otp_' . bin2hex(random_bytes(10));
    $otp_code  = generateOtpCode();
    $otp_hash  = hash_hmac('sha256', $otp_code, OTP_PEPPER);
    $expire_at = date('Y-m-d H:i:s', strtotime('+10 minutes'));

    $stmt = $conn->prepare(
        "INSERT INTO " . CORE_SCHEMA . ".otp_codes (otp_id, identifier, otp_hash, purpose, expire_at, ip_address, created_at)
         VALUES (?, ?, ?, 'forgot_password', ?, ?, ?)"
    );
    $stmt->bind_param('ssssss', $otp_id, $email, $otp_hash, $expire_at, $ip, $now);
    $stmt->execute();
    $stmt->close();

    // 7. Send the OTP via WhatsApp — delivery failure never fails the request or leaks status to the caller
    // Dev default OTP (see helpers/otp.php): nothing to deliver.
    if (devDefaultOtp() === null) {
        $chat_id   = buildWhatsAppChatId($user_row['phone_number']);
        $wa_result = sendWhatsAppText(
            $chat_id,
            "Your Aluria password reset code is: {$otp_code}\n\nThis code expires in 10 minutes. If you didn't request this, you can ignore this message."
        );
        if (!($wa_result['success'] ?? false)) {
            error_log('Forgot-password WhatsApp send failed for ' . $email . ': ' . json_encode($wa_result));
        }
    }

    // 8. Audit log
    writeAuthLog($conn, 'forgot_password_requested', $user_row['user_id'], $email);

    authResponse(200, $generic_message);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            requestPasswordReset($conn, $input);
            break;
        default:
            methodNotAllowed(['POST']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
