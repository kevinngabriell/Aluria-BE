<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/master_import.php'; // BE-GAP-03
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/finance_payment.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05/06: input 422, bukan 500
require_once __DIR__ . '/../../helpers/master_usage.php'; // BE-MST-07: guard pemakaian
require_once __DIR__ . '/../../helpers/audit_log.php';    // BE-MST-07: audit before/after

function getAllCustomers($conn, $company_id, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "c.company_id = '$company_id' AND c.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (c.customer_name LIKE '%$search%' OR c.customer_pic_name LIKE '%$search%')";
    }

    $outstanding_join = "LEFT JOIN (
            SELECT party_id AS customer_id, SUM(outstanding) AS outstanding_amount
            FROM (" . financeInvoiceBalanceSql('customer_id', $company_id) . ") b
            WHERE b.outstanding > 0
            GROUP BY party_id
        ) fpo ON fpo.customer_id = c.id";

    $from = APP_SCHEMA . ".customer c
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = c.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = c.updated_by
            $outstanding_join";

    $result       = mysqli_query($conn, "SELECT c.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            COALESCE(fpo.outstanding_amount, 0) AS outstanding_amount
            FROM $from WHERE $where ORDER BY c.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".customer c WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($data as &$customer) {
            $customer['outstanding_amount'] = bcadd($customer['outstanding_amount'], '0', 2);
            $customer['has_outstanding']    = bccomp($customer['outstanding_amount'], '0', 2) > 0;
        }
    } else {
        $data = [];
    }

    jsonResponse(200, 'Customers found', [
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

function createCustomer($conn, $input, $username, $company_id) {
    $input    = requireMasterInputObject($input);
    masterTextLimits($conn, 'customer', $input); // R2-BE-105
    $required = ['customer_name'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $customer_name = trim(mysqli_real_escape_string($conn, $input['customer_name']));

    $customer_address_sql = isset($input['customer_address']) && trim($input['customer_address']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['customer_address'])) . "'"
        : 'NULL';
    $customer_phone_sql = isset($input['customer_phone']) && trim($input['customer_phone']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['customer_phone'])) . "'"
        : 'NULL';
    $customer_pic_name_sql = isset($input['customer_pic_name']) && trim($input['customer_pic_name']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['customer_pic_name'])) . "'"
        : 'NULL';
    $customer_pic_contact_sql = isset($input['customer_pic_contact']) && trim($input['customer_pic_contact']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['customer_pic_contact'])) . "'"
        : 'NULL';
    $customer_top_days_sql = isset($input['customer_top_days']) && $input['customer_top_days'] !== ''
        ? masterInt($input['customer_top_days'], 'customer_top_days', 0)
        : 'NULL';
    $npwp_sql = isset($input['npwp']) && trim($input['npwp']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['npwp'])) . "'"
        : 'NULL';
    $tax_invoice_name_sql = isset($input['tax_invoice_name']) && trim($input['tax_invoice_name']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['tax_invoice_name'])) . "'"
        : 'NULL';
    $tax_invoice_address_sql = isset($input['tax_invoice_address']) && trim($input['tax_invoice_address']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['tax_invoice_address'])) . "'"
        : 'NULL';
    $credit_limit_sql = isset($input['credit_limit']) && $input['credit_limit'] !== ''
        ? bcadd(masterDecimal($input['credit_limit'], 'credit_limit'), '0', 2)
        : 'NULL';

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE company_id = '$company_id' AND customer_name = '$customer_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Customer already exists');
        return;
    }

    $customer_id = generateUUID();
    $now         = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".customer
            (id, company_id, customer_name, customer_address, customer_phone, customer_pic_name, customer_pic_contact, customer_top_days, npwp, tax_invoice_name, tax_invoice_address, credit_limit, created_by, created_at)
            VALUES ('$customer_id', '$company_id', '$customer_name', $customer_address_sql, $customer_phone_sql, $customer_pic_name_sql, $customer_pic_contact_sql, $customer_top_days_sql, $npwp_sql, $tax_invoice_name_sql, $tax_invoice_address_sql, $credit_limit_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    insertAuditLog($conn, $company_id, 'customer', $customer_id, 'created', $username);
    jsonResponse(201, 'Customer created successfully', ['customer_id' => $customer_id]);
}

function getDetailCustomer($conn, $customer_id, $company_id) {
    $customer_id = mysqli_real_escape_string($conn, $customer_id);

    $from   = APP_SCHEMA . ".customer c
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = c.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = c.updated_by";
    $result = mysqli_query($conn, "SELECT c.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE c.id = '$customer_id' AND c.company_id = '$company_id' AND c.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Customer not found');
        return;
    }

    jsonResponse(200, 'Customer found', mysqli_fetch_assoc($result));
}

function updateCustomer($conn, $customer_id, $input, $username, $company_id) {
    $input           = requireMasterInputObject($input);
    masterTextLimits($conn, 'customer', $input); // R2-BE-105
    $raw_customer_id = (string)$customer_id; // readAuditFields memakai prepared statement, jadi nilai mentah
    $customer_id     = mysqli_real_escape_string($conn, $customer_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE id = '$customer_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Customer not found');
        return;
    }

    $updates = [];

    if (isset($input['customer_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['customer_name']));
        if ($val === '') { jsonResponse(400, 'customer_name cannot be empty'); return; }
        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE company_id = '$company_id' AND customer_name = '$val' AND id != '$customer_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Customer already exists');
            return;
        }
        $updates[] = "customer_name = '$val'";
    }

    if (array_key_exists('customer_address', $input)) {
        $val = isset($input['customer_address']) && trim($input['customer_address']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['customer_address'])) . "'"
            : 'NULL';
        $updates[] = "customer_address = $val";
    }

    if (array_key_exists('customer_phone', $input)) {
        $val = isset($input['customer_phone']) && trim($input['customer_phone']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['customer_phone'])) . "'"
            : 'NULL';
        $updates[] = "customer_phone = $val";
    }

    if (array_key_exists('customer_pic_name', $input)) {
        $val = isset($input['customer_pic_name']) && trim($input['customer_pic_name']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['customer_pic_name'])) . "'"
            : 'NULL';
        $updates[] = "customer_pic_name = $val";
    }

    if (array_key_exists('customer_pic_contact', $input)) {
        $val = isset($input['customer_pic_contact']) && trim($input['customer_pic_contact']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['customer_pic_contact'])) . "'"
            : 'NULL';
        $updates[] = "customer_pic_contact = $val";
    }

    if (array_key_exists('customer_top_days', $input)) {
        $val = $input['customer_top_days'] !== null && $input['customer_top_days'] !== ''
            ? masterInt($input['customer_top_days'], 'customer_top_days', 0)
            : 'NULL';
        $updates[] = "customer_top_days = $val";
    }

    if (array_key_exists('npwp', $input)) {
        $val = isset($input['npwp']) && trim($input['npwp']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['npwp'])) . "'"
            : 'NULL';
        $updates[] = "npwp = $val";
    }

    if (array_key_exists('tax_invoice_name', $input)) {
        $val = isset($input['tax_invoice_name']) && trim($input['tax_invoice_name']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['tax_invoice_name'])) . "'"
            : 'NULL';
        $updates[] = "tax_invoice_name = $val";
    }

    if (array_key_exists('tax_invoice_address', $input)) {
        $val = isset($input['tax_invoice_address']) && trim($input['tax_invoice_address']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['tax_invoice_address'])) . "'"
            : 'NULL';
        $updates[] = "tax_invoice_address = $val";
    }

    if (array_key_exists('credit_limit', $input)) {
        $val = $input['credit_limit'] !== null && $input['credit_limit'] !== ''
            ? bcadd(masterDecimal($input['credit_limit'], 'credit_limit'), '0', 2)
            : 'NULL';
        $updates[] = "credit_limit = $val";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // BE-MST-07: perubahan field bernilai dicatat before/after (credit limit, TOP, NPWP, alamat pajak).
    $audit_fields = ['customer_name', 'customer_address', 'customer_phone', 'customer_pic_name', 'customer_pic_contact',
        'customer_top_days', 'npwp', 'tax_invoice_name', 'tax_invoice_address', 'credit_limit'];
    $before = readAuditFields($conn, 'customer', $raw_customer_id, $company_id, $audit_fields);
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".customer SET " . implode(', ', $updates) . " WHERE id = '$customer_id' AND company_id = '$company_id'");
    $after = readAuditFields($conn, 'customer', $raw_customer_id, $company_id, $audit_fields);
    insertAuditLog($conn, $company_id, 'customer', $raw_customer_id, 'updated', $username, null, auditFieldDiff($before, $after));
    jsonResponse(200, 'Customer updated successfully');
}

function deleteCustomer($conn, $customer_id, $username, $company_id) {
    $raw_customer_id = (string)$customer_id;
    $customer_id     = mysqli_real_escape_string($conn, $customer_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE id = '$customer_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Customer not found');
        return;
    }

    // R2-BE-104: pelanggan yang sudah dirujuk dokumen (SO, faktur, pembayaran) tidak boleh dihapus.
    assertMasterNotInUse($conn, 'customer', 'customer_id', $raw_customer_id, 'Pelanggan');

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".customer SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$customer_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'customer', $raw_customer_id, 'deleted', $username);
    jsonResponse(200, 'Customer deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.customer.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$customer_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    // BE-GAP-03: import CSV (dry-run dulu) dan pemulihan data yang dihapus.
    if ($method === 'POST' && $customer_id === 'import') {
        if (!userHasPermission($conn, $app_role_id, 'master.customer.create')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterCsvImport($conn, 'customer', json_decode(file_get_contents('php://input'), true) ?? [], $company_id, $username);
    } elseif ($method === 'POST' && $customer_id && route_param(4) === 'restore') {
        if (!userHasPermission($conn, $app_role_id, 'master.customer.update')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterRestore($conn, 'customer', $customer_id, $company_id, $username);
    } elseif ($customer_id) {
        switch ($method) {
            case 'GET':
                getDetailCustomer($conn, $customer_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.customer.update')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateCustomer($conn, $customer_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.customer.delete')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteCustomer($conn, $customer_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllCustomers($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.customer.create')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createCustomer($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Throwable $e) {
    handleModuleException($e);
}
