<?php
// BE-103 (sisa): stok opname sederhana.
//   GET  /stock-opname                  -> daftar dokumen
//   GET  /stock-opname/{id}             -> detail beserta baris (saldo sistem saat dibuat vs hasil hitung)
//   POST /stock-opname                  -> body {opname_date, location_id?, notes?, items:[{warehouse_lot_id, counted_qty}]}
//   POST /stock-opname/{id}/approve     -> selisih diposting sebagai penyesuaian stok (warehouse.stock.adjust)

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/sql_numeric.php';
require_once __DIR__ . '/../../helpers/warehouse_stock_opname.php';
require_once __DIR__ . '/../../helpers/error_handler.php';

function getStockOpnameList($conn, $company_id, array $params) {
    $where = "o.company_id = ? AND o.deleted_at IS NULL";
    $args  = [$company_id];
    if (isset($params['status']) && in_array($params['status'], ['draft', 'approved'], true)) {
        $where .= " AND o.status = ?";
        $args[] = $params['status'];
    }
    $rows = dbAll($conn, "SELECT o.id, o.opname_date, o.location_id, o.status, o.notes, o.created_by, o.created_at, o.approved_by, o.approved_at,
            (SELECT COUNT(*) FROM " . APP_SCHEMA . ".warehouse_stock_opname_item i WHERE i.stock_opname_id = o.id AND i.deleted_at IS NULL) AS item_count
        FROM " . APP_SCHEMA . ".warehouse_stock_opname o WHERE $where ORDER BY o.created_at DESC LIMIT 200", $args);
    jsonResponse(200, 'Stock opname found', ['data' => $rows]);
}

function getStockOpnameDetail($conn, $company_id, string $opname_id) {
    $row = dbOne($conn, "SELECT * FROM " . APP_SCHEMA . ".warehouse_stock_opname WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$opname_id, $company_id]);
    if (!$row) {
        jsonResponse(404, 'Stock opname not found');
        return;
    }
    $row['items'] = dbAll($conn, "SELECT i.id, i.warehouse_lot_id, i.product_id, p.product_name, l.lot_number, i.system_qty, i.counted_qty,
            (i.counted_qty - i.system_qty) AS difference, i.adjustment_transaction_id
        FROM " . APP_SCHEMA . ".warehouse_stock_opname_item i
        LEFT JOIN " . APP_SCHEMA . ".product p ON p.id = i.product_id
        LEFT JOIN " . APP_SCHEMA . ".warehouse_lot l ON l.id = i.warehouse_lot_id
        WHERE i.stock_opname_id = ? AND i.deleted_at IS NULL ORDER BY p.product_name, l.lot_date", [$opname_id]);
    jsonResponse(200, 'Stock opname found', $row);
}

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
    $username   = (string)$username;
    $opname_id  = route_action();
    $sub_action = route_param(4);

    if ($opname_id === '') {
        if ($method === 'GET') {
            requireModuleView($conn, $app_role_id, 'warehouse_transaction', $method);
            getStockOpnameList($conn, $company_id, $_GET);
        } elseif ($method === 'POST') {
            requireModuleWrite($conn, $app_role_id, 'warehouse_transaction', $method);
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            $opname_date = sqlDate($input['opname_date'] ?? '', 'opname_date');
            try {
                assertAccountingPeriodOpen($conn, $company_id, $opname_date);
            } catch (BusinessRuleException $e) {
                jsonResponse($e->getCode(), $e->getMessage());
                exit;
            }
            $location_id = trim((string)($input['location_id'] ?? '')) ?: null;
            if ($location_id !== null && !isTenantRefValid($conn, 'warehouse_location', $location_id, $company_id)) {
                jsonResponse(404, 'Warehouse location not found');
                exit;
            }
            $notes = trim((string)($input['notes'] ?? '')) ?: null;
            $items = is_array($input['items'] ?? null) ? $input['items'] : [];

            txBegin($conn);
            try {
                $id = createWarehouseStockOpname($conn, $company_id, $username, $opname_date, $location_id, $notes, $items);
                txCommit($conn);
            } catch (BusinessRuleException $e) {
                txRollback($conn);
                jsonResponse($e->getCode(), $e->getMessage());
                exit;
            } catch (Throwable $e) {
                txRollback($conn);
                throw $e;
            }
            jsonResponse(201, 'Stock opname created', ['stock_opname_id' => $id]);
        } else {
            methodNotAllowed(['GET', 'POST']);
        }
        exit;
    }

    if ($sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); exit; }
        requireModuleView($conn, $app_role_id, 'warehouse_transaction', $method);
        getStockOpnameDetail($conn, $company_id, $opname_id);
        exit;
    }

    if ($sub_action !== 'approve') {
        jsonResponse(404, 'Not found');
        exit;
    }
    if ($method !== 'POST') { methodNotAllowed(['POST']); exit; }
    if (!userHasPermission($conn, $app_role_id, 'warehouse.stock.adjust')) {
        jsonResponse(403, 'You do not have permission to approve stock opname');
        exit;
    }

    txBegin($conn);
    try {
        $result = approveWarehouseStockOpname($conn, $company_id, $username, $opname_id);
        txCommit($conn);
    } catch (BusinessRuleException | WarehouseStockException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        exit;
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    jsonResponse(200, 'Stock opname approved', $result);
} catch (Exception $e) {
    handleModuleException($e);
}
