<?php
// BE-103 (sisa): approval transfer gudang.
//   GET  /transfer-request                  -> daftar permintaan (?status=pending|approved|rejected)
//   GET  /transfer-request/{id}             -> detail beserta item
//   POST /transfer-request/{id}/approve     -> body {note?}: transfer dijalankan, saldo lot berubah
//   POST /transfer-request/{id}/reject      -> body {reason}: saldo tidak berubah
// Permintaan dibuat lewat POST /warehouse-transaction saat warehouse_company_setting.transfer_approval_enabled = 1.

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/warehouse_transfer_request.php';
require_once __DIR__ . '/../../helpers/error_handler.php';

const TRANSFER_REQUEST_STATUSES = ['pending', 'approved', 'rejected'];

function getTransferRequests($conn, $company_id, array $params) {
    $where = "company_id = ? AND deleted_at IS NULL";
    $args  = [$company_id];
    if (isset($params['status']) && in_array($params['status'], TRANSFER_REQUEST_STATUSES, true)) {
        $where .= " AND status = ?";
        $args[] = $params['status'];
    }
    $rows = dbAll($conn, "SELECT id, transaction_date, notes, status, warehouse_transaction_id, decision_note,
            requested_by, requested_at, decided_by, decided_at
        FROM " . APP_SCHEMA . ".warehouse_transfer_request WHERE $where ORDER BY requested_at DESC LIMIT 200", $args);
    jsonResponse(200, 'Transfer requests found', ['data' => $rows]);
}

function getTransferRequestDetail($conn, $company_id, string $request_id) {
    $row = dbOne($conn, "SELECT * FROM " . APP_SCHEMA . ".warehouse_transfer_request
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$request_id, $company_id]);
    if (!$row) {
        jsonResponse(404, 'Transfer request not found');
        return;
    }
    $row['items'] = json_decode((string)$row['items_json'], true) ?? [];
    unset($row['items_json']);
    jsonResponse(200, 'Transfer request found', $row);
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
    $request_id = route_action();
    $sub_action = route_param(4);

    if ($request_id === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); exit; }
        requireModuleView($conn, $app_role_id, 'warehouse_transaction', $method);
        getTransferRequests($conn, $company_id, $_GET);
        exit;
    }

    if ($sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); exit; }
        requireModuleView($conn, $app_role_id, 'warehouse_transaction', $method);
        getTransferRequestDetail($conn, $company_id, $request_id);
        exit;
    }

    if (!in_array($sub_action, ['approve', 'reject'], true)) {
        jsonResponse(404, 'Not found');
        exit;
    }
    if ($method !== 'POST') { methodNotAllowed(['POST']); exit; }
    // Menyetujui transfer mengubah saldo lot: pakai hak penyesuaian stok (gudang dan owner).
    if (!userHasPermission($conn, $app_role_id, 'warehouse.stock.adjust')) {
        jsonResponse(403, 'You do not have permission to decide warehouse transfers');
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    txBegin($conn);
    try {
        if ($sub_action === 'approve') {
            $note = trim((string)($input['note'] ?? '')) ?: null;
            $warehouse_transaction_id = approveWarehouseTransferRequest($conn, $company_id, $username, $request_id, $note);
            txCommit($conn);
            jsonResponse(200, 'Transfer approved', ['warehouse_transaction_id' => $warehouse_transaction_id]);
        } else {
            $reason = trim((string)($input['reason'] ?? ''));
            if ($reason === '') {
                txRollback($conn);
                jsonResponse(400, 'reason is required to reject a transfer');
                exit;
            }
            rejectWarehouseTransferRequest($conn, $company_id, $username, $request_id, $reason);
            txCommit($conn);
            jsonResponse(200, 'Transfer rejected');
        }
    } catch (BusinessRuleException | WarehouseStockException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
} catch (Exception $e) {
    handleModuleException($e);
}
