<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/notification.php';
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/permission.php';
require_once __DIR__ . '/../helpers/national_holiday_import.php';

const NOTIFICATION_WORKING_DAYS_KEY               = 'notification.working_days';
const NOTIFICATION_VALID_DAYS                     = ['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN'];
const NOTIFICATION_USER_SETTING_MANAGE_PERMISSION = 'notification.user_setting.manage';
// Holiday nasional (company_id IS NULL) berlaku untuk semua tenant, jadi hanya admin platform yang boleh
// membuat atau menghapusnya. Key yang sama dipakai master global (BE-NTF-05, MED-24).
const NOTIFICATION_PLATFORM_HOLIDAY_PERMISSION = 'platform.master.manage';

function isValidHolidayDate($value): bool {
    if (!is_string($value)) return false;
    // Round-trip check: createFromFormat rolls invalid dates such as 2026-02-30 over, so the formatted result differs.
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

// Impor libur nasional + cuti bersama sebagai data global (company_id NULL). Hanya admin platform.
// Body: { "year": 2027, "holidays": [ { "holiday_date": "2027-01-01", "label": "Libur Nasional: ..." } ] }
function importNationalHolidaysEndpoint($conn, $input, $username, $app_role_id) {
    if (!userHasPermission($conn, $app_role_id, NOTIFICATION_PLATFORM_HOLIDAY_PERMISSION)) {
        jsonResponse(403, 'Impor libur nasional hanya bisa dilakukan oleh admin platform');
        return;
    }
    $year     = isset($input['year']) ? (int)$input['year'] : 0;
    $holidays = $input['holidays'] ?? null;
    if ($year < 2000 || $year > 2200) {
        jsonResponse(400, 'year must be a valid 4-digit year');
        return;
    }
    if (!is_array($holidays) || count($holidays) === 0) {
        jsonResponse(400, 'holidays must be a non-empty array');
        return;
    }
    $rows = [];
    foreach ($holidays as $h) {
        if (!is_array($h)) {
            jsonResponse(400, 'each holiday must be an object with holiday_date and label');
            return;
        }
        $rows[] = [
            'holiday_date' => isset($h['holiday_date']) && is_string($h['holiday_date']) ? $h['holiday_date'] : '',
            'label'        => isset($h['label']) && is_string($h['label']) ? $h['label'] : '',
        ];
    }
    try {
        $result = importNationalHolidays($conn, $year, $rows, $username);
    } catch (InvalidArgumentException $e) {
        jsonResponse(400, $e->getMessage());
        return;
    }
    jsonResponse(201, 'National holidays imported', ['inserted' => $result['inserted'], 'skipped' => $result['skipped']]);
}

// Daftar tahun yang punya hari libur untuk company ini (termasuk libur nasional), terbaru dulu.
function getPublicHolidayYears($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT DISTINCT YEAR(holiday_date) AS year FROM " . APP_SCHEMA . ".public_holiday
            WHERE (company_id = '$company_id' OR company_id IS NULL) AND deleted_at IS NULL ORDER BY year DESC");
    $years = $result ? array_map(fn($row) => (int)$row['year'], mysqli_fetch_all($result, MYSQLI_ASSOC)) : [];
    jsonResponse(200, 'Public holiday years found', $years);
}

function getAllPublicHolidays($conn, $company_id, $params) {
    $where = "(company_id = '$company_id' OR company_id IS NULL) AND deleted_at IS NULL";
    if (isset($params['year']) && trim($params['year']) !== '') {
        $year   = (int)$params['year'];
        $where .= " AND YEAR(holiday_date) = $year";
    }

    $result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".public_holiday WHERE $where ORDER BY holiday_date ASC");
    jsonResponse(200, 'Public holidays found', $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : []);
}

function createPublicHoliday($conn, $input, $username, $company_id, $app_role_id) {
    $required = ['holiday_date', 'label'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }
    if (!isValidHolidayDate($input['holiday_date'])) {
        jsonResponse(400, 'holiday_date must be a valid date in YYYY-MM-DD format');
        return;
    }

    // Default is company-specific. Only an explicit company_specific=false (national holiday) needs platform rights.
    $company_scope = !array_key_exists('company_specific', $input) || !empty($input['company_specific']);
    if (!$company_scope && !userHasPermission($conn, $app_role_id, NOTIFICATION_PLATFORM_HOLIDAY_PERMISSION)) {
        jsonResponse(403, 'Holiday nasional hanya bisa dibuat oleh admin platform');
        return;
    }

    $holiday_date = mysqli_real_escape_string($conn, $input['holiday_date']);
    $label        = mysqli_real_escape_string($conn, trim($input['label']));

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".public_holiday
            WHERE holiday_date = '$holiday_date' AND " . ($company_scope ? "company_id = '$company_id'" : 'company_id IS NULL') . " AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'A holiday already exists for this date');
        return;
    }

    $id             = generateUUID();
    $now            = date('Y-m-d H:i:s');
    $company_id_sql = $company_scope ? "'$company_id'" : 'NULL';

    mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".public_holiday (id, company_id, holiday_date, label, created_by, created_at)
            VALUES ('$id', $company_id_sql, '$holiday_date', '$label', '$username', '$now')");
    insertAuditLog($conn, $company_id, 'public_holiday', $id, 'created', $username);
    jsonResponse(201, 'Public holiday created successfully', ['id' => $id]);
}

function deletePublicHoliday($conn, $holiday_id, $username, $company_id, $app_role_id) {
    $holiday_id = mysqli_real_escape_string($conn, $holiday_id);

    $check = mysqli_query($conn, "SELECT company_id FROM " . APP_SCHEMA . ".public_holiday
            WHERE id = '$holiday_id' AND (company_id = '$company_id' OR company_id IS NULL) AND deleted_at IS NULL LIMIT 1");
    $row = $check ? mysqli_fetch_assoc($check) : null;
    if (!$row) {
        jsonResponse(404, 'Public holiday not found');
        return;
    }
    // A tenant may delete only its own holidays. A national one (company_id NULL) needs platform rights.
    if ($row['company_id'] === null && !userHasPermission($conn, $app_role_id, NOTIFICATION_PLATFORM_HOLIDAY_PERMISSION)) {
        jsonResponse(403, 'Holiday nasional hanya bisa dihapus oleh admin platform');
        return;
    }

    $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".public_holiday SET deleted_at = '$now' WHERE id = '$holiday_id'");
    insertAuditLog($conn, $company_id, 'public_holiday', $holiday_id, 'deleted', $username);
    jsonResponse(200, 'Public holiday deleted successfully');
}

function getWorkingDays($conn, $company_id) {
    $working_days = json_decode(getCompanySetting($conn, $company_id, NOTIFICATION_WORKING_DAYS_KEY, '["MON","TUE","WED","THU","FRI"]'), true);
    jsonResponse(200, 'Working days retrieved', ['working_days' => $working_days]);
}

function updateWorkingDays($conn, $input, $username, $company_id) {
    if (!isset($input['working_days']) || !is_array($input['working_days']) || count($input['working_days']) === 0) {
        jsonResponse(400, 'working_days must be a non-empty array');
        return;
    }

    $working_days = array_values(array_unique(array_map('strtoupper', $input['working_days'])));
    foreach ($working_days as $day) {
        if (!in_array($day, NOTIFICATION_VALID_DAYS, true)) {
            jsonResponse(400, 'working_days must only contain ' . implode(', ', NOTIFICATION_VALID_DAYS));
            return;
        }
    }

    setCompanySetting($conn, $company_id, NOTIFICATION_WORKING_DAYS_KEY, json_encode($working_days), $username);
    insertAuditLog($conn, $company_id, 'company_setting', NOTIFICATION_WORKING_DAYS_KEY, 'updated', $username);
    jsonResponse(200, 'Working days updated successfully', ['working_days' => $working_days]);
}

function getWhatsAppOptOut($conn, $target_user_id, $company_id) {
    $target_user_id_sql = mysqli_real_escape_string($conn, $target_user_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . CORE_SCHEMA . ".app_user
            WHERE user_id COLLATE utf8mb4_general_ci = '$target_user_id_sql' AND company_id = '$company_id' LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'User not found');
        return;
    }

    jsonResponse(200, 'WhatsApp notification setting retrieved', [
        'user_id'             => $target_user_id,
        'is_whatsapp_enabled' => isWhatsAppEnabledForUser($conn, $target_user_id),
    ]);
}

function updateWhatsAppOptOut($conn, $target_user_id, $input, $username, $company_id) {
    if (!isset($input['is_enabled']) || !is_bool($input['is_enabled'])) {
        jsonResponse(400, 'is_enabled is required and must be true or false');
        return;
    }

    $target_user_id_sql = mysqli_real_escape_string($conn, $target_user_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . CORE_SCHEMA . ".app_user
            WHERE user_id COLLATE utf8mb4_general_ci = '$target_user_id_sql' AND company_id = '$company_id' LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'User not found');
        return;
    }

    $is_enabled = $input['is_enabled'];
    setUserSetting($conn, $company_id, $target_user_id, NOTIFICATION_WHATSAPP_ENABLED_KEY, $is_enabled ? '1' : '0', $username);
    insertAuditLog($conn, $company_id, 'user_setting', $target_user_id, 'updated', $username, 'WhatsApp notifications ' . ($is_enabled ? 'enabled' : 'disabled'));

    jsonResponse(200, 'WhatsApp notification setting updated successfully', [
        'user_id'             => $target_user_id,
        'is_whatsapp_enabled' => $is_enabled,
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$setting    = !empty(route_action()) ? route_action() : null;
$sub_action = route_param_or_null(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($setting === 'public-holidays') {
        switch ($method) {
            case 'GET':
                if ($sub_action === 'years') {
                    getPublicHolidayYears($conn, $company_id);
                }
                getAllPublicHolidays($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                if ($sub_action === 'national-import') {
                    importNationalHolidaysEndpoint($conn, $input, $username, $app_role_id);
                    break;
                }
                if (!userHasPermission($conn, $app_role_id, 'notification.settings.manage')) {
                    jsonResponse(403, 'You do not have permission to manage notification settings');
                }
                createPublicHoliday($conn, $input, $username, $company_id, $app_role_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'notification.settings.manage')) {
                    jsonResponse(403, 'You do not have permission to manage notification settings');
                }
                if (!$sub_action) { jsonResponse(400, 'Holiday id is required'); }
                deletePublicHoliday($conn, $sub_action, $username, $company_id, $app_role_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST', 'DELETE']);
        }

    } elseif ($setting === 'working-days') {
        switch ($method) {
            case 'GET':
                getWorkingDays($conn, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'notification.settings.manage')) {
                    jsonResponse(403, 'You do not have permission to manage notification settings');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateWorkingDays($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT']);
        }

    } elseif ($setting === 'whatsapp-opt-out') {
        $target_user_id = $sub_action ?: $username;

        if ($target_user_id !== $username && !userHasPermission($conn, $app_role_id, NOTIFICATION_USER_SETTING_MANAGE_PERMISSION)) {
            jsonResponse(403, "You do not have permission to manage another user's notification settings");
            exit;
        }

        switch ($method) {
            case 'GET':
                getWhatsAppOptOut($conn, $target_user_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateWhatsAppOptOut($conn, $target_user_id, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT']);
        }

    } else {
        jsonResponse(404, 'Route not found');
    }

} catch (Exception $e) {
    handleModuleException($e);
}
