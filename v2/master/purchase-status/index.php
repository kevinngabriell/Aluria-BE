<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllPurchaseStatuses($conn, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "ps.deleted_at IS NULL";
    if ($search) {
        $where .= " AND ps.status_name LIKE '%$search%'";
    }

    $from = APP_SCHEMA . ".purchase_status ps
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ps.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ps.updated_by";

    $result       = mysqli_query($conn, "SELECT ps.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY ps.status_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_status ps WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Purchase statuses found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function createPurchaseStatus($conn, $input, $username) {
    $required = ['status_name'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $status_name = trim(mysqli_real_escape_string($conn, $input['status_name']));

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_status WHERE status_name = '$status_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Purchase status already exists');
        return;
    }

    $purchase_status_id = generateUUID();
    $now                 = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_status (id, status_name, created_by, created_at)
            VALUES ('$purchase_status_id', '$status_name', '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Purchase status created successfully', ['purchase_status_id' => $purchase_status_id]);
}

function getDetailPurchaseStatus($conn, $purchase_status_id) {
    $purchase_status_id = mysqli_real_escape_string($conn, $purchase_status_id);

    $from   = APP_SCHEMA . ".purchase_status ps
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ps.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ps.updated_by";
    $result = mysqli_query($conn, "SELECT ps.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE ps.id = '$purchase_status_id' AND ps.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase status not found');
        return;
    }

    jsonResponse(200, 'Purchase status found', mysqli_fetch_assoc($result));
}

function updatePurchaseStatus($conn, $purchase_status_id, $input, $username) {
    $purchase_status_id = mysqli_real_escape_string($conn, $purchase_status_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_status WHERE id = '$purchase_status_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase status not found');
        return;
    }

    $updates = [];

    if (isset($input['status_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['status_name']));
        if ($val === '') { jsonResponse(400, 'status_name cannot be empty'); return; }
        $updates[] = "status_name = '$val'";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_status SET " . implode(', ', $updates) . " WHERE id = '$purchase_status_id'");
    jsonResponse(200, 'Purchase status updated successfully');
}

function deletePurchaseStatus($conn, $purchase_status_id, $username) {
    $purchase_status_id = mysqli_real_escape_string($conn, $purchase_status_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_status WHERE id = '$purchase_status_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase status not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_status SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$purchase_status_id'");
    jsonResponse(200, 'Purchase status deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.purchase_status.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$purchase_status_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($purchase_status_id) {
        switch ($method) {
            case 'GET':
                getDetailPurchaseStatus($conn, $purchase_status_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePurchaseStatus($conn, $purchase_status_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deletePurchaseStatus($conn, $purchase_status_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllPurchaseStatuses($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPurchaseStatus($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
