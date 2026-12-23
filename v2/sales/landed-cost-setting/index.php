<?php
// BE-TRX-21 (landed cost): metode HPP per perusahaan.
//   GET /landed-cost-setting  -> {landed_cost_method}. Semua user yang login di company itu.
//   PUT /landed-cost-setting  -> body {landed_cost_method: manual|fifo|average}. Permission sales_profit.approve,
//                                karena metode ini mengubah laba yang dilaporkan.
// Perubahan hanya berlaku untuk Surat Jalan yang di-approve setelahnya dan untuk Sales Profit baru/revisi.

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/landed_cost.php';

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    $conn     = getConn();
    $username = (string)currentActorId($authUser);

    if ($method === 'GET') {
        jsonResponse(200, 'Landed cost setting found', ['landed_cost_method' => getLandedCostMethod($conn, $company_id)]);
    } elseif ($method === 'PUT') {
        if (!userHasPermission($conn, $app_role_id, 'sales_profit.approve')) {
            jsonResponse(403, 'You do not have permission to change the landed cost method');
            exit;
        }
        $input  = input();
        $value  = trim((string)($input['landed_cost_method'] ?? ''));
        if (!in_array($value, LANDED_COST_METHODS, true)) {
            jsonResponse(400, 'landed_cost_method must be one of ' . implode(', ', LANDED_COST_METHODS));
            exit;
        }

        $now = date('Y-m-d H:i:s');
        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".sales_company_setting
                (company_id, landed_cost_method, created_by, created_at, updated_by, updated_at)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE landed_cost_method = VALUES(landed_cost_method),
                updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)",
            [$company_id, $value, $username, $now, $username, $now]);

        insertAuditLog($conn, $company_id, 'sales_company_setting', $company_id, 'landed_cost_method_changed', $username, $value);
        jsonResponse(200, 'Landed cost method updated', ['landed_cost_method' => $value]);
    } else {
        methodNotAllowed(['GET', 'PUT']);
        exit;
    }
} catch (Exception $e) {
    handleModuleException($e);
}
