<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllPurchaseTypes($conn, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "pt.deleted_at IS NULL";
    if ($search) {
        $where .= " AND pt.type_name LIKE '%$search%'";
    }

    $from = APP_SCHEMA . ".purchase_type pt
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pt.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pt.updated_by";

    $result       = mysqli_query($conn, "SELECT pt.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY pt.type_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_type pt WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($data as &$purchase_type) {
            $purchase_type['vat_applicable'] = (bool)(int)$purchase_type['vat_applicable'];
        }
    } else {
        $data = [];
    }

    jsonResponse(200, 'Purchase types found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function createPurchaseType($conn, $input, $username) {
    $required = ['type_name'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $type_name       = trim(mysqli_real_escape_string($conn, $input['type_name']));
    $vat_applicable  = isset($input['vat_applicable']) ? (!empty($input['vat_applicable']) ? 1 : 0) : 1;

    $number_format_sql = 'NULL';
    if (isset($input['number_format']) && trim($input['number_format']) !== '') {
        $number_format = trim($input['number_format']);
        if (!str_contains($number_format, '{seq}')) {
            jsonResponse(400, 'number_format must include a {seq} placeholder');
            return;
        }
        $number_format_sql = "'" . mysqli_real_escape_string($conn, $number_format) . "'";
    }

    $sequence_digits = isset($input['sequence_digits']) && trim($input['sequence_digits']) !== '' ? (int)$input['sequence_digits'] : 4;
    if ($sequence_digits < 1 || $sequence_digits > 10) {
        jsonResponse(400, 'sequence_digits must be between 1 and 10');
        return;
    }

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_type WHERE type_name = '$type_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Purchase type already exists');
        return;
    }

    $purchase_type_id = generateUUID();
    $now               = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_type (id, type_name, vat_applicable, number_format, sequence_digits, created_by, created_at)
            VALUES ('$purchase_type_id', '$type_name', $vat_applicable, $number_format_sql, $sequence_digits, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Purchase type created successfully', ['purchase_type_id' => $purchase_type_id]);
}

function getDetailPurchaseType($conn, $purchase_type_id) {
    $purchase_type_id = mysqli_real_escape_string($conn, $purchase_type_id);

    $from   = APP_SCHEMA . ".purchase_type pt
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pt.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pt.updated_by";
    $result = mysqli_query($conn, "SELECT pt.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pt.id = '$purchase_type_id' AND pt.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase type not found');
        return;
    }

    $purchase_type = mysqli_fetch_assoc($result);
    $purchase_type['vat_applicable'] = (bool)(int)$purchase_type['vat_applicable'];

    jsonResponse(200, 'Purchase type found', $purchase_type);
}

function updatePurchaseType($conn, $purchase_type_id, $input, $username) {
    $purchase_type_id = mysqli_real_escape_string($conn, $purchase_type_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_type WHERE id = '$purchase_type_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase type not found');
        return;
    }

    $updates = [];

    if (isset($input['type_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['type_name']));
        if ($val === '') { jsonResponse(400, 'type_name cannot be empty'); return; }
        $updates[] = "type_name = '$val'";
    }

    if (isset($input['vat_applicable'])) {
        $vat_applicable = !empty($input['vat_applicable']) ? 1 : 0;
        $updates[] = "vat_applicable = $vat_applicable";
    }

    if (isset($input['number_format'])) {
        $val = trim($input['number_format']);
        if ($val === '') { jsonResponse(400, 'number_format cannot be empty'); return; }
        if (!str_contains($val, '{seq}')) {
            jsonResponse(400, 'number_format must include a {seq} placeholder');
            return;
        }
        $updates[] = "number_format = '" . mysqli_real_escape_string($conn, $val) . "'";
    }

    if (isset($input['sequence_digits'])) {
        $sequence_digits = (int)$input['sequence_digits'];
        if ($sequence_digits < 1 || $sequence_digits > 10) {
            jsonResponse(400, 'sequence_digits must be between 1 and 10');
            return;
        }
        $updates[] = "sequence_digits = $sequence_digits";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_type SET " . implode(', ', $updates) . " WHERE id = '$purchase_type_id'");
    jsonResponse(200, 'Purchase type updated successfully');
}

function deletePurchaseType($conn, $purchase_type_id, $username) {
    $purchase_type_id = mysqli_real_escape_string($conn, $purchase_type_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_type WHERE id = '$purchase_type_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase type not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_type SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$purchase_type_id'");
    jsonResponse(200, 'Purchase type deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.purchase_type.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$purchase_type_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($purchase_type_id) {
        switch ($method) {
            case 'GET':
                getDetailPurchaseType($conn, $purchase_type_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePurchaseType($conn, $purchase_type_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deletePurchaseType($conn, $purchase_type_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllPurchaseTypes($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPurchaseType($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
