<?php
// BE-TRX-21: Retur penjualan. Logika di helpers/document_return.php (kind = sales).
//   GET    /sales-return              daftar
//   POST   /sales-return              buat draft (sales_return.create)
//   GET    /sales-return/{id}         detail
//   DELETE /sales-return/{id}         hapus draft (sales_return.delete)
//   PATCH  /sales-return/{id}/approve approve: stok masuk, saldo AR, jurnal (sales_return.approve)

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/document_return.php';

// R2-BE-112: fungsi approve untuk tautan approval (notification/approvals.php). Router di bawah
// tidak boleh jalan dalam mode itu.
function approveSalesReturnFromLink($conn, $return_id, $input, $username, $company_id) {
    approveReturnDocument($conn, 'sales', $return_id, $company_id, $username);
}

if (aluriaInternalCallActive()) {
    return;
}

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$return_id  = !empty(route_action()) ? route_action() : null;
$sub_action = route_param(4);

try {
    $conn     = getConn();
    $username = (string)currentActorId($authUser);
    $company_id = mysqli_real_escape_string($conn, $company_id);
    requireModuleView($conn, $app_role_id, 'sales_return', $method); // R2-BE-24

    if ($return_id && $sub_action === 'approve') {
        if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); exit; }
        if (!userHasPermission($conn, $app_role_id, 'sales_return.approve')) {
            jsonResponse(403, 'You do not have permission to approve sales returns');
            exit;
        }
        approveReturnDocument($conn, 'sales', $return_id, $company_id, $username);
    } elseif ($return_id) {
        if ($method === 'GET') {
            getReturnDocument($conn, 'sales', $return_id, $company_id);
        } elseif ($method === 'DELETE') {
            requireModuleWrite($conn, $app_role_id, 'sales_return', 'DELETE');
            deleteDraftReturn($conn, 'sales', $return_id, $company_id, $username);
        } else {
            methodNotAllowed(['GET', 'DELETE']);
        }
    } else {
        if ($method === 'GET') {
            listReturnDocuments($conn, 'sales', $company_id, $_GET);
        } elseif ($method === 'POST') {
            requireModuleWrite($conn, $app_role_id, 'sales_return', 'POST');
            createReturnDocument($conn, 'sales', input(), $username, $company_id);
        } else {
            methodNotAllowed(['GET', 'POST']);
        }
    }
} catch (Exception $e) {
    handleModuleException($e);
}
