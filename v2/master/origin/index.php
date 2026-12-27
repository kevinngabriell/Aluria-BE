<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllOrigins($conn, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "o.deleted_at IS NULL";
    if ($search) {
        $where .= " AND o.origin_name LIKE '%$search%'";
    }
    if (isset($params['region_id']) && trim($params['region_id']) !== '') {
        $region_id = mysqli_real_escape_string($conn, $params['region_id']);
        $where .= " AND o.region_id = '$region_id'";
    }

    $from = APP_SCHEMA . ".origin o
            LEFT JOIN " . APP_SCHEMA . ".region r ON r.id = o.region_id";

    $result       = mysqli_query($conn, "SELECT o.*, r.region_name,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE $where ORDER BY o.origin_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".origin o WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($data as &$origin) {
            $origin['is_free_trade'] = (bool)(int)$origin['is_free_trade'];
            $origin['is_domestic']   = (bool)(int)$origin['is_domestic'];
            unset($origin['region_id']);
        }
    } else {
        $data = [];
    }

    jsonResponse(200, 'Origins found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'truncated'   => listTruncated($paging, $total),
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function createOrigin($conn, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'origin', $input);
    $required = ['origin_name', 'region_id'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $origin_name   = trim(mysqli_real_escape_string($conn, $input['origin_name']));
    $region_id     = mysqli_real_escape_string($conn, $input['region_id']);
    $is_free_trade = !empty($input['is_free_trade']) ? 1 : 0;
    $is_domestic   = !empty($input['is_domestic']) ? 1 : 0;

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".region WHERE id = '$region_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Region not found');
        return;
    }

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".origin WHERE origin_name = '$origin_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Origin already exists');
        return;
    }

    $origin_id = generateUUID();
    $now       = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".origin (id, origin_name, region_id, is_free_trade, is_domestic, created_by, created_at)
            VALUES ('$origin_id', '$origin_name', '$region_id', $is_free_trade, $is_domestic, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Origin created successfully', ['origin_id' => $origin_id]);
}

function getDetailOrigin($conn, $origin_id) {
    $origin_id = mysqli_real_escape_string($conn, $origin_id);

    $from   = APP_SCHEMA . ".origin o
            LEFT JOIN " . APP_SCHEMA . ".region r ON r.id = o.region_id";
    $result = mysqli_query($conn, "SELECT o.*, r.region_name,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE o.id = '$origin_id' AND o.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Origin not found');
        return;
    }

    $origin = mysqli_fetch_assoc($result);
    $origin['is_free_trade'] = (bool)(int)$origin['is_free_trade'];
    $origin['is_domestic']   = (bool)(int)$origin['is_domestic'];
    // region_id stays in the detail response (the list omits it) so an edit form
    // can preselect the region without a second lookup.

    jsonResponse(200, 'Origin found', $origin);
}

function updateOrigin($conn, $origin_id, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'origin', $input);
    $origin_id = mysqli_real_escape_string($conn, $origin_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".origin WHERE id = '$origin_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Origin not found');
        return;
    }

    $updates = [];

    if (isset($input['origin_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['origin_name']));
        if ($val === '') { jsonResponse(400, 'origin_name cannot be empty'); return; }
        $updates[] = "origin_name = '$val'";
    }

    if (isset($input['region_id'])) {
        $region_id = mysqli_real_escape_string($conn, $input['region_id']);
        $region_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".region WHERE id = '$region_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($region_check) === 0) {
            jsonResponse(404, 'Region not found');
            return;
        }
        $updates[] = "region_id = '$region_id'";
    }

    if (isset($input['is_free_trade'])) {
        $is_free_trade = !empty($input['is_free_trade']) ? 1 : 0;
        $updates[] = "is_free_trade = $is_free_trade";
    }

    if (isset($input['is_domestic'])) {
        $is_domestic = !empty($input['is_domestic']) ? 1 : 0;
        $updates[] = "is_domestic = $is_domestic";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".origin SET " . implode(', ', $updates) . " WHERE id = '$origin_id'");
    jsonResponse(200, 'Origin updated successfully');
}

function deleteOrigin($conn, $origin_id, $username) {
    $origin_id = mysqli_real_escape_string($conn, $origin_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".origin WHERE id = '$origin_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Origin not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".origin SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$origin_id'");
    jsonResponse(200, 'Origin deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.origin.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$origin_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($origin_id) {
        switch ($method) {
            case 'GET':
                getDetailOrigin($conn, $origin_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateOrigin($conn, $origin_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteOrigin($conn, $origin_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllOrigins($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createOrigin($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
