<?php
// K1: POST /unit-cost-fill. Body: {"items": [{"lot_id": "...", "mode": "last_purchase" | "manual", "unit_cost": 12000}]}
//   last_purchase : harga pembelian terakhir produk (server yang menentukan; unit_cost dari klien diabaikan).
//   manual        : unit_cost wajib > 0.
// Semua item dalam satu transaksi: satu kesalahan membatalkan semuanya. Setiap item diaudit (mode, sumber, nilai).
// Setelah itu saldo nilai produk/lokasi yang terdampak dihitung ulang dari lot.

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/unit_cost_fill.php';
require_once __DIR__ . '/../../helpers/error_handler.php';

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
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username   = mysqli_real_escape_string($conn, (string)$username);

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
        exit;
    }
    // Mengisi harga lot mengubah nilai persediaan: butuh hak ubah lot (gudang dan owner).
    if (!userHasPermission($conn, $app_role_id, 'warehouse_lot.update')) {
        jsonResponse(403, 'You do not have permission to fill warehouse lot unit cost');
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    try {
        $items = normalizeUnitCostFillItems($input['items'] ?? null);
    } catch (BusinessRuleException $e) {
        jsonResponse($e->getCode(), $e->getMessage());
        exit;
    }

    txBegin($conn);
    try {
        $results = fillUnitCosts($conn, $company_id, $username, $items);
        txCommit($conn);
    } catch (BusinessRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        exit;
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }

    jsonResponse(200, 'Unit cost filled', [
        'filled'        => $results,
        'remaining_gap' => countUnitCostGapLots($conn, $company_id),
    ]);
} catch (Exception $e) {
    handleModuleException($e);
}
