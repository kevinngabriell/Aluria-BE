<?php

function assertPurchaseInvoiceBelongsToCompany($conn, $purchase_invoice_id, $company_id): string {
    $purchase_invoice_id = requireSafeIdOrNotFound($purchase_invoice_id, 'Purchase invoice not found');
    $escaped_id = mysqli_real_escape_string($conn, $purchase_invoice_id);
    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_invoice WHERE id = '$escaped_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase invoice not found');
    }
    return $purchase_invoice_id;
}

function getAllPurchaseInvoiceItems($conn, $purchase_invoice_id, $company_id, $params = []) {
    $purchase_invoice_id = assertPurchaseInvoiceBelongsToCompany($conn, $purchase_invoice_id, $company_id);

    $paging = resolveListPaging($params);

    $page   = $paging['page'];

    $limit  = $paging['limit'];

    $offset = $paging['offset'];

    $from   = APP_SCHEMA . ".purchase_invoice_item pii
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pii.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pii.updated_by";
    $result = mysqli_query($conn, "SELECT pii.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pii.purchase_invoice_id = '$purchase_invoice_id' AND pii.deleted_at IS NULL ORDER BY pii.created_at ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_invoice_item pii WHERE pii.purchase_invoice_id = '$purchase_invoice_id' AND pii.deleted_at IS NULL");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Purchase invoice items found', [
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
        jsonResponse(200, 'Purchase invoice items found', [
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

function getDetailPurchaseInvoiceItem($conn, $purchase_invoice_id, $purchase_invoice_item_id, $company_id) {
    $purchase_invoice_id = assertPurchaseInvoiceBelongsToCompany($conn, $purchase_invoice_id, $company_id);

    $purchase_invoice_item_id = mysqli_real_escape_string($conn, $purchase_invoice_item_id);

    $from   = APP_SCHEMA . ".purchase_invoice_item pii
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pii.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pii.updated_by";
    $result = mysqli_query($conn, "SELECT pii.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pii.id = '$purchase_invoice_item_id' AND pii.purchase_invoice_id = '$purchase_invoice_id' AND pii.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase invoice item not found');
        return;
    }

    jsonResponse(200, 'Purchase invoice item found', mysqli_fetch_assoc($result));
}

function updatePurchaseInvoiceItem($conn, $purchase_invoice_id, $purchase_invoice_item_id, $input, $username, $company_id) {
    $updates = [];

    // R2-BE-17: product_id dan nama ditulis bersama dari master. Produk dicari lewat product_id bila dikirim,
    // bila tidak lewat nama. Tanpa keduanya, kolom produk tidak diubah.
    if (isset($input['product_name']) || array_key_exists('product_id', $input)) {
        $product = resolveDocumentItemProduct($conn, $company_id, $input['product_id'] ?? null, $input['product_name'] ?? null);
        if ($product === null) { jsonResponse(404, 'Product not found'); return; }
        if ($product['product_name'] === '') { jsonResponse(400, 'product_name cannot be empty'); return; }
        $updates[] = $product['product_id'] !== null
            ? "product_id = '" . mysqli_real_escape_string($conn, $product['product_id']) . "', product_name = '" . mysqli_real_escape_string($conn, $product['product_name']) . "'"
            : "product_id = NULL, product_name = '" . mysqli_real_escape_string($conn, $product['product_name']) . "'";
    }

    // BE-TRX-17: qty > 0; harga dan kemasan tidak negatif.
    // FE-PAGE-02: vat dan total tidak lagi diterima dari client; dihitung ulang setelah UPDATE.
    $numeric_fields = ['quantity', 'packaging_size', 'unit_price'];
    foreach ($numeric_fields as $field) {
        if (isset($input[$field]) && $input[$field] !== '') {
            if ($field === 'quantity') {
                $value = sqlPositiveDecimal($input[$field], $field);
            } else {
                $value = sqlDecimal($input[$field], $field, !in_array($field, ['packaging_size', 'unit_price'], true));
            }
            $updates[] = "$field = $value";
        }
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    // Kunci dokumen induk: perubahan item hanya boleh saat invoice masih Draft.
    $ppn_type_id = purchaseOrderPpnTypeIdForDoc($conn, 'purchase_invoice', $purchase_invoice_id, $company_id);
    withDocumentLock($conn, APP_SCHEMA . '.purchase_invoice', APP_SCHEMA . '.purchase_status', $purchase_invoice_id, $company_id, ['Draft'], 'Purchase invoice', 'change items',
        function () use ($conn, $purchase_invoice_id, $purchase_invoice_item_id, $updates, $company_id, $ppn_type_id) {
            $item_sql = mysqli_real_escape_string($conn, $purchase_invoice_item_id);
            $pi_sql   = mysqli_real_escape_string($conn, $purchase_invoice_id);

            $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_invoice_item WHERE id = '$item_sql' AND purchase_invoice_id = '$pi_sql' AND deleted_at IS NULL LIMIT 1");
            if (!$check || mysqli_num_rows($check) === 0) {
                return ['code' => 404, 'message' => 'Purchase invoice item not found'];
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice_item SET " . implode(', ', $updates) . " WHERE id = '$item_sql' AND purchase_invoice_id = '$pi_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            recalcPurchaseItemTax($conn, 'purchase_invoice_item', $purchase_invoice_item_id, $ppn_type_id);
            // BE-TRX-16: qty baru tidak boleh melebihi sisa PO.
            assertDocumentLinks($conn, $company_id, 'purchase_invoice', $purchase_invoice_id);
            return ['code' => 200, 'message' => 'Purchase invoice item updated successfully'];
        });
}

$purchase_invoice_item_id = route_param_or_null(5);

if ($purchase_invoice_item_id) {
    switch ($method) {
        case 'GET':
            getDetailPurchaseInvoiceItem($conn, $purchase_invoice_id, $purchase_invoice_item_id, $company_id);
            break;
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updatePurchaseInvoiceItem($conn, $purchase_invoice_id, $purchase_invoice_item_id, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT']);
    }
} else {
    switch ($method) {
        case 'GET':
            getAllPurchaseInvoiceItems($conn, $purchase_invoice_id, $company_id, $_GET);
            break;
        default:
            methodNotAllowed(['GET']);
    }
}
