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
require_once __DIR__ . '/../helpers/login_session.php';
require_once __DIR__ . '/../helpers/owner_mfa.php';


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

    // Registration caps the email at 50 characters (validateEmailAddress), so a longer one matches no account.
    // Rejected before any DB work, so an oversized value is never written to the log (R2-BE-26).
    if (strlen($email) > 50) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }

    // 3. IP rate limit — 20 requests per minute. Counted before any work, so a parallel burst cannot pass (R2-BE-26).
    $ip = getUserIP();
    if (consumeRateLimit($conn, 'login:ip:' . $ip, 20, 1)) {
        writeAuthLog($conn, 'login_failed', null, $email);
        authResponse(429, 'Too many login attempts. Please try again later.', 'RATE_002');
        return;
    }

    // 4. Lockout per account + IP pair — 5 attempts per 15 minutes (R2-BE-42). The attempt is counted before
    // the password is checked (R2-BE-26). A correct password gives the unit back (step 7). Another IP cannot
    // lock the owner out of this account, and a password reset clears the count.
    $pair_scope = loginPairScope($email, $ip);
    if (consumeRateLimit($conn, $pair_scope, LOGIN_PAIR_MAX_FAILURES, LOGIN_PAIR_WINDOW_MINUTES)) {
        // Tell the owner their account is being attacked (once per cooldown). The reply is the same
        // whether or not the email exists, so this does not reveal accounts.
        notifyAccountLockout($conn, $email, substr($ip, 0, 45));
        authResponse(429, 'Too many login attempts. Please try again in 15 minutes.', 'RATE_001');
        return;
    }

    // 5. Look up user with company and subscription data (shared with the owner OTP step, helpers/login_session.php)
    $row = fetchLoginUser($conn, 'email', $email);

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
    // Correct password: give back the unit taken in step 4, so only wrong guesses count toward the lock.
    releaseRateLimit($conn, $pair_scope, LOGIN_PAIR_WINDOW_MINUTES);

    // 7b–9b. Email verified, account/company status, trial (shared with SSO, see helpers/login_guard.php)
    $block = loginBlockReason($conn, $row);
    if ($block !== null) {
        if ($block['log_event'] !== null) {
            writeAuthLog($conn, $block['log_event'], $row['user_id'], $email);
        }
        authResponse($block['http'], $block['message'], $block['error_code']);
        return;
    }

    // 10. Owner: second factor (D16). Nothing is signed in until the code is checked in
    // auth/verify-login-otp.php. The token is not in this answer.
    if (OWNER_MFA_ENABLED && isOwnerMfaRole($row['role_name'] ?? null)) {
        $challenge = startOwnerMfaChallenge($conn, $row, $ip);
        if ($challenge === null) {
            authResponse(503, 'Could not send the verification code. Please try again later.', 'MFA_004');
            return;
        }
        writeAuthLog($conn, 'login_mfa_sent', $row['user_id'], $email);
        authResponse(200, 'Verification code sent. Enter it to finish signing in.', null, [
            'mfa_required'     => true,
            'mfa_challenge_id' => $challenge['challenge_id'],
            'channel'          => $challenge['channel'],
            'destination'      => $challenge['destination'],
            'expires_in'       => $challenge['expires_in'],
        ]);
        return;
    }

    // 11–12. Session, httpOnly token cookie (D12), last login and audit (helpers/login_session.php).
    completeLogin($conn, $row, $email, $ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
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
