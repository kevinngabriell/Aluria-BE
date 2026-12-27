<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/stock_card.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

// GET /stock-card?product_id=…[&warehouse_lot_id=…][&page=…][&limit=…]
// Kartu stok per produk (atau per lot) dengan saldo berjalan. Lihat helpers/stock_card.php.
function getStockCard($conn, $company_id, $params) {
    $product_id = trim((string)($params['product_id'] ?? ''));
    if ($product_id === '') {
        jsonResponse(400, 'product_id is required');
        return;
    }
    $lot_id = trim((string)($params['warehouse_lot_id'] ?? ''));

    $paging = stockCardPaging($params);
    $card   = fetchStockCard($conn, APP_SCHEMA, $company_id, $product_id, $lot_id !== '' ? $lot_id : null, $paging);

    jsonResponse(200, 'Stock card found', [
        'data'       => $card['rows'],
        'summary'    => $card['summary'],
        'pagination' => buildPagination($paging, $card['total']),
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

try {
    $conn = getConn();
    // Kartu stok adalah bagian dari riwayat transaksi gudang, jadi izinnya ikut warehouse_transaction.
    requireModuleView($conn, $authUser['app_role_id'] ?? null, 'warehouse_transaction', $method);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    switch ($method) {
        case 'GET':
            getStockCard($conn, $company_id, $_GET);
            break;
        default:
            methodNotAllowed(['GET']);
    }
} catch (Exception $e) {
    handleModuleException($e);
}
