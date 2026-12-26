<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/master_import.php'; // BE-GAP-03
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/finance_payment.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../helpers/master_usage.php'; // BE-MST-07: guard pemakaian
require_once __DIR__ . '/../../helpers/audit_log.php';    // BE-MST-07: audit before/after

function getAllSuppliers($conn, $company_id, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "s.company_id = '$company_id' AND s.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (s.supplier_name LIKE '%$search%' OR s.supplier_pic_name LIKE '%$search%')";
    }
    if (isset($params['supplier_origin_id']) && trim($params['supplier_origin_id']) !== '') {
        $supplier_origin_id = mysqli_real_escape_string($conn, $params['supplier_origin_id']);
        $where .= " AND s.supplier_origin_id = '$supplier_origin_id'";
    }

    $outstanding_join = "LEFT JOIN (
            SELECT party_id AS supplier_id, SUM(outstanding) AS outstanding_amount
            FROM (" . financeInvoiceBalanceSql('supplier_id', $company_id) . ") b
            WHERE b.outstanding > 0
            GROUP BY party_id
        ) fpo ON fpo.supplier_id = s.id";

    $from = APP_SCHEMA . ".supplier s
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = s.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = s.updated_by
            $outstanding_join";

    $result       = mysqli_query($conn, "SELECT s.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            COALESCE(fpo.outstanding_amount, 0) AS outstanding_amount
            FROM $from WHERE $where ORDER BY s.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".supplier s WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($data as &$supplier) {
            $supplier['outstanding_amount'] = bcadd($supplier['outstanding_amount'], '0', 2);
            $supplier['has_outstanding']    = bccomp($supplier['outstanding_amount'], '0', 2) > 0;
        }
    } else {
        $data = [];
    }

    jsonResponse(200, 'Suppliers found', [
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

// true/false = asal domestik atau tidak; null = asal tidak ditemukan. $origin_id harus sudah di-escape.
function supplierOriginIsDomestic($conn, $origin_id) {
    $res = mysqli_query($conn, "SELECT is_domestic FROM " . APP_SCHEMA . ".origin WHERE id = '$origin_id' AND deleted_at IS NULL LIMIT 1");
    if (!$res || mysqli_num_rows($res) === 0) return null;
    return (bool)(int)mysqli_fetch_assoc($res)['is_domestic'];
}

function createSupplier($conn, $input, $username, $company_id) {
    $input    = requireMasterInputObject($input);
    masterTextLimits($conn, 'supplier', $input); // R2-BE-105
    $required = ['supplier_name', 'supplier_origin_id'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $supplier_name      = trim(mysqli_real_escape_string($conn, $input['supplier_name']));
    $supplier_origin_id = mysqli_real_escape_string($conn, $input['supplier_origin_id']);

    $origin_is_domestic = supplierOriginIsDomestic($conn, $supplier_origin_id);
    if ($origin_is_domestic === null) {
        jsonResponse(404, 'Origin not found');
        return;
    }

    $supplier_currency_id_sql = 'NULL';
    if (isset($input['supplier_currency_id']) && trim($input['supplier_currency_id']) !== '') {
        $supplier_currency_id = mysqli_real_escape_string($conn, $input['supplier_currency_id']);
        $currency_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE id = '$supplier_currency_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($currency_check) === 0) {
            jsonResponse(404, 'Currency not found');
            return;
        }
        $supplier_currency_id_sql = "'$supplier_currency_id'";
    }

    // Asal luar negeri wajib punya mata uang (PO impor membutuhkannya untuk kurs dan dokumen ekspor).
    if (!$origin_is_domestic && $supplier_currency_id_sql === 'NULL') {
        jsonResponse(400, 'supplier_currency_id is required for a foreign origin');
        return;
    }

    $supplier_term_id_sql = 'NULL';
    if (isset($input['supplier_term_id']) && trim($input['supplier_term_id']) !== '') {
        $supplier_term_id = mysqli_real_escape_string($conn, $input['supplier_term_id']);
        $term_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".payment_term WHERE id = '$supplier_term_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($term_check) === 0) {
            jsonResponse(404, 'Payment term not found');
            return;
        }
        $supplier_term_id_sql = "'$supplier_term_id'";
    }

    $supplier_address_sql = isset($input['supplier_address']) && trim($input['supplier_address']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_address'])) . "'"
        : 'NULL';
    $supplier_phone_sql = isset($input['supplier_phone']) && trim($input['supplier_phone']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_phone'])) . "'"
        : 'NULL';
    $supplier_pic_name_sql = isset($input['supplier_pic_name']) && trim($input['supplier_pic_name']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_pic_name'])) . "'"
        : 'NULL';
    $supplier_pic_contact_sql = isset($input['supplier_pic_contact']) && trim($input['supplier_pic_contact']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_pic_contact'])) . "'"
        : 'NULL';
    $supplier_bank_information_sql = isset($input['supplier_bank_information']) && trim($input['supplier_bank_information']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_bank_information'])) . "'"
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

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".supplier WHERE company_id = '$company_id' AND supplier_name = '$supplier_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Supplier already exists');
        return;
    }

    $supplier_id = generateUUID();
    $now         = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".supplier
            (id, company_id, supplier_name, supplier_origin_id, supplier_address, supplier_phone, supplier_pic_name, supplier_pic_contact, supplier_currency_id, supplier_term_id, supplier_bank_information, npwp, tax_invoice_name, tax_invoice_address, created_by, created_at)
            VALUES ('$supplier_id', '$company_id', '$supplier_name', '$supplier_origin_id', $supplier_address_sql, $supplier_phone_sql, $supplier_pic_name_sql, $supplier_pic_contact_sql, $supplier_currency_id_sql, $supplier_term_id_sql, $supplier_bank_information_sql, $npwp_sql, $tax_invoice_name_sql, $tax_invoice_address_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    insertAuditLog($conn, $company_id, 'supplier', $supplier_id, 'created', $username);
    jsonResponse(201, 'Supplier created successfully', ['supplier_id' => $supplier_id]);
}

function getDetailSupplier($conn, $supplier_id, $company_id) {
    $supplier_id = mysqli_real_escape_string($conn, $supplier_id);

    $from   = APP_SCHEMA . ".supplier s
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = s.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = s.updated_by";
    $result = mysqli_query($conn, "SELECT s.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE s.id = '$supplier_id' AND s.company_id = '$company_id' AND s.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    jsonResponse(200, 'Supplier found', mysqli_fetch_assoc($result));
}

function updateSupplier($conn, $supplier_id, $input, $username, $company_id) {
    $input           = requireMasterInputObject($input);
    masterTextLimits($conn, 'supplier', $input); // R2-BE-105
    $raw_supplier_id = (string)$supplier_id; // readAuditFields memakai prepared statement, jadi nilai mentah
    $supplier_id     = mysqli_real_escape_string($conn, $supplier_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".supplier WHERE id = '$supplier_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    // Asal luar negeri wajib punya mata uang. Dicek terhadap nilai efektif (setelah update),
    // jadi mengubah asal atau mengosongkan mata uang sama-sama dicegah.
    $current = mysqli_fetch_assoc(mysqli_query($conn, "SELECT supplier_origin_id, supplier_currency_id FROM " . APP_SCHEMA . ".supplier WHERE id = '$supplier_id' LIMIT 1"));
    $effective_origin_id   = isset($input['supplier_origin_id'])
        ? mysqli_real_escape_string($conn, trim((string)$input['supplier_origin_id']))
        : (string)$current['supplier_origin_id'];
    $effective_currency_id = array_key_exists('supplier_currency_id', $input)
        ? trim((string)($input['supplier_currency_id'] ?? ''))
        : (string)($current['supplier_currency_id'] ?? '');
    if (supplierOriginIsDomestic($conn, $effective_origin_id) === false && $effective_currency_id === '') {
        jsonResponse(400, 'supplier_currency_id is required for a foreign origin');
        return;
    }

    $updates = [];

    if (isset($input['supplier_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['supplier_name']));
        if ($val === '') { jsonResponse(400, 'supplier_name cannot be empty'); return; }
        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".supplier WHERE company_id = '$company_id' AND supplier_name = '$val' AND id != '$supplier_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Supplier already exists');
            return;
        }
        $updates[] = "supplier_name = '$val'";
    }

    if (isset($input['supplier_origin_id'])) {
        $val = mysqli_real_escape_string($conn, $input['supplier_origin_id']);
        if (trim($val) === '') { jsonResponse(400, 'supplier_origin_id cannot be empty'); return; }
        $origin_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".origin WHERE id = '$val' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($origin_check) === 0) {
            jsonResponse(404, 'Origin not found');
            return;
        }
        $updates[] = "supplier_origin_id = '$val'";
    }

    if (array_key_exists('supplier_address', $input)) {
        $val = isset($input['supplier_address']) && trim($input['supplier_address']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_address'])) . "'"
            : 'NULL';
        $updates[] = "supplier_address = $val";
    }

    if (array_key_exists('supplier_phone', $input)) {
        $val = isset($input['supplier_phone']) && trim($input['supplier_phone']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_phone'])) . "'"
            : 'NULL';
        $updates[] = "supplier_phone = $val";
    }

    if (array_key_exists('supplier_pic_name', $input)) {
        $val = isset($input['supplier_pic_name']) && trim($input['supplier_pic_name']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_pic_name'])) . "'"
            : 'NULL';
        $updates[] = "supplier_pic_name = $val";
    }

    if (array_key_exists('supplier_pic_contact', $input)) {
        $val = isset($input['supplier_pic_contact']) && trim($input['supplier_pic_contact']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_pic_contact'])) . "'"
            : 'NULL';
        $updates[] = "supplier_pic_contact = $val";
    }

    if (array_key_exists('supplier_currency_id', $input)) {
        if ($input['supplier_currency_id'] === null || trim((string)$input['supplier_currency_id']) === '') {
            $updates[] = "supplier_currency_id = NULL";
        } else {
            $val = mysqli_real_escape_string($conn, $input['supplier_currency_id']);
            $currency_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE id = '$val' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($currency_check) === 0) {
                jsonResponse(404, 'Currency not found');
                return;
            }
            $updates[] = "supplier_currency_id = '$val'";
        }
    }

    if (array_key_exists('supplier_term_id', $input)) {
        if ($input['supplier_term_id'] === null || trim((string)$input['supplier_term_id']) === '') {
            $updates[] = "supplier_term_id = NULL";
        } else {
            $val = mysqli_real_escape_string($conn, $input['supplier_term_id']);
            $term_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".payment_term WHERE id = '$val' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($term_check) === 0) {
                jsonResponse(404, 'Payment term not found');
                return;
            }
            $updates[] = "supplier_term_id = '$val'";
        }
    }

    if (array_key_exists('supplier_bank_information', $input)) {
        $val = isset($input['supplier_bank_information']) && trim($input['supplier_bank_information']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['supplier_bank_information'])) . "'"
            : 'NULL';
        $updates[] = "supplier_bank_information = $val";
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

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // BE-MST-07: perubahan field bernilai dicatat before/after (rekening, pajak, mata uang, TOP).
    $audit_fields = ['supplier_name', 'supplier_origin_id', 'supplier_address', 'supplier_phone', 'supplier_pic_name',
        'supplier_pic_contact', 'supplier_currency_id', 'supplier_term_id', 'supplier_bank_information', 'npwp',
        'tax_invoice_name', 'tax_invoice_address'];
    $before = readAuditFields($conn, 'supplier', $raw_supplier_id, $company_id, $audit_fields);
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".supplier SET " . implode(', ', $updates) . " WHERE id = '$supplier_id' AND company_id = '$company_id'");
    $after = readAuditFields($conn, 'supplier', $raw_supplier_id, $company_id, $audit_fields);
    insertAuditLog($conn, $company_id, 'supplier', $raw_supplier_id, 'updated', $username, null, auditFieldDiff($before, $after));
    jsonResponse(200, 'Supplier updated successfully');
}

function deleteSupplier($conn, $supplier_id, $username, $company_id) {
    $raw_supplier_id = (string)$supplier_id;
    $supplier_id     = mysqli_real_escape_string($conn, $supplier_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".supplier WHERE id = '$supplier_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    // R2-BE-104: supplier yang sudah dirujuk dokumen (PO, faktur, pembayaran) tidak boleh dihapus.
    assertMasterNotInUse($conn, 'supplier', 'supplier_id', $raw_supplier_id, 'Supplier');

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".supplier SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$supplier_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'supplier', $raw_supplier_id, 'deleted', $username);
    jsonResponse(200, 'Supplier deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.supplier.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$supplier_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    // BE-GAP-03: import CSV (dry-run dulu) dan pemulihan supplier yang sudah dihapus.
    if ($method === 'POST' && $supplier_id === 'import') {
        if (!userHasPermission($conn, $app_role_id, 'master.supplier.create')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterCsvImport($conn, 'supplier', json_decode(file_get_contents('php://input'), true) ?? [], $company_id, $username);
    } elseif ($method === 'POST' && $supplier_id && route_param(4) === 'restore') {
        if (!userHasPermission($conn, $app_role_id, 'master.supplier.update')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterRestore($conn, 'supplier', $supplier_id, $company_id, $username);
    } elseif ($supplier_id) {
        switch ($method) {
            case 'GET':
                getDetailSupplier($conn, $supplier_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.supplier.update')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSupplier($conn, $supplier_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.supplier.delete')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteSupplier($conn, $supplier_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSuppliers($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.supplier.create')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSupplier($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Throwable $e) {
    handleModuleException($e);
}
