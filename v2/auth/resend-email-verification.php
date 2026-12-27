<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/email_verification.php';


// POST /account/resend-email-verification  {email}
// Always answers the same way whether or not the account exists or is already verified (no enumeration).
function resendEmailVerification($conn, array $input): void {
    $email = strtolower(strip_tags(trim((string)($input['email'] ?? ''))));
    if (!validateEmailAddress($email)) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }

    $ip = getUserIP();
    $generic = 'If this email belongs to an account that is waiting for verification, a new code has been sent.';

    if (checkRateLimitByIP($conn, $ip, 'send_email_verification', 10, 60)) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }
    // Max 3 codes per email per hour, same as the register OTP.
    if (countRecentEmailVerificationCodes($conn, $email) >= 3) {
        authResponse(429, 'Too many requests. Please try again later.', 'RATE_003');
        return;
    }

    $stmt = $conn->prepare(
        "SELECT user_id, email_verified_at, language FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "' LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    writeAuthLog($conn, 'send_email_verification_requested', $user['user_id'] ?? null, $email);

    if ($user && emailVerificationPending($user)) {
        // Sent after the response, so a slow mail server does not hold the worker (R2-BE-43).
        issueEmailVerificationCode($conn, $email, $user['language'] ?? 'id', $ip, true);
    }

    authResponse(200, $generic);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }
    resendEmailVerification($conn, json_decode(file_get_contents('php://input'), true) ?? []);

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
