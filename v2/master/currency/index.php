<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../helpers/master_usage.php'; // BE-MST-07
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/cash_balance_snapshot.php'; // R2-BE-94

function getAllCurrencies($conn, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "cur.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (cur.currency_code LIKE '%$search%' OR cur.currency_name LIKE '%$search%')";
    }

    $from = APP_SCHEMA . ".currency cur";

    $result       = mysqli_query($conn, "SELECT cur.*,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE $where ORDER BY cur.currency_code ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".currency cur WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Currencies found', [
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

function createCurrency($conn, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'currency', $input);
    $required = ['currency_code', 'currency_symbol'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $currency_code   = strtoupper(trim(mysqli_real_escape_string($conn, $input['currency_code'])));
    $currency_symbol = trim(mysqli_real_escape_string($conn, $input['currency_symbol']));

    $currency_name_sql = isset($input['currency_name']) && trim($input['currency_name']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['currency_name'])) . "'"
        : 'NULL';

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE currency_code = '$currency_code' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Currency already exists');
        return;
    }

    $currency_id = generateUUID();
    $now         = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".currency (id, currency_code, currency_symbol, currency_name, created_by, created_at)
            VALUES ('$currency_id', '$currency_code', '$currency_symbol', $currency_name_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Currency created successfully', ['currency_id' => $currency_id]);
}

function getDetailCurrency($conn, $currency_id) {
    $currency_id = mysqli_real_escape_string($conn, $currency_id);

    $from   = APP_SCHEMA . ".currency cur";
    $result = mysqli_query($conn, "SELECT cur.*,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE cur.id = '$currency_id' AND cur.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Currency not found');
        return;
    }

    jsonResponse(200, 'Currency found', mysqli_fetch_assoc($result));
}

function updateCurrency($conn, $currency_id, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'currency', $input);
    $currency_id = mysqli_real_escape_string($conn, $currency_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE id = '$currency_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Currency not found');
        return;
    }

    $updates = [];

    if (isset($input['currency_code'])) {
        $val = strtoupper(trim(mysqli_real_escape_string($conn, $input['currency_code'])));
        if ($val === '') { jsonResponse(400, 'currency_code cannot be empty'); return; }

        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE currency_code = '$val' AND id != '$currency_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Currency already exists');
            return;
        }
        $updates[] = "currency_code = '$val'";
    }

    if (isset($input['currency_symbol'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['currency_symbol']));
        if ($val === '') { jsonResponse(400, 'currency_symbol cannot be empty'); return; }
        $updates[] = "currency_symbol = '$val'";
    }

    if (isset($input['currency_name'])) {
        $currency_name_sql = trim($input['currency_name']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['currency_name'])) . "'"
            : 'NULL';
        $updates[] = "currency_name = $currency_name_sql";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".currency SET " . implode(', ', $updates) . " WHERE id = '$currency_id'");
    // R2-BE-94: nama mata uang menentukan kurs voucher rekening IDR, jadi snapshot perusahaan yang memakai mata uang ini dibangun ulang.
    $companies = mysqli_query($conn, "SELECT DISTINCT company_id FROM " . APP_SCHEMA . ".bank_account WHERE currency_id = '$currency_id'");
    foreach (mysqli_fetch_all($companies, MYSQLI_ASSOC) as $c) {
        cashBalanceRebuildIfBuilt($conn, $c['company_id']);
    }
    jsonResponse(200, 'Currency updated successfully');
}

function deleteCurrency($conn, $currency_id, $username) {
    $raw_currency_id = (string)$currency_id; // BE-MST-07: rujukan dicek dengan nilai mentah (prepared)
    $currency_id = mysqli_real_escape_string($conn, $currency_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE id = '$currency_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Currency not found');
        return;
    }

    // BE-MST-07: mata uang yang sudah dipakai (rekening, dokumen, pelunasan) tidak boleh dihapus.
    assertMasterNotInUse($conn, 'currency', 'currency_id', $raw_currency_id, 'Mata uang');

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".currency SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$currency_id'");
    jsonResponse(200, 'Currency deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.currency.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$currency_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($currency_id) {
        switch ($method) {
            case 'GET':
                getDetailCurrency($conn, $currency_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateCurrency($conn, $currency_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteCurrency($conn, $currency_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllCurrencies($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createCurrency($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
