<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_usage.php'; // BE-MST-07
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05/06
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllUnitOfMeasures($conn, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "uom.deleted_at IS NULL";
    if ($search) {
        $where .= " AND uom.uom_name LIKE '%$search%'";
    }

    $from = APP_SCHEMA . ".unit_of_measure uom";

    $result       = mysqli_query($conn, "SELECT uom.*,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE $where ORDER BY uom.uom_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".unit_of_measure uom WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Unit of measures found', [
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

function createUnitOfMeasure($conn, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'unit_of_measure', $input);
    $required = ['uom_name'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $uom_name = trim(mysqli_real_escape_string($conn, $input['uom_name']));

    // BE-MST-06: faktor konversi harus > 0 dan disimpan sebagai DECIMAL (bukan float).
    $conversion_factor_sql = isset($input['conversion_factor']) && $input['conversion_factor'] !== ''
        ? masterDecimal($input['conversion_factor'], 'conversion_factor', '0.000001')
        : 'NULL';

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".unit_of_measure WHERE uom_name = '$uom_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Unit of measure already exists');
        return;
    }

    $unit_of_measure_id = generateUUID();
    $now                = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".unit_of_measure (id, uom_name, conversion_factor, created_by, created_at)
            VALUES ('$unit_of_measure_id', '$uom_name', $conversion_factor_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Unit of measure created successfully', ['unit_of_measure_id' => $unit_of_measure_id]);
}

function getDetailUnitOfMeasure($conn, $unit_of_measure_id) {
    $unit_of_measure_id = mysqli_real_escape_string($conn, $unit_of_measure_id);

    $from   = APP_SCHEMA . ".unit_of_measure uom";
    $result = mysqli_query($conn, "SELECT uom.*,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE uom.id = '$unit_of_measure_id' AND uom.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Unit of measure not found');
        return;
    }

    jsonResponse(200, 'Unit of measure found', mysqli_fetch_assoc($result));
}

function updateUnitOfMeasure($conn, $unit_of_measure_id, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'unit_of_measure', $input);
    $unit_of_measure_id = mysqli_real_escape_string($conn, $unit_of_measure_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".unit_of_measure WHERE id = '$unit_of_measure_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Unit of measure not found');
        return;
    }

    $updates = [];

    if (isset($input['uom_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['uom_name']));
        if ($val === '') { jsonResponse(400, 'uom_name cannot be empty'); return; }
        $updates[] = "uom_name = '$val'";
    }

    if (isset($input['conversion_factor'])) {
        $conversion_factor_sql = $input['conversion_factor'] !== ''
            ? masterDecimal($input['conversion_factor'], 'conversion_factor', '0.000001')
            : 'NULL';
        $updates[] = "conversion_factor = $conversion_factor_sql";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".unit_of_measure SET " . implode(', ', $updates) . " WHERE id = '$unit_of_measure_id'");
    jsonResponse(200, 'Unit of measure updated successfully');
}

function deleteUnitOfMeasure($conn, $unit_of_measure_id, $username) {
    $raw_unit_of_measure_id = (string)$unit_of_measure_id; // BE-MST-07
    $unit_of_measure_id = mysqli_real_escape_string($conn, $unit_of_measure_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".unit_of_measure WHERE id = '$unit_of_measure_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Unit of measure not found');
        return;
    }

    // BE-MST-07: UOM yang masih dirujuk item transaksi atau pesanan tidak boleh dihapus.
    assertMasterNotInUse($conn, 'unit_of_measure', 'uom_id', $raw_unit_of_measure_id, 'Satuan');

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".unit_of_measure SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$unit_of_measure_id'");
    jsonResponse(200, 'Unit of measure deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.unit_of_measure.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$unit_of_measure_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($unit_of_measure_id) {
        switch ($method) {
            case 'GET':
                getDetailUnitOfMeasure($conn, $unit_of_measure_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateUnitOfMeasure($conn, $unit_of_measure_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteUnitOfMeasure($conn, $unit_of_measure_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllUnitOfMeasures($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createUnitOfMeasure($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
