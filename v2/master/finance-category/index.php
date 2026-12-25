<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/cash_balance_snapshot.php'; // R2-BE-94

function getAllFinanceCategories($conn, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "fc.deleted_at IS NULL";
    if ($search) {
        $where .= " AND fc.category_name LIKE '%$search%'";
    }

    $from = APP_SCHEMA . ".finance_category fc";

    $result       = mysqli_query($conn, "SELECT fc.*,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE $where ORDER BY fc.category_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".finance_category fc WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Finance categories found', [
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

function createFinanceCategory($conn, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'finance_category', $input);
    $required = ['category_name', 'category_type'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!in_array($input['category_type'], ['debit', 'credit'], true)) {
        jsonResponse(400, 'category_type must be debit or credit');
        return;
    }

    $category_name = trim(mysqli_real_escape_string($conn, $input['category_name']));
    $category_type = $input['category_type'];

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".finance_category WHERE category_name = '$category_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Finance category already exists');
        return;
    }

    $finance_category_id = generateUUID();
    $now                  = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".finance_category (id, category_name, category_type, created_by, created_at)
            VALUES ('$finance_category_id', '$category_name', '$category_type', '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Finance category created successfully', ['finance_category_id' => $finance_category_id]);
}

function getDetailFinanceCategory($conn, $finance_category_id) {
    $finance_category_id = mysqli_real_escape_string($conn, $finance_category_id);

    $from   = APP_SCHEMA . ".finance_category fc";
    $result = mysqli_query($conn, "SELECT fc.*,
            NULL AS created_by, /* BE-NIT-08: master global, nama user tidak ditampilkan */
            NULL AS updated_by /* BE-NIT-08 */
            FROM $from WHERE fc.id = '$finance_category_id' AND fc.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Finance category not found');
        return;
    }

    jsonResponse(200, 'Finance category found', mysqli_fetch_assoc($result));
}

function updateFinanceCategory($conn, $finance_category_id, $input, $username) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'finance_category', $input);
    $finance_category_id = mysqli_real_escape_string($conn, $finance_category_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".finance_category WHERE id = '$finance_category_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Finance category not found');
        return;
    }

    $updates = [];

    if (isset($input['category_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['category_name']));
        if ($val === '') { jsonResponse(400, 'category_name cannot be empty'); return; }
        $updates[] = "category_name = '$val'";
    }

    if (isset($input['category_type'])) {
        if (!in_array($input['category_type'], ['debit', 'credit'], true)) {
            jsonResponse(400, 'category_type must be debit or credit');
            return;
        }
        $updates[] = "category_type = '{$input['category_type']}'";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_category SET " . implode(', ', $updates) . " WHERE id = '$finance_category_id'");
    // R2-BE-94: tipe debit/kredit menentukan tanda kas setiap voucher yang memakai kategori ini.
    $companies = mysqli_query($conn, "SELECT DISTINCT company_id FROM " . APP_SCHEMA . ".finance_transaction WHERE finance_category_id = '$finance_category_id'");
    foreach (mysqli_fetch_all($companies, MYSQLI_ASSOC) as $c) {
        cashBalanceRebuildIfBuilt($conn, $c['company_id']);
    }
    jsonResponse(200, 'Finance category updated successfully');
}

function deleteFinanceCategory($conn, $finance_category_id, $username) {
    $finance_category_id = mysqli_real_escape_string($conn, $finance_category_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".finance_category WHERE id = '$finance_category_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Finance category not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_category SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$finance_category_id'");
    jsonResponse(200, 'Finance category deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.finance_category.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$finance_category_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($finance_category_id) {
        switch ($method) {
            case 'GET':
                getDetailFinanceCategory($conn, $finance_category_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateFinanceCategory($conn, $finance_category_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteFinanceCategory($conn, $finance_category_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllFinanceCategories($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createFinanceCategory($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
