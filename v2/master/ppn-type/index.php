<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/sql_numeric.php';

// BE-MST-01: tarif PPN dipakai oleh semua transaksi pajak. Harus desimal 0–100, tanpa minus,
// dan hasilnya string tervalidasi (aman disisipkan ke SQL tanpa kutip).
function validatedPpnPercentage($value): string {
    $str = sqlDecimal($value, 'ppn_percentage', false);
    if (bccomp($str, '100', 2) > 0) {
        jsonResponse(400, 'ppn_percentage must be between 0 and 100');
    }
    return $str;
}

function getAllPpnTypes($conn, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "pt.deleted_at IS NULL";
    if ($search) {
        $where .= " AND pt.ppn_name LIKE '%$search%'";
    }

    $from = APP_SCHEMA . ".ppn_type pt
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pt.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pt.updated_by";

    $result       = mysqli_query($conn, "SELECT pt.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY pt.ppn_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".ppn_type pt WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Ppn types found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function createPpnType($conn, $input, $username) {
    $required = ['ppn_name'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $ppn_name = trim(mysqli_real_escape_string($conn, $input['ppn_name']));

    $ppn_percentage_sql = isset($input['ppn_percentage']) && $input['ppn_percentage'] !== ''
        ? validatedPpnPercentage($input['ppn_percentage'])
        : 'NULL';

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".ppn_type WHERE ppn_name = '$ppn_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Ppn type already exists');
        return;
    }

    $ppn_type_id = generateUUID();
    $now         = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".ppn_type (id, ppn_name, ppn_percentage, created_by, created_at)
            VALUES ('$ppn_type_id', '$ppn_name', $ppn_percentage_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Ppn type created successfully', ['ppn_type_id' => $ppn_type_id]);
}

function getDetailPpnType($conn, $ppn_type_id) {
    $ppn_type_id = mysqli_real_escape_string($conn, $ppn_type_id);

    $from   = APP_SCHEMA . ".ppn_type pt
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pt.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pt.updated_by";
    $result = mysqli_query($conn, "SELECT pt.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pt.id = '$ppn_type_id' AND pt.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Ppn type not found');
        return;
    }

    jsonResponse(200, 'Ppn type found', mysqli_fetch_assoc($result));
}

function updatePpnType($conn, $ppn_type_id, $input, $username) {
    $ppn_type_id = mysqli_real_escape_string($conn, $ppn_type_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".ppn_type WHERE id = '$ppn_type_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Ppn type not found');
        return;
    }

    $updates = [];

    if (isset($input['ppn_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['ppn_name']));
        if ($val === '') { jsonResponse(400, 'ppn_name cannot be empty'); return; }
        $updates[] = "ppn_name = '$val'";
    }

    if (isset($input['ppn_percentage'])) {
        $ppn_percentage_sql = $input['ppn_percentage'] !== '' ? validatedPpnPercentage($input['ppn_percentage']) : 'NULL';
        $updates[] = "ppn_percentage = $ppn_percentage_sql";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".ppn_type SET " . implode(', ', $updates) . " WHERE id = '$ppn_type_id'");
    jsonResponse(200, 'Ppn type updated successfully');
}

function deletePpnType($conn, $ppn_type_id, $username) {
    $ppn_type_id = mysqli_real_escape_string($conn, $ppn_type_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".ppn_type WHERE id = '$ppn_type_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Ppn type not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".ppn_type SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$ppn_type_id'");
    jsonResponse(200, 'Ppn type deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.ppn_type.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$ppn_type_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($ppn_type_id) {
        switch ($method) {
            case 'GET':
                getDetailPpnType($conn, $ppn_type_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePpnType($conn, $ppn_type_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deletePpnType($conn, $ppn_type_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllPpnTypes($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPpnType($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
