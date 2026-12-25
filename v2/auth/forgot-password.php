<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/mailer.php';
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

    // Where the code is sent (D16): 'whatsapp' (default, the phone on file) or 'email' (a verified email).
    $channel = strtolower(trim((string)($input['channel'] ?? 'whatsapp')));
    if (!in_array($channel, ['whatsapp', 'email'], true)) {
        authResponse(400, 'The channel field must be whatsapp or email.');
        return;
    }

    // 2–3. IP limit 10 per hour and email limit 3 per hour, both counted before any work (R2-BE-26).
    $ip            = getUserIP();
    $ip_limited    = consumeRateLimit($conn, 'forgot_password:ip:' . $ip, 10, 60);
    $email_limited = consumeRateLimit($conn, 'forgot_password:email:' . $email, 3, 60);
    if ($ip_limited || $email_limited) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }

    // Anti-enumeration: the same answer whether or not the email exists (R2-BE-44).
    $generic_message = $channel === 'email'
        ? 'If this email is registered, a message with your reset code has been sent to it.'
        : 'If this email is registered, a WhatsApp message with your reset code has been sent to the phone number on file.';

    // 4. Look up user
    $stmt = $conn->prepare(
        "SELECT user_id, phone_number, email_verified_at, language
         FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $has_target = $user_row !== null && ($channel === 'email'
        ? !empty($user_row['email_verified_at'])
        : !empty($user_row['phone_number']));
    if (!$has_target) {
        writeAuthLog($conn, 'forgot_password_requested', null, $email);
        authResponse(200, $generic_message);
        return;
    }

    // The code is bound to this app and to the destination (channel_target), so a code issued by another
    // app sharing otp_codes, or sent to another number, cannot reset this account (R2-BE-22).
    $destination = $channel === 'email'
        ? $email
        : normalizeIndonesianPhone((string)$user_row['phone_number']);
    $bound_to    = otpChannelBinding($destination);

    // 5–6. A new code replaces any unused one for this email (issueOtpRecord), bound to app and destination.
    $issued  = issueOtpRecord($conn, $email, 'forgot_password', $ip, $bound_to);
    $otp_code = $issued['code'];

    // 7. Deliver after the response, so the reply does not depend on WAHA or SMTP (R2-BE-43, R2-BE-44).
    // Failure never changes the answer. Dev default OTP (helpers/otp.php): nothing to deliver.
    $user_id = (string)$user_row['user_id'];
    if (devDefaultOtp() === null) {
        if ($channel === 'email') {
            $language = ($user_row['language'] ?? 'id') === 'en' ? 'en' : 'id';
            $subject  = $language === 'en' ? 'Aluria: password reset code' : 'Aluria: kode reset password';
            $body     = $language === 'en'
                ? "Your Aluria password reset code is <b>{$otp_code}</b>.<br><br>This code expires in 10 minutes. If you did not request this, you can ignore this email."
                : "Kode reset password Aluria Anda: <b>{$otp_code}</b><br><br>Kode ini berlaku 10 menit. Jika Anda tidak merasa memintanya, abaikan email ini.";
            runAfterResponse(static function () use ($email, $subject, $body): void {
                $result = sendEmail($email, $subject, $body);
                if (!($result['success'] ?? false)) {
                    error_log('Forgot-password email send failed for ' . $email . ': ' . ($result['error'] ?? 'unknown'));
                }
            });
        } else {
            $chat_id = buildWhatsAppChatId($destination);
            runAfterResponse(static function () use ($chat_id, $otp_code, $email): void {
                $wa_result = sendWhatsAppText(
                    $chat_id,
                    "Your Aluria password reset code is: {$otp_code}\n\nThis code expires in 10 minutes. If you didn't request this, you can ignore this message."
                );
                if (!($wa_result['success'] ?? false)) {
                    error_log('Forgot-password WhatsApp send failed for ' . $email . ': ' . json_encode($wa_result));
                }
            });
        }
    }

    // 8. Audit log
    writeAuthLog($conn, 'forgot_password_requested', $user_id, $email);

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
