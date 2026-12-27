<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/otp_guard.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/login_guard.php';
require_once __DIR__ . '/../helpers/login_session.php';
require_once __DIR__ . '/../helpers/owner_mfa.php';


// POST /account/verify-login-otp  {mfa_challenge_id, otp_code}
// Second step of the Business Owner's sign-in (D16). The challenge comes from POST /account/login, which
// answered mfa_required. Only a correct, unused, unexpired code starts the session.
function verifyLoginOtp($conn, array $input): void {
    foreach (['mfa_challenge_id', 'otp_code'] as $field) {
        if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }
    $challenge_id = trim((string)$input['mfa_challenge_id']);
    $otp_code     = trim((string)$input['otp_code']);

    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $challenge_id)) {
        authResponse(400, 'Invalid or expired verification code.', 'MFA_002');
        return;
    }
    if (!validateOtpCode($otp_code)) {
        authResponse(400, 'The otp_code field must be a 6-digit numeric code.');
        return;
    }

    // Per-IP limit, counted before any work (R2-BE-26). The per-code limit (5 guesses) is in verifyAndConsumeOtpById().
    $ip = getUserIP();
    if (consumeRateLimit($conn, 'login_mfa:ip:' . $ip, 20, 15)) {
        authResponse(429, 'Too many attempts. Please try again later.', 'RATE_003');
        return;
    }

    $user_id = ownerMfaChallengeUserId($conn, $challenge_id);
    if ($user_id === null) {
        authResponse(400, 'Invalid or expired verification code.', 'MFA_002');
        return;
    }

    $otp = verifyAndConsumeOtpById($conn, $challenge_id, OWNER_MFA_PURPOSE, $otp_code);
    if ($otp->status === OtpResult::RATE_LIMITED) {
        authResponse(429, 'Too many attempts. Please sign in again to get a new code.', 'MFA_003');
        return;
    }
    if ($otp->status !== OtpResult::OK) {
        writeAuthLog($conn, 'login_mfa_failed', $user_id, '');
        authResponse(400, 'Invalid or expired verification code.', 'MFA_002');
        return;
    }

    // Single use: a parallel request that already used this code loses here.
    if (!markOtpUsed($conn, $otp->otp_id, date('Y-m-d H:i:s'))) {
        authResponse(400, 'Invalid or expired verification code.', 'MFA_002');
        return;
    }

    // The account may have changed while the code was pending (suspended, company inactive, trial ended).
    $row = fetchLoginUser($conn, 'user_id', $user_id);
    if ($row === null) {
        authResponse(400, 'Invalid or expired verification code.', 'MFA_002');
        return;
    }
    $block = loginBlockReason($conn, $row);
    if ($block !== null) {
        if ($block['log_event'] !== null) {
            writeAuthLog($conn, $block['log_event'], $row['user_id'], (string)$row['email']);
        }
        authResponse($block['http'], $block['message'], $block['error_code']);
        return;
    }

    completeLogin($conn, $row, (string)$row['email'], $ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }
    verifyLoginOtp($conn, json_decode(file_get_contents('php://input'), true) ?? []);

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
