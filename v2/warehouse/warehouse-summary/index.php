<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';

// Backs the 4 stat cards on the Warehouse overview page (totalItems,
// expiringItems, receivedItems, issuedItems).
// BE-103: expiringItems = lot bersaldo dengan expired_at dalam 30 hari ke depan atau sudah lewat
// (kolom expired_at ada di warehouse_lot sejak 2026-12-25_gudang_hpp_persediaan).
function getWarehouseSummary($conn, $company_id) {
    $totalItems = 0;
    $result = mysqli_query($conn, "SELECT COUNT(DISTINCT product_id) AS total
        FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND end_balance > 0");
    if ($result) $totalItems = (int)mysqli_fetch_assoc($result)['total'];

    $expiringItems = 0;
    $result = mysqli_query($conn, "SELECT COUNT(*) AS total
        FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND end_balance > 0
          AND expired_at IS NOT NULL AND expired_at <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
    if ($result) $expiringItems = (int)mysqli_fetch_assoc($result)['total'];

    $movementCounts = ['stock_in' => 0, 'stock_out' => 0];
    $result = mysqli_query($conn, "SELECT transaction_type, COUNT(*) AS total
        FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND transaction_date = CURDATE()
        GROUP BY transaction_type");
    while ($result && $row = mysqli_fetch_assoc($result)) {
        if (isset($movementCounts[$row['transaction_type']])) {
            $movementCounts[$row['transaction_type']] = (int)$row['total'];
        }
    }

    jsonResponse(200, 'Warehouse summary found', [
        'totalItems'    => $totalItems,
        'expiringItems' => $expiringItems,
        'receivedItems' => $movementCounts['stock_in'],
        'issuedItems'   => $movementCounts['stock_out'],
    ]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

try {
    $conn = getConn();
    // R2-BE-24: ringkasan stok memuat nilai persediaan, jadi butuh izin lihat stok gudang.
    if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'warehouse.stock.view')) {
        jsonResponse(403, 'You do not have permission to view the warehouse summary');
    }
    $company_id = mysqli_real_escape_string($conn, $company_id);
    getWarehouseSummary($conn, $company_id);
} catch (Exception $e) {
    handleModuleException($e);
}
