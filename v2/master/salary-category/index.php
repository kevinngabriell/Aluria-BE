<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllSalaryCategories($conn, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "sc.deleted_at IS NULL";
    if ($search) {
        $where .= " AND sc.category_name LIKE '%$search%'";
    }
    if (isset($params['category_type']) && in_array($params['category_type'], ['allowance', 'deduction'], true)) {
        $category_type = mysqli_real_escape_string($conn, $params['category_type']);
        $where .= " AND sc.category_type = '$category_type'";
    }

    $from = APP_SCHEMA . ".salary_category sc
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sc.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sc.updated_by";

    $result       = mysqli_query($conn, "SELECT sc.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY sc.category_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".salary_category sc WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Salary categories found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function createSalaryCategory($conn, $input, $username) {
    $required = ['category_name', 'category_type'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!in_array($input['category_type'], ['allowance', 'deduction'], true)) {
        jsonResponse(400, 'category_type must be allowance or deduction');
        return;
    }

    $category_name = trim(mysqli_real_escape_string($conn, $input['category_name']));
    $category_type = mysqli_real_escape_string($conn, $input['category_type']);

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_category WHERE category_name = '$category_name' AND category_type = '$category_type' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Salary category already exists');
        return;
    }

    $salary_category_id = generateUUID();
    $now                 = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".salary_category (id, category_name, category_type, created_by, created_at)
            VALUES ('$salary_category_id', '$category_name', '$category_type', '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Salary category created successfully', ['salary_category_id' => $salary_category_id]);
}

function getDetailSalaryCategory($conn, $salary_category_id) {
    $salary_category_id = mysqli_real_escape_string($conn, $salary_category_id);

    $from   = APP_SCHEMA . ".salary_category sc
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sc.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sc.updated_by";
    $result = mysqli_query($conn, "SELECT sc.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE sc.id = '$salary_category_id' AND sc.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Salary category not found');
        return;
    }

    jsonResponse(200, 'Salary category found', mysqli_fetch_assoc($result));
}

function updateSalaryCategory($conn, $salary_category_id, $input, $username) {
    $salary_category_id = mysqli_real_escape_string($conn, $salary_category_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_category WHERE id = '$salary_category_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Salary category not found');
        return;
    }

    $updates = [];

    if (isset($input['category_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['category_name']));
        if ($val === '') { jsonResponse(400, 'category_name cannot be empty'); return; }
        $updates[] = "category_name = '$val'";
    }

    if (isset($input['category_type'])) {
        if (!in_array($input['category_type'], ['allowance', 'deduction'], true)) {
            jsonResponse(400, 'category_type must be allowance or deduction');
            return;
        }
        $val = mysqli_real_escape_string($conn, $input['category_type']);
        $updates[] = "category_type = '$val'";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".salary_category SET " . implode(', ', $updates) . " WHERE id = '$salary_category_id'");
    jsonResponse(200, 'Salary category updated successfully');
}

function deleteSalaryCategory($conn, $salary_category_id, $username) {
    $salary_category_id = mysqli_real_escape_string($conn, $salary_category_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_category WHERE id = '$salary_category_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Salary category not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".salary_category SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$salary_category_id'");
    jsonResponse(200, 'Salary category deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.salary_category.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$salary_category_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($salary_category_id) {
        switch ($method) {
            case 'GET':
                getDetailSalaryCategory($conn, $salary_category_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalaryCategory($conn, $salary_category_id, $input, $username);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteSalaryCategory($conn, $salary_category_id, $username);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalaryCategories($conn, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'platform.master.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalaryCategory($conn, $input, $username);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
