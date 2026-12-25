<?php

function assertPurchaseOrderBelongsToCompany($conn, $purchase_order_id, $company_id): string {
    $purchase_order_id = requireSafeIdOrNotFound($purchase_order_id, 'Purchase order not found');
    $escaped_id = mysqli_real_escape_string($conn, $purchase_order_id);
    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_order WHERE id = '$escaped_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase order not found');
    }
    return $purchase_order_id;
}

function getAllPurchaseOrderItems($conn, $purchase_order_id, $company_id, $params = []) {
    $purchase_order_id = assertPurchaseOrderBelongsToCompany($conn, $purchase_order_id, $company_id);

    $paging = resolveListPaging($params);

    $page   = $paging['page'];

    $limit  = $paging['limit'];

    $offset = $paging['offset'];

    $from   = APP_SCHEMA . ".purchase_order_item poi
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = poi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = poi.updated_by";
    $result = mysqli_query($conn, "SELECT poi.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE poi.purchase_order_id = '$purchase_order_id' AND poi.deleted_at IS NULL ORDER BY poi.created_at ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_order_item poi WHERE poi.purchase_order_id = '$purchase_order_id' AND poi.deleted_at IS NULL");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Purchase order items found', [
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
        jsonResponse(200, 'Purchase order items found', [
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

function createPurchaseOrderItem($conn, $purchase_order_id, $input, $username, $company_id) {
    $required = ['product_name', 'quantity', 'packaging_size', 'unit_price'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $product_name   = trim(mysqli_real_escape_string($conn, $input['product_name']));
    $quantity       = sqlPositiveDecimal($input['quantity'], 'quantity');
    $packaging_size = sqlDecimal($input['packaging_size'], 'packaging_size');
    $unit_price     = sqlDecimal($input['unit_price'], 'unit_price', false);
    // FE-PAGE-02: vat/total dihitung server dari ppn_type PO. Nilai vat/total dari client diabaikan.
    $line_amounts = purchaseLineAmounts($conn, purchaseOrderPpnTypeIdForDoc($conn, 'purchase_order', $purchase_order_id, $company_id), $quantity, $unit_price);
    $vat          = $line_amounts['vat'];
    $total        = $line_amounts['total'];
    // BE-66: product_id divalidasi ke master produk company dan disimpan. Nama item mengikuti master.
    $product      = documentItemProduct($conn, $company_id, $input['product_id'] ?? null);
    $product_id_sql = $product['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $product['product_id']) . "'" : 'NULL';
    if ($product['product_name'] !== null) {
        $product_name = mysqli_real_escape_string($conn, $product['product_name']);
    }

    $item_id = generateUUID();
    $now     = date('Y-m-d H:i:s');

    // Item hanya boleh ditambah saat PO masih Draft (dikunci lewat dokumen induk).
    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', APP_SCHEMA . '.purchase_status', $purchase_order_id, $company_id, ['Draft'], 'Purchase order', 'add items to',
        function () use ($conn, $purchase_order_id, $product_id_sql, $product_name, $quantity, $packaging_size, $unit_price, $vat, $total, $item_id, $now, $username) {
            $po_sql   = mysqli_real_escape_string($conn, $purchase_order_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_order_item
                    (id, purchase_order_id, product_name, product_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                    VALUES ('$item_id', '$po_sql', '$product_name', $product_id_sql, $quantity, $packaging_size, $unit_price, $vat, $total, '$user_sql', '$now')";
            if (!mysqli_query($conn, $sql)) {
                throw new Exception(mysqli_error($conn));
            }
            return ['code' => 201, 'message' => 'Purchase order item created successfully', 'data' => ['purchase_order_item_id' => $item_id]];
        });
}

function getDetailPurchaseOrderItem($conn, $purchase_order_id, $purchase_order_item_id, $company_id) {
    $purchase_order_id = assertPurchaseOrderBelongsToCompany($conn, $purchase_order_id, $company_id);

    $purchase_order_item_id = mysqli_real_escape_string($conn, $purchase_order_item_id);

    $from   = APP_SCHEMA . ".purchase_order_item poi
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = poi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = poi.updated_by";
    $result = mysqli_query($conn, "SELECT poi.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE poi.id = '$purchase_order_item_id' AND poi.purchase_order_id = '$purchase_order_id' AND poi.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase order item not found');
        return;
    }

    jsonResponse(200, 'Purchase order item found', mysqli_fetch_assoc($result));
}

function updatePurchaseOrderItem($conn, $purchase_order_id, $purchase_order_item_id, $input, $username, $company_id) {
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

    // FE-PAGE-02: vat dan total tidak lagi diterima dari client; dihitung ulang setelah UPDATE.
    // BE-65: qty > 0 dan harga tidak negatif, sama dengan POST.
    if (isset($input['quantity']) && $input['quantity'] !== '') {
        $updates[] = "quantity = " . sqlPositiveDecimal($input['quantity'], 'quantity');
    }
    if (isset($input['unit_price']) && $input['unit_price'] !== '') {
        $updates[] = "unit_price = " . sqlDecimal($input['unit_price'], 'unit_price', false);
    }
    if (isset($input['packaging_size']) && $input['packaging_size'] !== '') {
        $updates[] = "packaging_size = " . sqlDecimal($input['packaging_size'], 'packaging_size');
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    $ppn_type_id = purchaseOrderPpnTypeIdForDoc($conn, 'purchase_order', $purchase_order_id, $company_id);
    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', APP_SCHEMA . '.purchase_status', $purchase_order_id, $company_id, ['Draft'], 'Purchase order', 'change items',
        function () use ($conn, $purchase_order_id, $purchase_order_item_id, $updates, $ppn_type_id) {
            $item_sql = mysqli_real_escape_string($conn, $purchase_order_item_id);
            $po_sql   = mysqli_real_escape_string($conn, $purchase_order_id);

            $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_order_item WHERE id = '$item_sql' AND purchase_order_id = '$po_sql' AND deleted_at IS NULL LIMIT 1");
            if (!$check || mysqli_num_rows($check) === 0) {
                return ['code' => 404, 'message' => 'Purchase order item not found'];
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order_item SET " . implode(', ', $updates) . " WHERE id = '$item_sql' AND purchase_order_id = '$po_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            recalcPurchaseItemTax($conn, 'purchase_order_item', $purchase_order_item_id, $ppn_type_id);
            return ['code' => 200, 'message' => 'Purchase order item updated successfully'];
        });
}

function deletePurchaseOrderItem($conn, $purchase_order_id, $purchase_order_item_id, $username, $company_id) {
    $now = date('Y-m-d H:i:s');

    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', APP_SCHEMA . '.purchase_status', $purchase_order_id, $company_id, ['Draft'], 'Purchase order', 'delete items of',
        function () use ($conn, $purchase_order_id, $purchase_order_item_id, $username, $now) {
            $item_sql = mysqli_real_escape_string($conn, $purchase_order_item_id);
            $po_sql   = mysqli_real_escape_string($conn, $purchase_order_id);
            $user_sql = mysqli_real_escape_string($conn, $username);

            $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_order_item WHERE id = '$item_sql' AND purchase_order_id = '$po_sql' AND deleted_at IS NULL LIMIT 1");
            if (!$check || mysqli_num_rows($check) === 0) {
                return ['code' => 404, 'message' => 'Purchase order item not found'];
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order_item SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$item_sql' AND purchase_order_id = '$po_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            return ['code' => 200, 'message' => 'Purchase order item deleted successfully'];
        });
}

$purchase_order_item_id = route_param_or_null(5);

if ($purchase_order_item_id) {
    switch ($method) {
        case 'GET':
            getDetailPurchaseOrderItem($conn, $purchase_order_id, $purchase_order_item_id, $company_id);
            break;
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updatePurchaseOrderItem($conn, $purchase_order_id, $purchase_order_item_id, $input, $username, $company_id);
            break;
        case 'DELETE':
            deletePurchaseOrderItem($conn, $purchase_order_id, $purchase_order_item_id, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT', 'DELETE']);
    }
} else {
    switch ($method) {
        case 'GET':
            getAllPurchaseOrderItems($conn, $purchase_order_id, $company_id, $_GET);
            break;
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            createPurchaseOrderItem($conn, $purchase_order_id, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'POST']);
    }
}
