<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/master_import.php'; // BE-GAP-03
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/audit_log.php'; // R2-BE-106: product changes are audited
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../helpers/master_usage.php'; // R2-BE-104: guard pemakaian

function getAllProducts($conn, $company_id, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "p.company_id = '$company_id' AND p.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (p.product_name LIKE '%$search%' OR p.product_code LIKE '%$search%' OR p.hs_code LIKE '%$search%')";
    }

    $from = APP_SCHEMA . ".product p
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = p.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = p.updated_by
            LEFT JOIN " . APP_SCHEMA . ".unit_of_measure uom ON uom.id = p.base_uom_id AND uom.deleted_at IS NULL";

    // base_uom_name: nama satuan dasar (bukan UUID base_uom_id) supaya list menampilkan "KG", "Ton", dst.
    $result       = mysqli_query($conn, "SELECT p.*,
            uom.uom_name AS base_uom_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY p.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".product p WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Products found', [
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

// R2-BE-113: satuan dasar produk (unit_of_measure, master global). NULL bila tidak diisi.
// Mengembalikan SQL literal yang sudah di-escape, atau 'NULL'. Id yang tidak ada ditolak 400.
function productBaseUomSql($conn, $value): string {
    if ($value === null || trim((string)$value) === '') {
        return 'NULL';
    }
    $id  = trim((string)$value);
    $row = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".unit_of_measure WHERE id = ? AND deleted_at IS NULL LIMIT 1", [$id]);
    if (!$row) {
        jsonResponse(400, 'base_uom_id not found');
    }
    return "'" . mysqli_real_escape_string($conn, $id) . "'";
}

// R2-BE-113: harga acuan produk (kolom reference_price, 2 desimal). NULL bila tidak diisi.
function productReferencePriceSql($value): string {
    if ($value === null || $value === '') {
        return 'NULL';
    }
    return bcadd(masterDecimal($value, 'reference_price'), '0', 2);
}

function createProduct($conn, $input, $username, $company_id) {
    $input    = requireMasterInputObject($input);
    masterTextLimits($conn, 'product', $input); // R2-BE-105
    $required = ['product_name'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $product_name = trim(mysqli_real_escape_string($conn, $input['product_name']));

    $product_code_sql = isset($input['product_code']) && trim($input['product_code']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['product_code'])) . "'"
        : 'NULL';
    $product_desc_sql = isset($input['product_desc']) && trim($input['product_desc']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['product_desc'])) . "'"
        : 'NULL';
    $hs_code_sql = isset($input['hs_code']) && trim($input['hs_code']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['hs_code'])) . "'"
        : 'NULL';
    $category_sql        = isset($input['product_category']) && trim((string)$input['product_category']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim((string)$input['product_category'])) . "'"
        : 'NULL';
    $base_uom_sql        = productBaseUomSql($conn, $input['base_uom_id'] ?? null);
    $reference_price_sql = productReferencePriceSql($input['reference_price'] ?? null);

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE company_id = '$company_id' AND product_name = '$product_name' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Product already exists');
        return;
    }

    if ($product_code_sql !== 'NULL') {
        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE company_id = '$company_id' AND product_code = $product_code_sql AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Product code already exists');
            return;
        }
    }

    $product_id = generateUUID();
    $now        = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".product (id, company_id, product_name, product_code, product_desc, hs_code, product_category, base_uom_id, reference_price, created_by, created_at)
            VALUES ('$product_id', '$company_id', '$product_name', $product_code_sql, $product_desc_sql, $hs_code_sql, $category_sql, $base_uom_sql, $reference_price_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    // Product changes are audited (R2-BE-106). Stock policy depends on products, so every change must be traceable.
    insertAuditLog($conn, $company_id, 'product', $product_id, 'create', $username, null,
        json_encode($input, JSON_UNESCAPED_UNICODE));
    jsonResponse(201, 'Product created successfully', ['product_id' => $product_id]);
}

function getDetailProduct($conn, $product_id, $company_id) {
    $product_id = mysqli_real_escape_string($conn, $product_id);

    $from   = APP_SCHEMA . ".product p
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = p.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = p.updated_by";
    $result = mysqli_query($conn, "SELECT p.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE p.id = '$product_id' AND p.company_id = '$company_id' AND p.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Product not found');
        return;
    }

    jsonResponse(200, 'Product found', mysqli_fetch_assoc($result));
}

function updateProduct($conn, $product_id, $input, $username, $company_id) {
    $input      = requireMasterInputObject($input);
    masterTextLimits($conn, 'product', $input); // R2-BE-105
    $product_id = mysqli_real_escape_string($conn, $product_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE id = '$product_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Product not found');
        return;
    }

    // R2-BE-106: old values are read before the update, so the audit row holds from/to.
    $audit_fields = ['product_name', 'product_code', 'product_desc', 'hs_code', 'product_category', 'base_uom_id', 'reference_price'];
    $before       = readAuditFields($conn, 'product', $product_id, $company_id, $audit_fields);
    $updates = [];

    if (isset($input['product_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['product_name']));
        if ($val === '') { jsonResponse(400, 'product_name cannot be empty'); return; }
        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE company_id = '$company_id' AND product_name = '$val' AND id != '$product_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Product already exists');
            return;
        }
        $updates[] = "product_name = '$val'";
    }

    if (array_key_exists('product_code', $input)) {
        $val = isset($input['product_code']) && trim($input['product_code']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['product_code'])) . "'"
            : 'NULL';
        if ($val !== 'NULL') {
            $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE company_id = '$company_id' AND product_code = $val AND id != '$product_id' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($dup) > 0) {
                jsonResponse(409, 'Product code already exists');
                return;
            }
        }
        $updates[] = "product_code = $val";
    }

    if (array_key_exists('product_desc', $input)) {
        $val = isset($input['product_desc']) && trim($input['product_desc']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['product_desc'])) . "'"
            : 'NULL';
        $updates[] = "product_desc = $val";
    }

    if (array_key_exists('hs_code', $input)) {
        $val = isset($input['hs_code']) && trim($input['hs_code']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['hs_code'])) . "'"
            : 'NULL';
        $updates[] = "hs_code = $val";
    }

    // R2-BE-113: kategori, satuan dasar, dan harga acuan.
    if (array_key_exists('product_category', $input)) {
        $val = isset($input['product_category']) && trim((string)$input['product_category']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim((string)$input['product_category'])) . "'"
            : 'NULL';
        $updates[] = "product_category = $val";
    }
    if (array_key_exists('base_uom_id', $input)) {
        $updates[] = 'base_uom_id = ' . productBaseUomSql($conn, $input['base_uom_id']);
    }
    if (array_key_exists('reference_price', $input)) {
        $updates[] = 'reference_price = ' . productReferencePriceSql($input['reference_price']);
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".product SET " . implode(', ', $updates) . " WHERE id = '$product_id' AND company_id = '$company_id'");
    $after = readAuditFields($conn, 'product', $product_id, $company_id, $audit_fields);
    insertAuditLog($conn, $company_id, 'product', $product_id, 'update', $username, null, auditFieldDiff($before, $after));
    jsonResponse(200, 'Product updated successfully');
}

function deleteProduct($conn, $product_id, $username, $company_id) {
    $raw_product_id = (string)$product_id; // R2-BE-104: rujukan dicek dengan nilai mentah
    $product_id = mysqli_real_escape_string($conn, $product_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE id = '$product_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Product not found');
        return;
    }

    // R2-BE-104: produk yang sudah punya dokumen atau saldo stok tidak boleh dihapus.
    assertMasterNotInUse($conn, 'product', 'product_id', $raw_product_id, 'Produk');

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".product SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$product_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'product', $product_id, 'delete', $username);
    jsonResponse(200, 'Product deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.product.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$product_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    // BE-GAP-03: import CSV (dry-run dulu) dan pemulihan data yang dihapus.
    if ($method === 'POST' && $product_id === 'import') {
        if (!userHasPermission($conn, $app_role_id, 'master.product.create')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterCsvImport($conn, 'product', json_decode(file_get_contents('php://input'), true) ?? [], $company_id, $username);
    } elseif ($method === 'POST' && $product_id && route_param(4) === 'restore') {
        if (!userHasPermission($conn, $app_role_id, 'master.product.update')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterRestore($conn, 'product', $product_id, $company_id, $username);
    } elseif ($product_id) {
        switch ($method) {
            case 'GET':
                getDetailProduct($conn, $product_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.product.update')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateProduct($conn, $product_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.product.delete')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteProduct($conn, $product_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllProducts($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.product.create')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createProduct($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Throwable $e) {
    handleModuleException($e);
}
