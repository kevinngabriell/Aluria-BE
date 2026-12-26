<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/otp_guard.php';
require_once __DIR__ . '/../helpers/password_policy.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/email_verification.php';
require_once __DIR__ . '/../helpers/otp.php';


// Owner self-sign-up, pay first:
//   1. verify OTP (same /account/send-otp flow as employee registration)
//   2. create the company 'inactive' and its owner 'waiting_payment' (login answers AUTH_003 until paid)
//   3. start a bank-transfer payment for the chosen Movira package (helpers/subscription.php)
//   4. staff confirm the transfer (subscription/manual_reconcile.php) and that activates subscription + company + owner
// Nothing here grants access; only a verified payment does.

function generateCompanyCode($conn, string $business_name): string {
    $base = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $business_name));
    $base = str_pad(substr($base, 0, 6), 3, 'X');

    for ($i = 0; $i < 10; $i++) {
        $code = $base . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $stmt = $conn->prepare("SELECT 1 FROM " . CORE_SCHEMA . ".app_company WHERE company_code = ? LIMIT 1");
        $stmt->bind_param('s', $code);
        $stmt->execute();
        $taken = $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$taken) return $code;
    }
    throw new Exception('Could not generate a unique company code');
}

function registerOwner($conn, $input): void {
    // last_name is optional (D14).
    $required = ['business_name', 'first_name', 'email', 'phone_number', 'password', 'password_confirmation', 'otp_code', 'service_id'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }

    $business_name = trim(strip_tags($input['business_name']));
    $first_name    = strip_tags(trim($input['first_name']));
    $last_name     = strip_tags(trim((string)($input['last_name'] ?? '')));
    $email         = strtolower(strip_tags(trim($input['email'])));
    $phone_number  = strip_tags(trim($input['phone_number']));
    $password      = $input['password'];
    $otp_code      = strip_tags(trim($input['otp_code']));
    $service_id    = trim((string)$input['service_id']);
    $language      = isset($input['language']) && in_array($input['language'], ['id', 'en'], true) ? $input['language'] : 'id';

    if (mb_strlen($business_name) < 2 || mb_strlen($business_name) > 100) {
        authResponse(400, 'The business_name field must be 2-100 characters.');
        return;
    }
    if (!validatePersonName($first_name)) {
        authResponse(400, 'The first_name field must be 1-100 characters of letters, spaces, dots, apostrophes, commas, or hyphens.');
        return;
    }
    if (!validateOptionalPersonName($last_name)) {
        authResponse(400, 'The last_name field must be 1-100 characters of letters, spaces, dots, apostrophes, commas, or hyphens.');
        return;
    }
    if (!validateEmailAddress($email)) {
        authResponse(400, 'The email field must be a valid email address (max 50 characters).');
        return;
    }
    if (!validatePhoneNumber($phone_number)) {
        authResponse(400, 'The phone_number field must be a valid phone number (08…, +62… or + and the country code).');
        return;
    }
    if (!validateOtpCode($otp_code)) {
        authResponse(400, 'The otp_code field must be a 6-digit numeric code.');
        return;
    }
    $phone_number = normalizePhoneNumber($phone_number);

    // The breach lookup waits for the rate limit below (R2-BE-43).
    $policy_error = validatePasswordPolicy($password, $first_name, $last_name, $email, false);
    if ($policy_error !== null) {
        authResponse(400, $policy_error, 'REG_007');
        return;
    }
    if ($password !== $input['password_confirmation']) {
        authResponse(400, 'Password and confirmation do not match.', 'REG_008');
        return;
    }

    // Counted before any work so parallel bursts cannot pass the limit (BE-CORE-08).
    $ip            = getUserIP();
    $ip_limited    = consumeRateLimit($conn, 'register:ip:' . $ip, 10, 60);
    $email_limited = consumeRateLimit($conn, 'register:email:' . $email, 3, 60);
    if ($ip_limited || $email_limited) {
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(429, 'Too many registration attempts. Please try again later.', 'RATE_003');
        return;
    }

    // Breach lookup (HIBP, outside service) runs only now, after the limit (R2-BE-43).
    if (isBreachedPassword($password)) {
        authResponse(400, PASSWORD_BREACHED_MESSAGE, 'REG_007');
        return;
    }

    // Only public packages can be bought at sign-up (there is no customer to hold a private offer yet).
    $packages = fetchPurchasablePackages($conn, null, $service_id);
    if (!$packages) {
        authResponse(404, 'Package not found or cannot be purchased online.', 'REG_010');
        return;
    }
    $package = $packages[0];

    $stmt = $conn->prepare("SELECT user_id, email_verified_at, created_at FROM " . CORE_SCHEMA . ".app_user WHERE email = ? AND app_id = '" . APP_ID . "' LIMIT 1");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $dup = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    // A stale unverified account releases the email (R2-BE-45), freed inside the transaction below.
    $stale_user_id = null;
    if ($dup && isStaleUnverifiedAccount($dup)) {
        $stale_user_id = (string)$dup['user_id'];
        $dup           = null;
    }
    // Answer exactly like a wrong OTP, so this endpoint cannot list registered emails (BE-CORE-22).
    if ($dup) {
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(400, 'Invalid or expired OTP code.', 'REG_004');
        return;
    }

    // Shared OTP check (helpers/otp.php, BE-CORE-28).
    $otp = verifyAndConsumeOtp($conn, $email, 'register', $otp_code, $phone_number);
    if ($otp->status === OtpResult::INVALID) {
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(400, 'Invalid or expired OTP code.', 'REG_004');
        return;
    }
    if ($otp->status === OtpResult::RATE_LIMITED) {
        authResponse(429, 'Too many OTP attempts. Request a new code.', 'REG_005');
        return;
    }
    $otp_id = $otp->otp_id;

    $stmt = $conn->prepare(
        "SELECT app_role_id FROM " . CORE_SCHEMA . ".app_role WHERE app_id = '" . APP_ID . "' AND role_name = 'Business Owner' LIMIT 1"
    );
    $stmt->execute();
    $owner_role = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$owner_role) {
        error_log('register-owner: Business Owner role is missing for APP_ID ' . APP_ID);
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    $password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $now           = date('Y-m-d H:i:s');
    $company_id    = generateUUID();
    $user_id       = 'usr_' . bin2hex(random_bytes(10));

    $conn->begin_transaction();
    try {
        // Free the email of a stale unverified account first (R2-BE-45). If it verified in the meantime, stop.
        if ($stale_user_id !== null && !releaseStaleUnverifiedAccount($conn, $stale_user_id)) {
            $conn->rollback();
            writeAuthLog($conn, 'register_failed', null, $email);
            authResponse(409, 'An account with this email already exists.', 'REG_003');
            return;
        }

        $company_code = generateCompanyCode($conn, $business_name);

        $stmt = $conn->prepare(
            "INSERT INTO " . CORE_SCHEMA . ".app_company (company_id, company_code, company_name, app_id, status, created_at)
             VALUES (?, ?, ?, '" . APP_ID . "', 'inactive', ?)"
        );
        $stmt->bind_param('ssss', $company_id, $company_code, $business_name, $now);
        $stmt->execute();
        $stmt->close();

        // signup_service_id: the package chosen now, used by /account/verify-email to start the trial or payment.
        $stmt = $conn->prepare(
            "INSERT INTO " . CORE_SCHEMA . ".app_user
             (user_id, username, password, account_status, app_id, app_role_id, company_id,
              first_name, last_name, phone_number, language, email, created_at, signup_service_id)
             VALUES (?, ?, ?, 'waiting_payment', '" . APP_ID . "', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            'ssssssssssss',
            $user_id, $email, $password_hash, $owner_role['app_role_id'], $company_id,
            $first_name, $last_name, $phone_number, $language, $email, $now, $package['service_id']
        );
        $stmt->execute();
        $stmt->close();

        // Single-use: if a parallel registration already consumed this OTP, roll everything back.
        if (!markOtpUsed($conn, $otp_id, $now)) {
            throw new OtpUnavailableException('OTP already used');
        }

        $conn->commit();
    } catch (OtpUnavailableException $e) {
        $conn->rollback();
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(400, 'Invalid or expired OTP code.', 'REG_004');
        return;
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        error_log('register-owner failed: ' . $e->getMessage());
        writeAuthLog($conn, 'register_failed', null, $email);
        // 1062 = duplicate key on app_user: a parallel registration with the same email won the unique index.
        if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'app_user')) {
            authResponse(409, 'An account with this email already exists.', 'REG_003');
            return;
        }
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    } catch (Exception $e) {
        $conn->rollback();
        error_log('register-owner failed: ' . $e->getMessage());
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    writeAuthLog($conn, 'register_success', $user_id, $email);

    // BE-CORE-06: the free trial and the payment link are NOT started here. They start only after
    // the email is verified (POST /account/verify-email), so a fake or stolen email cannot claim a trial.
    // R2-BE-43: the mail is sent after the response (email_sent = queued).
    $email_sent = issueEmailVerificationCode($conn, $email, $language, $ip, true);

    authResponse(201, 'Registration successful. Verify your email with the code we sent to start your free trial or payment.', null, [
        'user_id'                     => $user_id,
        'email'                       => $email,
        'company_name'                => $business_name,
        'company_code'                => $company_code,
        'account_status'              => 'waiting_payment',
        'package'                     => ['service_id' => $package['service_id'], 'service_name' => $package['service_name'], 'amount' => $package['service_price']],
        'email_verification_required' => true,
        'email_sent'                  => $email_sent,
        'payment'                     => null,
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }
    registerOwner($conn, json_decode(file_get_contents('php://input'), true) ?? []);

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
