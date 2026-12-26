<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/account_security.php';
require_once __DIR__ . '/../helpers/whatsapp.php';
require_once __DIR__ . '/../helpers/db.php';

function getMyProfile($conn, $app_user_id, $company_id) {
    $row = dbOne($conn, "SELECT
            u.user_id AS app_user_id, u.first_name, u.last_name, u.email, u.phone_number,
            u.position_id, p.position_name, u.account_status,
            ep.id AS employee_profile_id, ep.gender, ep.birth_date, ep.address,
            ep.emergency_contact_name, ep.emergency_contact_phone,
            ep.employee_code, ep.department, ep.employment_type, ep.join_date,
            ep.supervisor_id, CONCAT(su.first_name, ' ', su.last_name) AS supervisor_name,
            ep.work_location, ep.created_at, ep.updated_at
        FROM " . CORE_SCHEMA . ".app_user u
        LEFT JOIN " . CORE_SCHEMA . ".app_position p ON p.position_id = u.position_id
        LEFT JOIN " . APP_SCHEMA . ".employee_profile ep ON u.user_id COLLATE utf8mb4_general_ci = ep.app_user_id AND ep.deleted_at IS NULL
        LEFT JOIN " . CORE_SCHEMA . ".app_user su ON su.user_id COLLATE utf8mb4_general_ci = ep.supervisor_id
        WHERE u.user_id = ? AND u.company_id = ?
        LIMIT 1", [$app_user_id, $company_id]);

    if (!$row) {
        jsonResponse(404, 'Profile not found');
        return;
    }

    $row['is_active']        = $row['account_status'] === 'verified';
    $row['supervisor_name']  = $row['supervisor_id'] ? $row['supervisor_name'] : null;

    jsonResponse(200, 'Profile found', $row);
}

// Nilai disimpan sebagai data mentah (bukan potongan SQL) dan di-bind lewat dbExec().
// Validasi regex di bawah sudah membatasi karakter, jadi escape tidak diperlukan (BE-CORE-25).
function updateMyProfile($conn, $app_user_id, $input, $username, $company_id) {
    $user_row = dbOne($conn, "SELECT email, phone_number, password FROM " . CORE_SCHEMA . ".app_user WHERE user_id = ? AND company_id = ? LIMIT 1", [$app_user_id, $company_id]);
    if (!$user_row) {
        jsonResponse(404, 'Profile not found');
        return;
    }

    $app_user_updates = []; // kolom app_user => nilai

    if (isset($input['first_name'])) {
        $val = trim((string)$input['first_name']);
        if (!validatePersonName($val)) {
            jsonResponse(400, 'first_name must be 1-100 characters of letters, spaces, dots, apostrophes, commas, or hyphens');
            return;
        }
        $app_user_updates['first_name'] = $val;
    }
    if (isset($input['last_name'])) {
        // Last name is optional (D14). An empty value clears it.
        $val = trim((string)$input['last_name']);
        if (!validateOptionalPersonName($val)) {
            jsonResponse(400, 'last_name must be 1-100 characters of letters, spaces, dots, apostrophes, commas, or hyphens');
            return;
        }
        $app_user_updates['last_name'] = $val;
    }
    // phone_number is the only channel for password reset, so changing it is guarded:
    // the current password and a code sent to the NEW number are required (checked below).
    $phone_provided = false;
    $phone_change   = null; // set only when the number really changes
    if (isset($input['phone_number'])) {
        $phone_provided = true;
        $val = trim((string)$input['phone_number']);
        if (!preg_match('/^(\+62|08)[0-9]{8,13}$/', $val)) {
            jsonResponse(400, 'phone_number must be a valid Indonesian number starting with 08 or +62');
            return;
        }
        // R2-BE-118: nomor selalu disimpan dalam bentuk 08… (sama seperti register). Nomor yang sama
        // dalam bentuk lain (+62…, 62…) hanya diganti formatnya, tanpa OTP, karena pemiliknya tidak berubah.
        $phone_normalized = normalizeIndonesianPhone($val);
        if (isPhoneChanged($user_row['phone_number'], $val)) {
            $phone_change                      = ['normalized' => $phone_normalized];
            $app_user_updates['phone_number']  = $phone_normalized;
        } elseif ((string)$user_row['phone_number'] !== $phone_normalized) {
            $app_user_updates['phone_number']  = $phone_normalized;
        }
    }

    // FE-66: the UI language is saved on the account so the next login restores it (login returns app_user.language).
    if (isset($input['language'])) {
        $val = is_string($input['language']) ? strtolower(trim($input['language'])) : '';
        if (!in_array($val, ['id', 'en'], true)) {
            jsonResponse(400, 'language must be id or en');
            return;
        }
        $app_user_updates['language'] = $val;
    }

    $profile_fields = []; // kolom employee_profile => nilai (null = NULL di DB)

    if (isset($input['gender'])) {
        $val = trim((string)$input['gender']);
        if ($val === '') {
            $profile_fields['gender'] = null;
        } elseif (!in_array($val, ['male', 'female'], true)) {
            jsonResponse(400, 'gender must be male or female');
            return;
        } else {
            $profile_fields['gender'] = $val;
        }
    }
    if (isset($input['birth_date'])) {
        $val = trim((string)$input['birth_date']);
        if ($val === '') {
            $profile_fields['birth_date'] = null;
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            jsonResponse(400, 'birth_date must be YYYY-MM-DD format');
            return;
        } else {
            $profile_fields['birth_date'] = $val;
        }
    }
    if (isset($input['address'])) {
        $val = trim((string)$input['address']);
        $profile_fields['address'] = $val !== '' ? $val : null;
    }
    if (isset($input['emergency_contact_name'])) {
        $val = trim((string)$input['emergency_contact_name']);
        if ($val === '') {
            $profile_fields['emergency_contact_name'] = null;
        } elseif (!preg_match('/^[a-zA-Z\s\-]{2,200}$/', $val)) {
            jsonResponse(400, 'emergency_contact_name must be 2-200 characters and contain letters, spaces, or hyphens only');
            return;
        } else {
            $profile_fields['emergency_contact_name'] = $val;
        }
    }
    if (isset($input['emergency_contact_phone'])) {
        $val = trim((string)$input['emergency_contact_phone']);
        if ($val === '') {
            $profile_fields['emergency_contact_phone'] = null;
        } elseif (!preg_match('/^(\+62|08)[0-9]{8,13}$/', $val)) {
            jsonResponse(400, 'emergency_contact_phone must be a valid Indonesian number starting with 08 or +62');
            return;
        } else {
            $profile_fields['emergency_contact_phone'] = $val;
        }
    }

    if (empty($app_user_updates) && empty($profile_fields) && !$phone_provided) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $phone_otp_id = null;
    if ($phone_change !== null) {
        $email = (string)$user_row['email'];
        if (consumeRateLimit($conn, 'profile_phone_change_failed:email:' . $email, 5, 15)) {
            jsonResponse(429, 'Too many failed attempts. Please try again in 15 minutes.');
            return;
        }

        $current_password = is_string($input['current_password'] ?? null) ? $input['current_password'] : '';
        if ($current_password === '') {
            jsonResponse(400, 'current_password is required to change phone_number');
            return;
        }
        if (!password_verify($current_password, (string)$user_row['password'])) {
            writeAuthLog($conn, 'profile_phone_change_failed', $app_user_id, $email);
            jsonResponse(400, 'Current password is incorrect');
            return;
        }

        releaseRateLimit($conn, 'profile_phone_change_failed:email:' . $email, 15);
        $phone_otp_code = is_string($input['phone_otp_code'] ?? null) ? trim($input['phone_otp_code']) : '';
        if (!preg_match('/^[0-9]{6}$/', $phone_otp_code)) {
            jsonResponse(400, 'phone_otp_code is required to change phone_number (request it via POST /profile/phone-otp)');
            return;
        }
        // Bound to the new number (channel_target) and counted atomically (R2-BE-49).
        $phone_otp = verifyAndConsumeOtp($conn, $phone_change['normalized'], 'change_phone', $phone_otp_code, $phone_change['normalized']);
        if ($phone_otp->status !== OtpResult::OK) {
            writeAuthLog($conn, 'profile_phone_change_failed', $app_user_id, $email);
            jsonResponse(400, $phone_otp->status === OtpResult::RATE_LIMITED
                ? 'Too many attempts. Request a new code.'
                : 'Invalid or expired verification code.');
            return;
        }
        $phone_otp_id = $phone_otp->otp_id;
    }

    $now = date('Y-m-d H:i:s');

    $conn->begin_transaction();

    try {
        if (!empty($app_user_updates)) {
            // Nama kolom berasal dari kode di atas (bukan input user), nilai lewat bind.
            $set_parts = [];
            $params    = [];
            foreach ($app_user_updates as $col => $val) {
                $set_parts[] = "$col = ?";
                $params[]    = $val;
            }
            $set_parts[] = "updated_by = ?";
            $set_parts[] = "updated_at = ?";
            array_push($params, $username, $now, $app_user_id, $company_id);
            dbExec($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET " . implode(', ', $set_parts) . " WHERE user_id = ? AND company_id = ?", $params);
        }

        if ($phone_otp_id !== null) {
            // markOtpUsed() is the atomic version in helpers/otp_guard.php: FALSE means a parallel
            // request already used this code, so the whole update rolls back.
            if (!markOtpUsed($conn, $phone_otp_id, $now)) {
                throw new OtpUnavailableException('phone verification code already used');
            }
        }

        if (!empty($profile_fields)) {
            $profile_row = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".employee_profile WHERE app_user_id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$app_user_id, $company_id]);

            if ($profile_row) {
                $set_parts = [];
                $params    = [];
                foreach ($profile_fields as $col => $val) {
                    $set_parts[] = "$col = ?";
                    $params[]    = $val;
                }
                $set_parts[] = "updated_by = ?";
                $set_parts[] = "updated_at = ?";
                array_push($params, $username, $now, $profile_row['id']);
                dbExec($conn, "UPDATE " . APP_SCHEMA . ".employee_profile SET " . implode(', ', $set_parts) . " WHERE id = ?", $params);
            } else {
                $employee_profile_id = generateUUID();
                $columns = array_merge(['id', 'company_id', 'app_user_id'], array_keys($profile_fields), ['created_by', 'created_at']);
                $params  = array_merge([$employee_profile_id, $company_id, $app_user_id], array_values($profile_fields), [$username, $now]);
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".employee_profile (" . implode(', ', $columns) . ") VALUES ($placeholders)", $params);
            }
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to update profile', safeErrorResponse($e));
        return;
    }

    if ($phone_change !== null) {
        // Notify the old number so the real owner notices an unexpected change.
        sendSecurityNotice(
            $user_row['phone_number'] ?? null,
            "The phone number on your Aluria account was changed. If this wasn't you, contact your company administrator immediately."
        );
        writeAuthLog($conn, 'profile_phone_changed', $app_user_id, (string)$user_row['email']);
    }

    jsonResponse(200, 'Profile updated successfully');
}

// POST /profile/phone-otp — step 1 of a phone change. Proves the caller knows the password
// and that the new number is reachable (the code goes to the NEW number only).
function requestPhoneChangeOtp($conn, $app_user_id, $input, $company_id) {
    $user_row = dbOne($conn, "SELECT email, phone_number, password FROM " . CORE_SCHEMA . ".app_user WHERE user_id = ? AND company_id = ? LIMIT 1", [$app_user_id, $company_id]);
    if (!$user_row) {
        jsonResponse(404, 'Profile not found');
        return;
    }

    $email = (string)$user_row['email'];
    if (consumeRateLimit($conn, 'profile_phone_otp_requested:email:' . $email, 5, 60)) {
        jsonResponse(429, 'Too many verification codes requested. Please try again later.');
        return;
    }
    // R2-BE-26: a wrong password is counted; a correct one gives the unit back (see below).
    if (consumeRateLimit($conn, 'profile_phone_change_failed:email:' . $email, 5, 15)) {
        jsonResponse(429, 'Too many failed attempts. Please try again in 15 minutes.');
        return;
    }

    $raw_phone = is_string($input['phone_number'] ?? null) ? trim($input['phone_number']) : '';
    if (!preg_match('/^(\+62|08)[0-9]{8,13}$/', $raw_phone)) {
        jsonResponse(400, 'phone_number must be a valid Indonesian number starting with 08 or +62');
        return;
    }
    if (!isPhoneChanged($user_row['phone_number'], $raw_phone)) {
        jsonResponse(400, 'phone_number is already the number on this account');
        return;
    }

    $current_password = is_string($input['current_password'] ?? null) ? $input['current_password'] : '';
    if ($current_password === '') {
        jsonResponse(400, 'current_password is required to change phone_number');
        return;
    }
    if (!password_verify($current_password, (string)$user_row['password'])) {
        writeAuthLog($conn, 'profile_phone_change_failed', $app_user_id, $email);
        jsonResponse(400, 'Current password is incorrect');
        return;
    }

    releaseRateLimit($conn, 'profile_phone_change_failed:email:' . $email, 15);
    $normalized = normalizeIndonesianPhone($raw_phone);
    // channel_target = the new number, so the code only works for that number (checked at phone change).
    $otp_code   = issueOtpRecord($conn, $normalized, 'change_phone', getUserIP(), $normalized)['code'];

    // Dev default OTP (see helpers/otp.php): nothing to deliver.
    if (devDefaultOtp() === null) {
        $wa_result = sendWhatsAppText(
            buildWhatsAppChatId($normalized),
            "Your Aluria phone number change code is: {$otp_code}\n\nThis code expires in 10 minutes. If you didn't request this, you can ignore this message."
        );
        if (!($wa_result['success'] ?? false)) {
            error_log('Phone-change OTP WhatsApp send failed for user ' . $app_user_id . ': ' . json_encode($wa_result));
            jsonResponse(502, 'Could not send the verification code to the new phone number. Please try again.');
            return;
        }
    }

    writeAuthLog($conn, 'profile_phone_otp_requested', $app_user_id, (string)$user_row['email']);

    jsonResponse(200, 'Verification code sent to the new phone number.');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_user_id = $authUser['user_id'] ?? null;
$username    = (string)(currentActorId($authUser));

if (!$company_id || !$app_user_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    $conn = getConn();
    // company_id dan username tidak di-escape di sini: keduanya dikirim sebagai parameter bind (BE-CORE-25).

    switch ($method) {
        case 'GET':
            getMyProfile($conn, $app_user_id, $company_id);
            break;
        case 'PUT':
        case 'PATCH':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateMyProfile($conn, $app_user_id, $input, $username, $company_id);
            break;
        case 'POST':
            if (route_action() !== 'phone-otp') {
                methodNotAllowed(['GET', 'PUT', 'PATCH']);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            requestPhoneChangeOtp($conn, $app_user_id, $input, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT', 'PATCH', 'POST']);
    }

} catch (Exception $e) {
    handleModuleException($e);
}
