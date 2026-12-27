<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/mailer.php';


// Same answer whether or not the email already has an account (BE-CORE-22).
const GENERIC_OTP_SENT_MESSAGE = 'A WhatsApp message with your registration code has been sent to the phone number provided.';

// Tells the existing account owner that someone asked for a registration code for their email.
// Sent by email, so it reaches the owner without giving the requester any hint. Failure is logged only.
function sendExistingAccountNotice(string $email, string $language): void {
    if ($language === 'en') {
        $subject = 'Aluria: registration attempt for your email';
        $body    = "Someone asked to register a new Aluria account with this email address, but an account already exists for it.<br><br>"
                 . "If this was you, sign in or use Forgot password. If it was not you, you can ignore this email.";
    } else {
        $subject = 'Aluria: percobaan registrasi dengan email Anda';
        $body    = "Ada yang mencoba mendaftar akun Aluria baru dengan alamat email ini, padahal akun untuk email ini sudah ada.<br><br>"
                 . "Jika ini Anda, silakan masuk atau gunakan Lupa Password. Jika bukan Anda, abaikan email ini.";
    }
    $result = sendEmail($email, $subject, $body);
    if (!($result['success'] ?? false)) {
        error_log('Existing-account notice send failed for ' . $email . ': ' . ($result['error'] ?? 'unknown'));
    }
}

function requestRegisterOtp($conn, $input): void {
    // 1. Required field validation
    foreach (['email', 'phone_number'] as $field) {
        if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }

    $email        = strtolower(strip_tags(trim($input['email'])));
    $phone_number = strip_tags(trim($input['phone_number']));

    if (!validateEmailAddress($email)) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }
    if (!validatePhoneNumber($phone_number)) {
        authResponse(400, 'The phone_number field must be a valid phone number (08…, +62… or + and the country code).');
        return;
    }

    // 2–3. IP limit 10 per hour and email limit 3 per hour. Both counted before any work (R2-BE-26).
    // Keyed on the request, not on whether the account exists, so the limit reveals nothing.
    $ip            = getUserIP();
    $ip_limited    = consumeRateLimit($conn, 'send_otp:ip:' . $ip, 10, 60);
    $email_limited = consumeRateLimit($conn, 'send_otp:email:' . $email, 3, 60);
    if ($ip_limited || $email_limited) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }

    // BE-CORE-06: the OTP is bound to the phone it is sent to, so register can only succeed
    // with that same number. Per-phone limit: 3 codes per hour, so one number cannot be spammed
    // no matter how many emails or IPs are used.
    $phone_normalized = normalizePhoneNumber($phone_number);
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS cnt FROM " . CORE_SCHEMA . ".otp_codes
         WHERE channel_target = ? AND purpose = 'register'
           AND created_at > DATE_SUB(NOW(), INTERVAL 60 MINUTE)"
    );
    $stmt->bind_param('s', $phone_normalized);
    $stmt->execute();
    $phone_count = (int)($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $stmt->close();
    if ($phone_count >= 3) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }

    // 4. Email already has an account: send no code, and answer exactly like a successful send, so
    // the endpoint cannot be used to list registered emails (BE-CORE-22). The owner of the account
    // is told by email instead.
    $stmt = $conn->prepare(
        "SELECT user_id, language, email_verified_at, created_at FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $dup = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // An account that never verified its email and is older than the TTL no longer holds the email
    // (R2-BE-45). The registration that follows releases it.
    if ($dup && isStaleUnverifiedAccount($dup)) {
        $dup = null;
    }

    if ($dup) {
        writeAuthLog($conn, 'send_otp_failed', null, $email);
        if (devDefaultOtp() === null) {
            // Sent after the response, so the reply takes the same time as a real send (R2-BE-44).
            $language = $dup['language'] ?? 'id';
            runAfterResponse(static function () use ($email, $language): void {
                sendExistingAccountNotice($email, $language);
            });
        }
        authResponse(200, GENERIC_OTP_SENT_MESSAGE);
        return;
    }

    $now = date('Y-m-d H:i:s');

    // 5. Invalidate any previously issued, still-unused register codes for this email
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".otp_codes SET used_at = ?
         WHERE identifier = ? AND purpose = 'register' AND used_at IS NULL"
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
        "INSERT INTO " . CORE_SCHEMA . ".otp_codes (otp_id, identifier, channel_target, otp_hash, purpose, expire_at, ip_address, created_at)
         VALUES (?, ?, ?, ?, 'register', ?, ?, ?)"
    );
    $stmt->bind_param('sssssss', $otp_id, $email, $phone_normalized, $otp_hash, $expire_at, $ip, $now);
    $stmt->execute();
    $stmt->close();

    // 7. Send the OTP via WhatsApp — delivery failure never fails the request
    // Dev default OTP (see helpers/otp.php): nothing to deliver.
    // Sent after the response (R2-BE-43, R2-BE-44): the reply does not wait for WAHA, and takes the same time
    // as the "email already registered" branch above.
    if (devDefaultOtp() === null) {
        $chat_id = buildWhatsAppChatId($phone_normalized);
        runAfterResponse(static function () use ($chat_id, $otp_code, $email): void {
            $wa_result = sendWhatsAppText(
                $chat_id,
                "Your Aluria registration code is: {$otp_code}\n\nThis code expires in 10 minutes. If you didn't request this, you can ignore this message."
            );
            if (!($wa_result['success'] ?? false)) {
                error_log('Send-otp WhatsApp send failed for ' . $email . ': ' . json_encode($wa_result));
            }
        });
    }

    // 8. Audit log
    writeAuthLog($conn, 'send_otp_requested', null, $email);

    authResponse(200, GENERIC_OTP_SENT_MESSAGE);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            requestRegisterOtp($conn, $input);
            break;
        default:
            methodNotAllowed(['POST']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
