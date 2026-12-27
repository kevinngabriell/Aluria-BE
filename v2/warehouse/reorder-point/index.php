<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';

function getAllReorderPoints($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    $where = "rp.company_id = '$company_id' AND rp.deleted_at IS NULL";
    if (isset($params['product_id']) && trim($params['product_id']) !== '') {
        $product_id = mysqli_real_escape_string($conn, $params['product_id']);
        $where .= " AND rp.product_id = '$product_id'";
    }
    if (isset($params['location_id']) && trim($params['location_id']) !== '') {
        $location_id = mysqli_real_escape_string($conn, $params['location_id']);
        $where .= " AND rp.location_id = '$location_id'";
    }

    // FE-68: nama produk dan lokasi ikut di baris, supaya FE tidak mengambil satu per satu per id.
    $from = APP_SCHEMA . ".reorder_point rp
            LEFT JOIN " . APP_SCHEMA . ".product p ON p.id = rp.product_id AND p.company_id = rp.company_id
            LEFT JOIN " . APP_SCHEMA . ".warehouse_location wl ON wl.id = rp.location_id AND wl.company_id = rp.company_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = rp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = rp.updated_by";

    $result       = mysqli_query($conn, "SELECT rp.*, p.product_name, wl.location_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY rp.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".reorder_point rp WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Reorder points found', [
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
        jsonResponse(200, 'Reorder points found', [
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

function createReorderPoint($conn, $input, $username, $company_id) {
    $required = ['product_id', 'location_id', 'min_stock'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $product_id  = mysqli_real_escape_string($conn, $input['product_id']);
    $location_id = mysqli_real_escape_string($conn, $input['location_id']);
    $min_stock   = sqlDecimal($input['min_stock'], 'min_stock');
    // R2-BE-102: batas minimum tidak boleh negatif.
    if (bccomp($min_stock, '0', 3) < 0) {
        jsonResponse(400, 'min_stock tidak boleh negatif');
        return;
    }

    $product_check =mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE id = '$product_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($product_check) === 0) {
        jsonResponse(404, 'Product not found');
        return;
    }

    $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$location_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($location_check) === 0) {
        jsonResponse(404, 'Warehouse location not found');
        return;
    }

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".reorder_point WHERE company_id = '$company_id' AND product_id = '$product_id' AND location_id = '$location_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Reorder point already exists for this product and location');
        return;
    }

    $reorder_point_id = generateUUID();
    $now              = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".reorder_point
            (id, company_id, product_id, location_id, min_stock, created_by, created_at)
            VALUES ('$reorder_point_id', '$company_id', '$product_id', '$location_id', $min_stock, '$username', '$now')";

    mysqli_query($conn, $sql);
    insertAuditLog($conn, $company_id, 'reorder_point', $reorder_point_id, 'created', $username, null, json_encode(['min_stock' => $min_stock]));
    jsonResponse(201, 'Reorder point created successfully', ['reorder_point_id' => $reorder_point_id]);
}

function getDetailReorderPoint($conn, $reorder_point_id, $company_id) {
    $reorder_point_id = mysqli_real_escape_string($conn, $reorder_point_id);

    $from   = APP_SCHEMA . ".reorder_point rp
            LEFT JOIN " . APP_SCHEMA . ".product p ON p.id = rp.product_id AND p.company_id = rp.company_id
            LEFT JOIN " . APP_SCHEMA . ".warehouse_location wl ON wl.id = rp.location_id AND wl.company_id = rp.company_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = rp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = rp.updated_by";
    $result = mysqli_query($conn, "SELECT rp.*, p.product_name, wl.location_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE rp.id = '$reorder_point_id' AND rp.company_id = '$company_id' AND rp.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Reorder point not found');
        return;
    }

    jsonResponse(200, 'Reorder point found', mysqli_fetch_assoc($result));
}

function updateReorderPoint($conn, $reorder_point_id, $input, $username, $company_id) {
    $reorder_point_id = mysqli_real_escape_string($conn, $reorder_point_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".reorder_point WHERE id = '$reorder_point_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Reorder point not found');
        return;
    }

    $updates = [];

    if (isset($input['min_stock']) && $input['min_stock'] !== '') {
        $val = sqlDecimal($input['min_stock'], 'min_stock');
        if (bccomp($val, '0', 3) < 0) {
            jsonResponse(400, 'min_stock tidak boleh negatif');
            return;
        }
        $updates[] = "min_stock = $val";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".reorder_point SET " . implode(', ', $updates) . " WHERE id = '$reorder_point_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'reorder_point', $reorder_point_id, 'updated', $username, null, json_encode(['min_stock' => $input['min_stock'] ?? null]));
    jsonResponse(200, 'Reorder point updated successfully');
}

function deleteReorderPoint($conn, $reorder_point_id, $username, $company_id) {
    $reorder_point_id = mysqli_real_escape_string($conn, $reorder_point_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".reorder_point WHERE id = '$reorder_point_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Reorder point not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".reorder_point SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$reorder_point_id' AND company_id = '$company_id'");
    jsonResponse(200, 'Reorder point deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = currentActorId($authUser);
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'reorder_point', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'reorder_point', $method); // R2-BE-24

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$reorder_point_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($reorder_point_id) {
        switch ($method) {
            case 'GET':
                getDetailReorderPoint($conn, $reorder_point_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateReorderPoint($conn, $reorder_point_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteReorderPoint($conn, $reorder_point_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllReorderPoints($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createReorderPoint($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
