<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php';
require_once __DIR__ . '/../../helpers/audit_log.php'; // R2-BE-106

// Per-company on/off switches (v58/v59). A missing row means every default is
// on, so reads never need to write a row first.
function getWarehouseSetting($conn, $company_id) {
    jsonResponse(200, 'Warehouse setting found', getWarehouseCompanySetting($conn, $company_id));
}

function updateWarehouseSetting($conn, $input, $username, $company_id) {
    $fields = ['qc_hold_enabled', 'fifo_enabled', 'auto_stock_in_enabled', 'shortfall_policy', 'transfer_approval_enabled'];
    if (!array_intersect($fields, array_keys($input))) {
        jsonResponse(400, 'qc_hold_enabled, fifo_enabled, auto_stock_in_enabled, shortfall_policy or transfer_approval_enabled is required');
        return;
    }

    if (array_key_exists('shortfall_policy', $input) && !in_array($input['shortfall_policy'], WAREHOUSE_SHORTFALL_POLICIES, true)) {
        jsonResponse(400, 'shortfall_policy must be one of: ' . implode(', ', WAREHOUSE_SHORTFALL_POLICIES));
        return;
    }

    $qc_hold_enabled       = array_key_exists('qc_hold_enabled', $input) ? (int)(bool)$input['qc_hold_enabled'] : 1;
    $fifo_enabled          = array_key_exists('fifo_enabled', $input) ? (int)(bool)$input['fifo_enabled'] : 1;
    $auto_stock_in_enabled = array_key_exists('auto_stock_in_enabled', $input) ? (int)(bool)$input['auto_stock_in_enabled'] : 1;
    $shortfall_policy      = array_key_exists('shortfall_policy', $input) ? $input['shortfall_policy'] : 'block';
    $transfer_approval_enabled = array_key_exists('transfer_approval_enabled', $input) ? (int)(bool)$input['transfer_approval_enabled'] : 0;
    $shortfall_policy_sql  = "'" . mysqli_real_escape_string($conn, $shortfall_policy) . "'";
    $now                   = date('Y-m-d H:i:s');

    $updates = [];
    foreach (['qc_hold_enabled' => $qc_hold_enabled, 'fifo_enabled' => $fifo_enabled, 'auto_stock_in_enabled' => $auto_stock_in_enabled, 'transfer_approval_enabled' => $transfer_approval_enabled] as $field => $value) {
        if (array_key_exists($field, $input)) $updates[] = "$field = $value";
    }
    if (array_key_exists('shortfall_policy', $input)) $updates[] = "shortfall_policy = $shortfall_policy_sql";
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // R2-BE-106: nilai lama dibaca sebelum upsert, lalu dibandingkan dengan nilai baru.
    // Bool diubah ke 0/1 supaya JSON audit menampilkan angka yang konsisten.
    $before = warehouseSettingAuditValues(getWarehouseCompanySetting($conn, $company_id));

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_company_setting
            (company_id, qc_hold_enabled, fifo_enabled, auto_stock_in_enabled, shortfall_policy, transfer_approval_enabled, created_by, created_at)
            VALUES ('$company_id', $qc_hold_enabled, $fifo_enabled, $auto_stock_in_enabled, $shortfall_policy_sql, $transfer_approval_enabled, '$username', '$now')
            ON DUPLICATE KEY UPDATE " . implode(', ', $updates);

    mysqli_query($conn, $sql);
    $after = warehouseSettingAuditValues(getWarehouseCompanySetting($conn, $company_id));
    insertAuditLog($conn, $company_id, 'warehouse_company_setting', $company_id, 'update', $username, null,
        auditFieldDiff($before, $after));
    getWarehouseSetting($conn, $company_id);
}

function warehouseSettingAuditValues(array $setting): array {
    return array_map(static fn($value) => is_bool($value) ? (int)$value : $value, $setting);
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

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    switch ($method) {
        case 'GET':
            getWarehouseSetting($conn, $company_id);
            break;
        case 'PUT':
            if (!userHasPermission($conn, $app_role_id, 'master.company_setting.manage')) {
                jsonResponse(403, 'You do not have permission to manage this master data');
                break;
            }
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateWarehouseSetting($conn, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT']);
    }

} catch (Exception $e) {
    handleModuleException($e);
}
