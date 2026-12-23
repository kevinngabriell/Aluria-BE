<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php';
require_once __DIR__ . '/../../helpers/invoice_void.php';

function getAllWarehouseTransactions($conn, $company_id, $params) {
    // BE-TRX-28: paging seragam lewat resolveListPaging (maks 15 per halaman; limit=all dibatasi LIST_ALL_MAX_ROWS).
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    $where = "wt.company_id = '$company_id' AND wt.deleted_at IS NULL";
    if (isset($params['transaction_type']) && in_array($params['transaction_type'], WAREHOUSE_TRANSACTION_TYPES, true)) {
        $transaction_type = mysqli_real_escape_string($conn, $params['transaction_type']);
        $where .= " AND wt.transaction_type = '$transaction_type'";
    }
    if (isset($params['customer_id']) && trim($params['customer_id']) !== '') {
        $customer_id = mysqli_real_escape_string($conn, $params['customer_id']);
        $where .= " AND wt.customer_id = '$customer_id'";
    }

    $from = APP_SCHEMA . ".warehouse_transaction wt
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wt.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wt.updated_by";

    $result       = mysqli_query($conn, "SELECT wt.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY wt.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".warehouse_transaction wt WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Warehouse transactions found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Warehouse transactions found', [
            'data'       => [],
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    }
}

// Input manual dipost lewat createWarehouseStockMovement(), jalur yang sama dengan Purchase Receive
// dan Sales Delivery (BE-TRX-09). Aturan item (arah qty, transfer seimbang, produk cocok, lot ada)
// dicek di helper. Di sini hanya ditambah aturan khusus input manual: adjustment butuh izin dan
// alasan, dan stock_out hanya boleh dari lot yang sudah lolos QC.
function createWarehouseTransaction($conn, $input, $username, $company_id, $app_role_id) {
    $required = ['transaction_date', 'transaction_type', 'items'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!in_array($input['transaction_type'], WAREHOUSE_TRANSACTION_TYPES, true)) {
        jsonResponse(400, 'transaction_type must be one of ' . implode(', ', WAREHOUSE_TRANSACTION_TYPES));
        return;
    }

    if (!is_array($input['items']) || count($input['items']) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }

    foreach ($input['items'] as $item) {
        $item_required = ['warehouse_lot_id', 'product_id', 'quantity'];
        foreach ($item_required as $field) {
            if (!isset($item[$field]) || (is_string($item[$field]) && trim($item[$field]) === '')) {
                jsonResponse(400, "items.$field is required");
                return;
            }
        }
    }

    $transaction_type = $input['transaction_type'];
    $notes            = isset($input['notes']) && trim($input['notes']) !== '' ? $input['notes'] : null;

    if ($transaction_type === 'adjustment') {
        if (!userHasPermission($conn, $app_role_id, 'warehouse.stock.adjust')) {
            jsonResponse(403, 'You do not have permission to post stock adjustments');
            return;
        }
        if ($notes === null) {
            jsonResponse(400, 'notes (alasan koreksi) is required for an adjustment');
            return;
        }
    }

    $customer_id = null;
    if (isset($input['customer_id']) && trim($input['customer_id']) !== '') {
        $customer_id_escaped = mysqli_real_escape_string($conn, $input['customer_id']);
        $customer_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE id = '$customer_id_escaped' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($customer_check) === 0) {
            jsonResponse(404, 'Customer not found');
            return;
        }
        $customer_id = $customer_id_escaped;
    }

    $items = [];
    foreach ($input['items'] as $item) {
        $items[] = [
            'warehouse_lot_id'  => $item['warehouse_lot_id'],
            'product_id'        => $item['product_id'],
            'quantity'          => $item['quantity'],
            'uom_id'            => $item['uom_id'] ?? null,
            'conversion_factor' => $item['conversion_factor'] ?? null,
            'expired_at'        => $item['expired_at'] ?? null,
            'notes'             => $item['notes'] ?? null,
        ];
    }

    txBegin($conn);
    try {
        if ($transaction_type === 'stock_out') {
            assertWarehouseLotsQcPassed($conn, $company_id, $items);
        }

        $warehouse_transaction_id = createWarehouseStockMovement($conn, $company_id, $username, $input['transaction_date'], $transaction_type,
            $items, null, null, $notes, $customer_id);

        insertAuditLog($conn, $company_id, 'warehouse_transaction', $warehouse_transaction_id, 'created', $username, $notes);
        txCommit($conn);
    } catch (WarehouseStockException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        error_log('Warehouse transaction create failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to create warehouse transaction', safeErrorResponse($e));
        return;
    }

    jsonResponse(201, 'Warehouse transaction created successfully', ['warehouse_transaction_id' => $warehouse_transaction_id]);
}

function getDetailWarehouseTransaction($conn, $warehouse_transaction_id, $company_id) {
    $warehouse_transaction_id = mysqli_real_escape_string($conn, $warehouse_transaction_id);

    $from   = APP_SCHEMA . ".warehouse_transaction wt
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wt.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wt.updated_by";
    $result = mysqli_query($conn, "SELECT wt.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE wt.id = '$warehouse_transaction_id' AND wt.company_id = '$company_id' AND wt.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Warehouse transaction not found');
        return;
    }

    $warehouse_transaction = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".warehouse_transaction_item wti
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wti.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wti.updated_by";
    $items_result = mysqli_query($conn, "SELECT wti.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE wti.warehouse_transaction_id = '$warehouse_transaction_id' AND wti.deleted_at IS NULL ORDER BY wti.created_at ASC");
    $warehouse_transaction['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Warehouse transaction found', $warehouse_transaction);
}

// Transaksi stok bersifat immutable (BE-TRX-09). Yang boleh diubah hanya catatan dan tag pelanggan,
// karena keduanya tidak mengubah saldo. Tanggal dan jenis tidak bisa diubah: koreksi dilakukan
// dengan membatalkan transaksi (DELETE, menghasilkan pembalikan) lalu membuat transaksi baru.
function updateWarehouseTransaction($conn, $warehouse_transaction_id, $input, $username, $company_id) {
    $current = dbOne($conn, "SELECT transaction_date, transaction_type FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$warehouse_transaction_id, $company_id]);
    if (!$current) {
        jsonResponse(404, 'Warehouse transaction not found');
        return;
    }

    if (isset($input['transaction_type']) && (string)$input['transaction_type'] !== (string)$current['transaction_type']) {
        jsonResponse(400, 'transaction_type cannot be changed. Cancel this transaction (DELETE) and create a new one.');
        return;
    }
    if (isset($input['transaction_date']) && substr((string)$input['transaction_date'], 0, 10) !== substr((string)$current['transaction_date'], 0, 10)) {
        jsonResponse(400, 'transaction_date cannot be changed. Cancel this transaction (DELETE) and create a new one.');
        return;
    }

    $warehouse_transaction_id_sql = mysqli_real_escape_string($conn, $warehouse_transaction_id);
    $updates = [];

    if (isset($input['customer_id'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['customer_id']));
        $updates[] = "customer_id = " . ($val === '' ? 'NULL' : "'$val'");
    }

    if (isset($input['notes'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['notes']));
        $updates[] = "notes = " . ($val === '' ? 'NULL' : "'$val'");
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_transaction SET " . implode(', ', $updates) . " WHERE id = '$warehouse_transaction_id_sql' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'warehouse_transaction', $warehouse_transaction_id, 'updated', $username);
    jsonResponse(200, 'Warehouse transaction updated successfully');
}

// Membatalkan transaksi dengan pembalikan, bukan menghapus baris (BE-TRX-09). Lihat reverseWarehouseTransaction().
function deleteWarehouseTransaction($conn, $warehouse_transaction_id, $username, $company_id) {
    txBegin($conn);
    try {
        $reversal_id = reverseWarehouseTransaction($conn, $company_id, $username, $warehouse_transaction_id);
        // Jurnal manual (model persediaan) dibalik juga, supaya nilai stok di buku ikut dibatalkan.
        reverseJournalForDocument($conn, $company_id, 'warehouse_transaction', $warehouse_transaction_id, $username);
        insertAuditLog($conn, $company_id, 'warehouse_transaction', $warehouse_transaction_id, 'reversed', $username, "reversal: $reversal_id");
        txCommit($conn);
    } catch (WarehouseStockException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        error_log('Warehouse transaction reversal failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to cancel warehouse transaction', safeErrorResponse($e));
        return;
    }

    jsonResponse(200, 'Warehouse transaction cancelled with a reversal', ['reversal_transaction_id' => $reversal_id]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = currentActorId($authUser);
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'warehouse_transaction', $method);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$warehouse_transaction_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($warehouse_transaction_id) {
        switch ($method) {
            case 'GET':
                getDetailWarehouseTransaction($conn, $warehouse_transaction_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateWarehouseTransaction($conn, $warehouse_transaction_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteWarehouseTransaction($conn, $warehouse_transaction_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllWarehouseTransactions($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createWarehouseTransaction($conn, $input, $username, $company_id, $app_role_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
