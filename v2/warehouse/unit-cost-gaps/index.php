<?php
// K1: GET /unit-cost-gaps -> lot bersaldo yang belum punya unit_cost, dengan saran harga pembelian terakhir
// per produk (can_last_purchase = false bila produk belum pernah diterima dari penerimaan Approved).
// Dipakai halaman pengisian harga lot sebelum metode average/fifo bisa diaktifkan.

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/unit_cost_fill.php';
require_once __DIR__ . '/../../helpers/error_handler.php';

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if ($method !== 'GET') {
        methodNotAllowed(['GET']);
        exit;
    }
    requireModuleView($conn, $app_role_id, 'warehouse_lot', $method);

    $lots = unitCostGapLots($conn, $company_id);
    jsonResponse(200, 'Unit cost gaps found', [
        'data'    => $lots,
        'summary' => [
            'total'                => count($lots),
            'can_last_purchase'    => count(array_filter($lots, fn($lot) => $lot['can_last_purchase'])),
            'manual_only'          => count(array_filter($lots, fn($lot) => !$lot['can_last_purchase'])),
            'activation_blocked'   => count($lots) > 0,
        ],
    ]);
} catch (Exception $e) {
    handleModuleException($e);
}
