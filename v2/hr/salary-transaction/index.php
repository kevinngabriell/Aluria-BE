<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';

function getAllSalaryTransactions($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    $where = "st.company_id = '$company_id' AND st.deleted_at IS NULL";
    if (isset($params['app_user_id']) && trim($params['app_user_id']) !== '') {
        $app_user_id = mysqli_real_escape_string($conn, $params['app_user_id']);
        $where .= " AND st.app_user_id = '$app_user_id'";
    }
    if (isset($params['salary_category_id']) && trim($params['salary_category_id']) !== '') {
        $salary_category_id = mysqli_real_escape_string($conn, $params['salary_category_id']);
        $where .= " AND st.salary_category_id = '$salary_category_id'";
    }

    $from = APP_SCHEMA . ".salary_transaction st
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = st.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = st.updated_by";

    $result       = mysqli_query($conn, "SELECT st.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY st.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".salary_transaction st WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Salary transactions found', [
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
        jsonResponse(200, 'Salary transactions found', [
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

function createSalaryTransaction($conn, $input, $username, $company_id) {
    $required = ['app_user_id', 'salary_category_id', 'salary_amount'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $app_user_id        = mysqli_real_escape_string($conn, $input['app_user_id']);
    $salary_category_id = mysqli_real_escape_string($conn, $input['salary_category_id']);
    // BE-HR-01: strict decimal, no negatives. Safe to interpolate unquoted (see helpers/sql_numeric.php).
    $salary_amount       = sqlDecimal($input['salary_amount'], 'salary_amount', false);

    // BE-HR-01 (IDOR): the employee must belong to the caller's company. Without this, salary rows
    // could be linked to another tenant's user.
    $user_check = mysqli_query($conn, "SELECT 1 FROM " . CORE_SCHEMA . ".app_user WHERE user_id = '$app_user_id' AND company_id = '$company_id' LIMIT 1");
    if (!$user_check || mysqli_num_rows($user_check) === 0) {
        jsonResponse(404, 'Employee not found');
        return;
    }

    $category_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_category WHERE id = '$salary_category_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($category_check) === 0) {
        jsonResponse(404, 'Salary category not found');
        return;
    }

    $salary_transaction_id = generateUUID();
    $now                   = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".salary_transaction
            (id, company_id, app_user_id, salary_category_id, salary_amount, created_by, created_at)
            VALUES ('$salary_transaction_id', '$company_id', '$app_user_id', '$salary_category_id', $salary_amount, '$username', '$now')";

    mysqli_query($conn, $sql);
    // Salary changes are audited (R2-BE-106): who, which employee, which amount.
    insertAuditLog($conn, $company_id, 'salary_transaction', $salary_transaction_id, 'create', $username, null,
        json_encode(['app_user_id' => $app_user_id, 'salary_category_id' => $salary_category_id, 'salary_amount' => $salary_amount], JSON_UNESCAPED_UNICODE));
    jsonResponse(201, 'Salary transaction created successfully', ['salary_transaction_id' => $salary_transaction_id]);
}

function getDetailSalaryTransaction($conn, $salary_transaction_id, $company_id) {
    $salary_transaction_id = mysqli_real_escape_string($conn, $salary_transaction_id);

    $from   = APP_SCHEMA . ".salary_transaction st
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = st.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = st.updated_by";
    $result = mysqli_query($conn, "SELECT st.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE st.id = '$salary_transaction_id' AND st.company_id = '$company_id' AND st.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Salary transaction not found');
        return;
    }

    jsonResponse(200, 'Salary transaction found', mysqli_fetch_assoc($result));
}

function updateSalaryTransaction($conn, $salary_transaction_id, $input, $username, $company_id) {
    $salary_transaction_id = mysqli_real_escape_string($conn, $salary_transaction_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_transaction WHERE id = '$salary_transaction_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Salary transaction not found');
        return;
    }

    // R2-BE-106: old values are read before the update, so the audit row holds from/to.
    $audit_fields = ['salary_category_id', 'salary_amount'];
    $before       = readAuditFields($conn, 'salary_transaction', $salary_transaction_id, $company_id, $audit_fields);
    $updates = [];

    if (isset($input['salary_category_id'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['salary_category_id']));
        if ($val === '') { jsonResponse(400, 'salary_category_id cannot be empty'); return; }
        $category_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_category WHERE id = '$val' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($category_check) === 0) {
            jsonResponse(404, 'Salary category not found');
            return;
        }
        $updates[] = "salary_category_id = '$val'";
    }

    if (isset($input['salary_amount']) && $input['salary_amount'] !== '') {
        $val = sqlDecimal($input['salary_amount'], 'salary_amount', false);
        $updates[] = "salary_amount = $val";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".salary_transaction SET " . implode(', ', $updates) . " WHERE id = '$salary_transaction_id' AND company_id = '$company_id'");
    $after = readAuditFields($conn, 'salary_transaction', $salary_transaction_id, $company_id, $audit_fields);
    insertAuditLog($conn, $company_id, 'salary_transaction', $salary_transaction_id, 'update', $username, null,
        auditFieldDiff($before, $after));
    jsonResponse(200, 'Salary transaction updated successfully');
}

function deleteSalaryTransaction($conn, $salary_transaction_id, $username, $company_id) {
    $salary_transaction_id = mysqli_real_escape_string($conn, $salary_transaction_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".salary_transaction WHERE id = '$salary_transaction_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Salary transaction not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".salary_transaction SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$salary_transaction_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'salary_transaction', $salary_transaction_id, 'delete', $username);
    jsonResponse(200, 'Salary transaction deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = currentActorId($authUser);

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$salary_transaction_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    // BE-HR-02: salary data is the most sensitive HR record. Reads need hr_salary_transaction.view,
    // writes go through the same deny-by-default gate as the other transaction modules.
    if ($method === 'GET' && !userHasPermission($conn, $authUser['app_role_id'] ?? null, 'hr_salary_transaction.view')) {
        jsonResponse(403, 'You do not have permission to view salary transactions');
    }
    requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'hr_salary_transaction', $method);

    if ($salary_transaction_id) {
        switch ($method) {
            case 'GET':
                getDetailSalaryTransaction($conn, $salary_transaction_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalaryTransaction($conn, $salary_transaction_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteSalaryTransaction($conn, $salary_transaction_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalaryTransactions($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalaryTransaction($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
