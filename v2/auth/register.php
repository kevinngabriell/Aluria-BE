<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/otp_guard.php';
require_once __DIR__ . '/../helpers/password_policy.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/email_verification.php';


function registerUser($conn, $input): void {
    // 1. Required field validation
    // last_name is optional (D14).
    $required = ['first_name', 'email', 'phone_number', 'password', 'password_confirmation', 'company_code', 'otp_code'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
            authResponse(400, "The {$field} field is required.");
            return;
        }
    }

    // 2. Format validation
    $first_name   = strip_tags(trim($input['first_name']));
    $last_name    = strip_tags(trim((string)($input['last_name'] ?? '')));
    $email        = strtolower(strip_tags(trim($input['email'])));
    $phone_number = strip_tags(trim($input['phone_number']));
    $password     = $input['password'];
    $password_confirmation = $input['password_confirmation'];
    $company_code = strtoupper(strip_tags(trim($input['company_code'])));
    $otp_code     = strip_tags(trim($input['otp_code']));
    $language     = isset($input['language']) && in_array($input['language'], ['id', 'en'], true)
                    ? $input['language']
                    : 'id';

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

    // 3. Password policy (the breach lookup waits for the rate limit below, R2-BE-43)
    $policy_error = validatePasswordPolicy($password, $first_name, $last_name, $email, false);
    if ($policy_error !== null) {
        authResponse(400, $policy_error, 'REG_007');
        return;
    }

    // 4. Password confirmation
    if ($password !== $password_confirmation) {
        authResponse(400, 'Password and confirmation do not match.', 'REG_008');
        return;
    }

    // 5. Rate limits — 10 per IP and 3 per email per hour. Both are counted before any work,
    // so a parallel burst cannot pass the limit (BE-CORE-08).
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

    // 7. Validate company_code
    $stmt = $conn->prepare(
        "SELECT company_id, company_name, status
         FROM " . CORE_SCHEMA . ".app_company
         WHERE UPPER(company_code) = ? AND app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    if (!$stmt) {
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }
    $stmt->bind_param('s', $company_code);
    $stmt->execute();
    $company_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Unknown and inactive companies get the same response, so the endpoint cannot be used to
    // check whether a company_code exists (BE-CORE-11).
    if (!$company_row || $company_row['status'] !== 'active') {
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(404, 'Company code is not valid for registration. Please check your company code.', 'REG_001');
        return;
    }

    $company_id   = $company_row['company_id'];
    $company_name = $company_row['company_name'];

    // 8. Email uniqueness within this app
    $stmt = $conn->prepare(
        "SELECT user_id, email_verified_at, created_at FROM " . CORE_SCHEMA . ".app_user
         WHERE email = ? AND app_id = '" . APP_ID . "'
         LIMIT 1"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $dup = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // A stale unverified account (never verified, older than the TTL) releases the email (R2-BE-45).
    // It is freed inside the registration transaction below.
    $stale_user_id = null;
    if ($dup && isStaleUnverifiedAccount($dup)) {
        $stale_user_id = (string)$dup['user_id'];
        $dup           = null;
    }

    // Answer exactly like a wrong OTP, so this endpoint cannot list registered emails (BE-CORE-22).
    // send-otp sends no code for an existing email, so a legitimate sign-up never reaches this point.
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

    // 10. Resolve default role from explicit config (BE-CORE-11). Account approval does not change the
    // role, so this is the role the employee keeps. Never "oldest role", never Business Owner.
    $default_role_name = trim((string)REGISTRATION_DEFAULT_ROLE_NAME);
    if ($default_role_name === '' || strcasecmp($default_role_name, 'Business Owner') === 0) {
        error_log('register: REGISTRATION_DEFAULT_ROLE_NAME is unset or set to Business Owner');
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    $stmt = $conn->prepare(
        "SELECT app_role_id FROM " . CORE_SCHEMA . ".app_role
         WHERE app_id = '" . APP_ID . "' AND role_name = ?
         LIMIT 1"
    );
    $stmt->bind_param('s', $default_role_name);
    $stmt->execute();
    $default_role_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $default_role_id  = $default_role_row['app_role_id'] ?? null;

    if (!$default_role_id) {
        error_log('register: default role "' . $default_role_name . '" not found for APP_ID ' . APP_ID);
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    // 11. Hash password
    $password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

    // 12. Transaction. Every self-registered user starts pending, including the first user of a company.
    // Owners are created only by register-owner (paid) or Movira (BE-CORE-11). No COUNT(*) check here,
    // so parallel registrations cannot race into an owner.
    $account_status = 'pending';
    $app_role_id    = $default_role_id;
    $conn->begin_transaction();

    try {
        // Free the email of a stale unverified account first (R2-BE-45). If it verified in the meantime, stop.
        if ($stale_user_id !== null && !releaseStaleUnverifiedAccount($conn, $stale_user_id)) {
            $conn->rollback();
            writeAuthLog($conn, 'register_failed', null, $email);
            authResponse(409, 'An account with this email already exists.', 'REG_003');
            return;
        }

        // Insert user
        $user_id  = 'usr_' . bin2hex(random_bytes(10));
        $username = $email;
        $now      = date('Y-m-d H:i:s');

        $stmt = $conn->prepare(
            "INSERT INTO " . CORE_SCHEMA . ".app_user
             (user_id, username, password, account_status, app_id, app_role_id, company_id,
              first_name, last_name, phone_number, language, email, created_at)
             VALUES (?, ?, ?, ?, '" . APP_ID . "', ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            'ssssssssssss',
            $user_id, $username, $password_hash, $account_status, $app_role_id, $company_id,
            $first_name, $last_name, $phone_number, $language, $email, $now
        );
        $stmt->execute();
        $stmt->close();

        // Single-use: if a parallel registration already consumed this OTP, roll the account back.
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
        writeAuthLog($conn, 'register_failed', null, $email);
        // 1062 = duplicate key: a parallel registration with the same email won the unique index.
        if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'app_user')) {
            authResponse(409, 'An account with this email already exists.', 'REG_003');
            return;
        }
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    } catch (Exception $e) {
        $conn->rollback();
        writeAuthLog($conn, 'register_failed', null, $email);
        authResponse(500, 'An unexpected error occurred. Please try again.');
        return;
    }

    // 13. Audit log
    writeAuthLog($conn, 'register_success', $user_id, $email);

    // BE-CORE-06: the account cannot log in until the email is verified. A send failure does not
    // fail registration; the user can request a new code via /account/resend-email-verification.
    // R2-BE-43: the mail is sent after the response (email_sent = queued).
    $email_sent = issueEmailVerificationCode($conn, $email, $language, $ip, true);

    authResponse(201, 'Registration successful. Verify your email with the code we sent. Your account is then pending approval by your company administrator.', null, [
        'email_verification_required' => true,
        'email_sent'                  => $email_sent,
        'user_id'        => $user_id,
        'email'          => $email,
        'first_name'     => $first_name,
        'last_name'      => $last_name,
        'account_status' => $account_status,
        'company_name'   => $company_name,
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn   = getConn();

    validateJsonContentType();

    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            registerUser($conn, $input);
            break;
        default:
            methodNotAllowed(['POST']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}
