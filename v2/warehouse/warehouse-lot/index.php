<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php';

function getAllWarehouseLots($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    // FE-PAGE-04: all=1 mengembalikan SEMUA lot satu produk tanpa paginasi, urut FIFO (lot_date, created_at).
    // Dipakai alokasi stok dan penomoran "LOT n", karena posisi FIFO harus sama di setiap halaman.
    $all_for_product = isset($params['all']) && (string)$params['all'] === '1';
    if ($all_for_product && (!isset($params['product_id']) || trim($params['product_id']) === '')) {
        jsonResponse(400, 'product_id is required when all=1');
        return;
    }

    $where = "wl.company_id = '$company_id' AND wl.deleted_at IS NULL";
    if (isset($params['product_id']) && trim($params['product_id']) !== '') {
        $product_id = mysqli_real_escape_string($conn, $params['product_id']);
        $where .= " AND wl.product_id = '$product_id'";
    }
    if (isset($params['location_id']) && trim($params['location_id']) !== '') {
        $location_id = mysqli_real_escape_string($conn, $params['location_id']);
        $where .= " AND wl.location_id = '$location_id'";
    }
    if (isset($params['qc_status']) && in_array($params['qc_status'], ['pending', 'passed', 'hold', 'rejected'], true)) {
        $where .= " AND wl.qc_status = '" . $params['qc_status'] . "'";
    }
    if (isset($params['source_module']) && trim($params['source_module']) !== '') {
        $where .= " AND wl.source_module = '" . mysqli_real_escape_string($conn, $params['source_module']) . "'";
    }
    if (isset($params['source_document_id']) && trim($params['source_document_id']) !== '') {
        $where .= " AND wl.source_document_id = '" . mysqli_real_escape_string($conn, $params['source_document_id']) . "'";
    }
    // FE-43 / BE-103: expiring=1 -> lot bersaldo yang kedaluwarsa dalam 30 hari atau sudah lewat
    // (aturan yang sama dengan expiringItems di warehouse-summary).
    if (isset($params['expiring']) && (string)$params['expiring'] === '1') {
        $where .= " AND wl.end_balance > 0 AND wl.expired_at IS NOT NULL AND wl.expired_at <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)";
    }

    // FE-43: nama produk ikut di respons lot, supaya widget tidak perlu satu request per produk.
    $from = APP_SCHEMA . ".warehouse_lot wl
            LEFT JOIN " . APP_SCHEMA . ".product p ON p.id = wl.product_id AND p.company_id = wl.company_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wl.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wl.updated_by";

    $order_sql = $all_for_product ? 'wl.lot_date ASC, wl.created_at ASC' : 'wl.created_at DESC';
    $limit_sql = $all_for_product ? '' : "LIMIT $limit OFFSET $offset";
    $result       = mysqli_query($conn, "SELECT wl.*,
            p.product_name AS product_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY $order_sql $limit_sql");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".warehouse_lot wl WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;
    if ($all_for_product) {
        $page  = 1;
        $limit = max(1, $total);
    }

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Warehouse lots found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Warehouse lots found', [
            'data'       => [],
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    }
}

// Saldo lot hanya berubah lewat transaksi stok (BE-TRX-09). Lot baru selalu dibuka dengan saldo 0,
// dan saldo awal dicatat sebagai transaksi adjustment yang berjejak. Input saldo yang bukan 0 ditolak.
function warehouseLotBalanceProvided($input, string $field): bool {
    return isset($input[$field]) && $input[$field] !== '' && bccomp(sqlDecimal($input[$field], $field), '0', QTY_SCALE) !== 0;
}

function createWarehouseLot($conn, $input, $username, $company_id) {
    $required = ['product_id', 'lot_date'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (warehouseLotBalanceProvided($input, 'beginning_balance') || warehouseLotBalanceProvided($input, 'end_balance')) {
        jsonResponse(400, 'Lot balance cannot be set directly. Record the opening stock as an adjustment transaction.');
        return;
    }

    // BE-TRX-15: produk harus milik company ini.
    if (!isTenantRefValid($conn, 'product', $input['product_id'], $company_id)) {
        jsonResponse(404, 'Product not found');
        return;
    }
    $product_id        = mysqli_real_escape_string($conn, $input['product_id']);
    $lot_date          = mysqli_real_escape_string($conn, $input['lot_date']);
    $beginning_balance = '0';
    $end_balance       = '0';

    $product_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE id = '$product_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($product_check) === 0) {
        jsonResponse(404, 'Product not found');
        return;
    }

    $location_id_sql = 'NULL';
    if (isset($input['location_id']) && trim($input['location_id']) !== '') {
        $location_id = mysqli_real_escape_string($conn, $input['location_id']);
        $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$location_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($location_check) === 0) {
            jsonResponse(404, 'Warehouse location not found');
            return;
        }
        $location_id_sql = "'$location_id'";
    }

    $warehouse_lot_id = generateUUID();
    $now              = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_lot
            (id, company_id, location_id, product_id, lot_date, beginning_balance, end_balance, created_by, created_at)
            VALUES ('$warehouse_lot_id', '$company_id', $location_id_sql, '$product_id', '$lot_date', $beginning_balance, $end_balance, '$username', '$now')";

    mysqli_query($conn, $sql);
    insertAuditLog($conn, $company_id, 'warehouse_lot', $warehouse_lot_id, 'created', $username);
    jsonResponse(201, 'Warehouse lot created successfully', ['warehouse_lot_id' => $warehouse_lot_id]);
}

function getDetailWarehouseLot($conn, $warehouse_lot_id, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $from   = APP_SCHEMA . ".warehouse_lot wl
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wl.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wl.updated_by";
    $result = mysqli_query($conn, "SELECT wl.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE wl.id = '$warehouse_lot_id' AND wl.company_id = '$company_id' AND wl.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }

    jsonResponse(200, 'Warehouse lot found', mysqli_fetch_assoc($result));
}

function updateWarehouseLot($conn, $warehouse_lot_id, $input, $username, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT beginning_balance, end_balance, location_id, lot_date FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $current = $check ? mysqli_fetch_assoc($check) : null;
    if (!$current) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }

    // R2-BE-98: lokasi dan tanggal lot tidak boleh diubah selama masih ada saldo. Perpindahan stok lewat transfer,
    // supaya tercatat dan urutan FIFO tidak bisa diatur dari sini.
    $location_changed = isset($input['location_id']) && trim((string)$input['location_id']) !== (string)($current['location_id'] ?? '');
    $lot_date_changed = isset($input['lot_date']) && substr((string)$input['lot_date'], 0, 10) !== substr((string)$current['lot_date'], 0, 10);
    if (($location_changed || $lot_date_changed) && bccomp((string)$current['end_balance'], '0', QTY_SCALE) !== 0) {
        jsonResponse(409, 'Lokasi dan tanggal lot hanya bisa diubah saat saldo nol. Pindahkan stok lewat transfer');
        return;
    }

    // Saldo tidak bisa diedit langsung (BE-TRX-09). Nilai yang sama dengan saldo sekarang diabaikan
    // supaya form yang mengirim seluruh objek tidak gagal.
    foreach (['beginning_balance', 'end_balance'] as $balance_field) {
        if (isset($input[$balance_field]) && $input[$balance_field] !== ''
            && bccomp(sqlDecimal($input[$balance_field], $balance_field), (string)$current[$balance_field], QTY_SCALE) !== 0) {
            jsonResponse(400, "$balance_field cannot be changed directly. Use a stock transaction (adjustment) instead.");
            return;
        }
    }

    $updates = [];

    // BE-TRX-15: lokasi baru harus milik company ini.
    if (isset($input['location_id']) && !isTenantRefValid($conn, 'warehouse_location', $input['location_id'], $company_id)) {
        jsonResponse(404, 'Warehouse location not found');
        return;
    }
    if (isset($input['location_id'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['location_id']));
        $updates[] = "location_id = " . ($val === '' ? 'NULL' : "'$val'");
    }

    if (isset($input['lot_date'])) {
        $updates[] = "lot_date = '" . mysqli_real_escape_string($conn, $input['lot_date']) . "'";
    }
    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    // BE-TRX-20: perubahan lokasi/tanggal lot dicatat before/after di audit log.
    $audit_fields = ['location_id', 'lot_date'];
    $before       = readAuditFields($conn, 'warehouse_lot', $warehouse_lot_id, $company_id, $audit_fields);

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET " . implode(', ', $updates) . " WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'");
    $after = readAuditFields($conn, 'warehouse_lot', $warehouse_lot_id, $company_id, $audit_fields);
    insertAuditLog($conn, $company_id, 'warehouse_lot', $warehouse_lot_id, 'updated', $username, null, auditFieldDiff($before, $after));
    jsonResponse(200, 'Warehouse lot updated successfully');
}

function deleteWarehouseLot($conn, $warehouse_lot_id, $username, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT end_balance FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $lot   = $check ? mysqli_fetch_assoc($check) : null;
    if (!$lot) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }
    // Lot yang masih bersaldo, atau yang sudah punya histori transaksi, tidak boleh dihapus:
    // laporan stok menghitung saldo mundur dari lot aktif (BE-TRX-09).
    if (bccomp((string)$lot['end_balance'], '0', QTY_SCALE) !== 0) {
        jsonResponse(409, 'Warehouse lot still has stock and cannot be deleted');
        return;
    }
    $used = dbOne($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_transaction_item WHERE warehouse_lot_id = ? AND deleted_at IS NULL LIMIT 1", [$warehouse_lot_id]);
    if ($used) {
        jsonResponse(409, 'Warehouse lot has transaction history and cannot be deleted');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'warehouse_lot', $warehouse_lot_id, 'deleted', $username);
    jsonResponse(200, 'Warehouse lot deleted successfully');
}

// Releases a lot held for QC (qc_status 'pending'/'hold') so FIFO stock-out
// can draw from it again — the other half of P0-3's "QC hold" claim.
function releaseWarehouseLotQc($conn, $warehouse_lot_id, $username, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT qc_status, product_id, location_id FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }
    $lot = mysqli_fetch_assoc($check);
    if ($lot['qc_status'] === 'passed') {
        jsonResponse(400, 'Warehouse lot is not on QC hold');
        return;
    }
    // K1/BE-103: lot yang sudah ditolak QC tidak bisa dilepas lagi. Sisa stoknya dikoreksi lewat penyesuaian.
    if ($lot['qc_status'] === 'rejected') {
        jsonResponse(409, 'Warehouse lot was rejected by QC and cannot be released. Write off the stock with an adjustment');
        return;
    }

    $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET qc_status = 'passed', updated_by = '$username', updated_at = '$now' WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'warehouse_lot', $warehouse_lot_id, 'qc_released', $username);
    // R2-BE-102: stok yang baru tersedia ikut dihitung untuk peringatan titik pemesanan ulang.
    if (!empty($lot['location_id'])) {
        checkReorderPointAndNotify($conn, $company_id, $lot['product_id'], $lot['location_id'], $username);
    }
    jsonResponse(200, 'Warehouse lot QC released successfully');
}

// BE-103 (sisa): tolak QC. Lot yang hold/pending/lulus pindah ke 'rejected' dengan alasan wajib.
// Lot ditolak tidak bisa dikeluarkan lewat stok keluar, penjualan (FIFO), atau transfer. Sisa saldonya
// hanya bisa dikoreksi lewat penyesuaian (adjustment) yang beralasan.
function rejectWarehouseLotQc($conn, $warehouse_lot_id, $input, $username, $company_id) {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        jsonResponse(400, 'reason is required to reject QC');
        return;
    }
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT qc_status FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }
    $lot = mysqli_fetch_assoc($check);
    if ($lot['qc_status'] === 'rejected') {
        jsonResponse(409, 'Warehouse lot is already rejected');
        return;
    }

    $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET qc_status = 'rejected', updated_by = '$username', updated_at = '$now' WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'warehouse_lot', $warehouse_lot_id, 'qc_rejected', $username, $reason,
        auditFieldDiff(['qc_status' => $lot['qc_status']], ['qc_status' => 'rejected']));
    jsonResponse(200, 'Warehouse lot QC rejected successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'warehouse_lot', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'warehouse_lot', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$warehouse_lot_id = !empty(route_action()) ? route_action() : null;
$sub_action        = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($warehouse_lot_id && $sub_action === 'release-qc') {
        if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
        if (!userHasPermission($conn, $app_role_id, 'warehouse.qc.release')) {
            jsonResponse(403, 'You do not have permission to release QC hold');
        }
        releaseWarehouseLotQc($conn, $warehouse_lot_id, $username, $company_id);

    } elseif ($warehouse_lot_id && $sub_action === 'reject-qc') {
        if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
        if (!userHasPermission($conn, $app_role_id, 'warehouse.qc.release')) {
            jsonResponse(403, 'You do not have permission to change QC status');
        }
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        rejectWarehouseLotQc($conn, $warehouse_lot_id, $input, $username, $company_id);

    } elseif ($warehouse_lot_id) {
        switch ($method) {
            case 'GET':
                getDetailWarehouseLot($conn, $warehouse_lot_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateWarehouseLot($conn, $warehouse_lot_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteWarehouseLot($conn, $warehouse_lot_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllWarehouseLots($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createWarehouseLot($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
