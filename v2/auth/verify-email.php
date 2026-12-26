<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/otp_guard.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/email_verification.php';


// POST /account/verify-email  {email, otp_code}
// Proves the registrant owns the email (BE-CORE-06). For a Business Owner who signed up with a
// trial package, the free trial starts in the same transaction. Paid packages get their payment
// link right after, the same way register-owner used to create it.
function verifyEmail($conn, array $input): void {
    foreach (['email', 'otp_code'] as $field) {
        if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }
    $email    = strtolower(strip_tags(trim((string)$input['email'])));
    $otp_code = strip_tags(trim((string)$input['otp_code']));

    if (!validateEmailAddress($email)) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }
    if (!validateOtpCode($otp_code)) {
        authResponse(400, 'The otp_code field must be a 6-digit numeric code.');
        return;
    }

    // Counted before any work, so parallel guesses cannot pass the limit (R2-BE-26).
    $ip            = getUserIP();
    $ip_limited    = consumeRateLimit($conn, 'verify_email:ip:' . $ip, 20, 60);
    $email_limited = consumeRateLimit($conn, 'verify_email:email:' . $email, 10, 60);
    if ($ip_limited || $email_limited) {
        authResponse(429, 'Too many attempts. Please try again later.', 'RATE_003');
        return;
    }

    $stmt = $conn->prepare(
        "SELECT user_id, account_status, email_verified_at, signup_service_id, app_role_id, company_id, first_name, language, phone_number
         FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "' LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) {
        writeAuthLog($conn, 'verify_email_failed', null, $email);
        authResponse(400, 'Invalid or expired verification code.', 'EMAIL_002');
        return;
    }

    // Shared OTP check (helpers/otp.php, R2-BE-115): counted atomically, then compared in constant time.
    $otp = verifyAndConsumeOtp($conn, $email, 'verify_email', $otp_code);
    if ($otp->status === OtpResult::RATE_LIMITED) {
        authResponse(429, 'Too many attempts. Request a new code.', 'EMAIL_003');
        return;
    }
    if ($otp->status !== OtpResult::OK) {
        writeAuthLog($conn, 'verify_email_failed', $user['user_id'], $email);
        authResponse(400, 'Invalid or expired verification code.', 'EMAIL_002');
        return;
    }
    $otp_row = ['otp_id' => $otp->otp_id];

    if (!emailVerificationPending($user)) {
        authResponse(200, 'Email is already verified.', null, ['email_verified' => true]);
        return;
    }

    // Free trial / first payment: only for an owner who signed up with a package and has not paid yet.
    $stmt = $conn->prepare("SELECT role_name FROM " . CORE_SCHEMA . ".app_role WHERE app_role_id = ? LIMIT 1");
    $stmt->bind_param('s', $user['app_role_id']);
    $stmt->execute();
    $role = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $package = null;
    if ($user['signup_service_id'] && $user['account_status'] === 'waiting_payment' && ($role['role_name'] ?? '') === 'Business Owner') {
        $packages = fetchPurchasablePackages($conn, null, $user['signup_service_id']);
        $package  = $packages[0] ?? null;
    }
    $trial_days = (int)($package['trial_days'] ?? 0);
    $now        = date('Y-m-d H:i:s');
    $trial_started = false;

    $conn->begin_transaction();
    try {
        if (!markOtpUsed($conn, $otp_row['otp_id'], $now)) {
            throw new OtpUnavailableException('verification code already used');
        }

        // Only the request that flips email_verified_at from NULL to a timestamp may start the trial.
        $stmt = $conn->prepare(
            "UPDATE " . CORE_SCHEMA . ".app_user SET email_verified_at = ?
             WHERE user_id = ? AND email_verified_at IS NULL"
        );
        $stmt->bind_param('ss', $now, $user['user_id']);
        $stmt->execute();
        $flipped = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$flipped) {
            throw new OtpUnavailableException('email already verified by a parallel request');
        }

        // R2-BE-50: nomor HP yang sudah pernah punya langganan tidak mendapat trial lagi. Owner tetap
        // bisa membayar paket (jalur di bawah), hanya tanpa masa percobaan.
        if ($package && $trial_days > 0 && phoneTrialAvailable($conn, (string)$user['phone_number'])) {
            activateTrialSubscription($conn, $user['company_id'], $package, $trial_days, $now);
            $trial_started = true;
        }

        $conn->commit();
    } catch (OtpUnavailableException $e) {
        $conn->rollback();
        authResponse(400, 'Invalid or expired verification code.', 'EMAIL_002');
        return;
    } catch (Exception $e) {
        $conn->rollback();
        error_log('verify-email failed: ' . $e->getMessage());
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    writeAuthLog($conn, 'email_verified', $user['user_id'], $email);

    if ($trial_started) {
        authResponse(200, 'Email verified. Your free trial has started.', null, [
            'email_verified' => true,
            'account_status' => 'verified',
            'trial'          => ['days' => $trial_days, 'ends_on' => date('Y-m-d', strtotime("+{$trial_days} days"))],
            'payment'        => null,
        ]);
        return;
    }

    // Paid package: create the bank-transfer payment after the commit. If it cannot be created the owner
    // retries from the login screen (POST /subscription/owner-checkout), which requires a verified email.
    if ($package) {
        $payment = null;
        try {
            $result = startSubscriptionPayment($conn, $user['company_id'], $package, $user['user_id']);
            if ($result['code'] === 201) $payment = $result['data'];
        } catch (Exception $e) {
            error_log('verify-email payment start failed: ' . $e->getMessage());
        }
        authResponse(200, $payment
            ? 'Email verified. Complete the payment to activate your account.'
            : 'Email verified, but the payment link could not be created. Sign in to retry the payment.', null, [
            'email_verified' => true,
            'account_status' => 'waiting_payment',
            'trial'          => null,
            'payment'        => $payment,
        ]);
        return;
    }

    authResponse(200, 'Email verified.', null, ['email_verified' => true]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }
    verifyEmail($conn, json_decode(file_get_contents('php://input'), true) ?? []);

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
