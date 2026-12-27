<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/ppn.php';

// Pengaturan penjualan per perusahaan (migrasi v74). Saat ini hanya sales_invoice_tax_method.
// Baris yang belum ada berarti default 'item_tax' (perilaku lama).
function getSalesSetting($conn, $company_id) {
    jsonResponse(200, 'Sales setting found', [
        'sales_invoice_tax_method' => getSalesInvoiceTaxMethod($conn, $company_id),
        'allowed_values'           => SALES_INVOICE_TAX_METHODS,
    ]);
}

function updateSalesSetting($conn, $input, $username, $company_id) {
    if (!array_key_exists('sales_invoice_tax_method', $input)) {
        jsonResponse(400, 'sales_invoice_tax_method is required');
        return;
    }
    $method = $input['sales_invoice_tax_method'];
    if (!is_string($method) || !in_array($method, SALES_INVOICE_TAX_METHODS, true)) {
        jsonResponse(400, 'sales_invoice_tax_method must be one of: ' . implode(', ', SALES_INVOICE_TAX_METHODS));
        return;
    }

    $method_sql  = mysqli_real_escape_string($conn, $method);
    $username_sql = mysqli_real_escape_string($conn, $username);
    $now         = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".sales_company_setting
            (company_id, sales_invoice_tax_method, created_by, created_at)
            VALUES ('$company_id', '$method_sql', '$username_sql', '$now')
            ON DUPLICATE KEY UPDATE sales_invoice_tax_method = '$method_sql', updated_by = '$username_sql', updated_at = '$now'";

    mysqli_query($conn, $sql); // mysqli_report STRICT: a failure throws, it never returns false
    getSalesSetting($conn, $company_id);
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

    switch ($method) {
        case 'GET':
            getSalesSetting($conn, $company_id);
            break;
        case 'PUT':
            if (!userHasPermission($conn, $app_role_id, 'master.company_setting.manage')) {
                jsonResponse(403, 'You do not have permission to manage this master data');
                break;
            }
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateSalesSetting($conn, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT']);
    }

} catch (Exception $e) {
    handleModuleException($e);
}
