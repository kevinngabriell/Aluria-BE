<?php

function assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id): string {
    $purchase_receive_id = requireSafeIdOrNotFound($purchase_receive_id, 'Purchase receive not found');
    $escaped_id = mysqli_real_escape_string($conn, $purchase_receive_id);
    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive WHERE id = '$escaped_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
    }
    return $purchase_receive_id;
}

function getAllPurchaseReceiveItems($conn, $purchase_receive_id, $company_id, $params = []) {
    $purchase_receive_id = assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id);

    $paging = resolveListPaging($params);

    $page   = $paging['page'];

    $limit  = $paging['limit'];

    $offset = $paging['offset'];

    $from   = APP_SCHEMA . ".purchase_receive_item pri
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pri.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pri.updated_by";
    $result = mysqli_query($conn, "SELECT pri.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL ORDER BY pri.created_at ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_receive_item pri WHERE pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $items = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($items as &$item) {
            $item['lots'] = getPurchaseReceiveItemLots($conn, $item['id']);
        }
        unset($item);
        jsonResponse(200, 'Purchase receive items found', [
            'data'       => $items,
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Purchase receive items found', [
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

function getDetailPurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $company_id) {
    $purchase_receive_id = assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id);

    $purchase_receive_item_id = mysqli_real_escape_string($conn, $purchase_receive_item_id);

    $from   = APP_SCHEMA . ".purchase_receive_item pri
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pri.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pri.updated_by";
    $result = mysqli_query($conn, "SELECT pri.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pri.id = '$purchase_receive_item_id' AND pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase receive item not found');
        return;
    }

    $item         = mysqli_fetch_assoc($result);
    $item['lots'] = getPurchaseReceiveItemLots($conn, $item['id']);
    jsonResponse(200, 'Purchase receive item found', $item);
}

function updatePurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $input, $username, $company_id) {
    $updates  = [];
    $has_lots = array_key_exists('lots', $input);

    // R2-BE-17: nama dan product_id ditulis bersama dari master, supaya stok bergerak sesuai produk yang tampil.
    if (isset($input['product_name']) || array_key_exists('product_id', $input)) {
        $product = resolveDocumentItemProduct($conn, $company_id, $input['product_id'] ?? null, $input['product_name'] ?? null);
        if ($product === null) { jsonResponse(404, 'Product not found'); return; }
        if ($product['product_name'] === '') { jsonResponse(400, 'product_name cannot be empty'); return; }
        $updates[] = "product_name = '" . mysqli_real_escape_string($conn, $product['product_name']) . "'";
        $updates[] = "product_id = " . ($product['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $product['product_id']) . "'" : 'NULL');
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

    // BE-71: baris PO item penerimaan diisi ulang bila produk atau purchase_order_item_id diubah.
    if (array_key_exists('purchase_order_item_id', $input) || isset($input['product_name']) || array_key_exists('product_id', $input)) {
        $pr_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT purchase_order_id FROM " . APP_SCHEMA . ".purchase_receive
            WHERE id = '" . mysqli_real_escape_string($conn, $purchase_receive_id) . "' AND company_id = '" . mysqli_real_escape_string($conn, $company_id) . "' AND deleted_at IS NULL LIMIT 1"));
        if (!empty($pr_row['purchase_order_id'])) {
            try {
                $link_id = resolvePurchaseOrderItemIdForReceive(
                    loadPurchaseOrderItemsForLink($conn, $pr_row['purchase_order_id']),
                    $input['purchase_order_item_id'] ?? null,
                    $product['product_id'] ?? null,
                    (string)($product['product_name'] ?? '')
                );
            } catch (BusinessRuleException $e) {
                jsonResponse($e->getCode() ?: 422, $e->getMessage());
                return;
            }
            $updates[] = "purchase_order_item_id = " . ($link_id !== null ? "'" . mysqli_real_escape_string($conn, $link_id) . "'" : 'NULL');
        }
    }

    if (empty($updates) && !$has_lots) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    if (!empty($updates)) {
        $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
        $updates[] = "updated_at = '$now'";
    }

    withDocumentLock($conn, APP_SCHEMA . '.purchase_receive', APP_SCHEMA . '.purchase_status', $purchase_receive_id, $company_id, ['Draft'], 'Purchase receive', 'change items',
        function () use ($conn, $purchase_receive_id, $purchase_receive_item_id, $input, $username, $company_id, $updates, $has_lots, $now) {
            $item_sql = mysqli_real_escape_string($conn, $purchase_receive_item_id);
            $pr_sql   = mysqli_real_escape_string($conn, $purchase_receive_id);
            $user_sql = mysqli_real_escape_string($conn, $username);

            $check = mysqli_query($conn, "SELECT quantity FROM " . APP_SCHEMA . ".purchase_receive_item WHERE id = '$item_sql' AND purchase_receive_id = '$pr_sql' AND deleted_at IS NULL LIMIT 1");
            if (!$check || mysqli_num_rows($check) === 0) {
                return ['code' => 404, 'message' => 'Purchase receive item not found'];
            }
            $current_quantity = mysqli_fetch_assoc($check)['quantity'];

            // BE-TRX-18: quantity berubah tanpa lots membuat jumlah lot tersimpan tidak lagi sama
            // dengan qty item (stok yang masuk mengikuti lot). Karena itu lots wajib dikirim ulang.
            if (!$has_lots && isset($input['quantity']) && $input['quantity'] !== ''
                && bccomp((string)$current_quantity, (string)$input['quantity'], 3) !== 0) {
                return ['code' => 400, 'message' => 'lots wajib dikirim saat quantity diubah, agar jumlah lot sama dengan quantity'];
            }

            // lots must sum to the item's quantity — the new quantity if this call
            // is also correcting it, otherwise the quantity already on record.
            $lot_rows = null;
            if ($has_lots) {
                $effective_quantity = (isset($input['quantity']) && $input['quantity'] !== '') ? $input['quantity'] : $current_quantity;
                try {
                    $lot_rows = validateAndBuildPurchaseReceiveLots($input['lots'], $effective_quantity, 0, isQcHoldEnabledForCompany($conn, $company_id));
                } catch (Exception $e) {
                    return ['code' => 400, 'message' => $e->getMessage()];
                }
            }

            if (!empty($updates) && !mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item SET " . implode(', ', $updates) . " WHERE id = '$item_sql' AND purchase_receive_id = '$pr_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            if (!empty($updates)) {
                recalcPurchaseItemTax($conn, 'purchase_receive_item', $purchase_receive_item_id, purchaseOrderPpnTypeIdForDoc($conn, 'purchase_receive', $purchase_receive_id, $company_id));
            }
            if ($lot_rows !== null) {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item_lot SET deleted_at = '$now'
                        WHERE purchase_receive_item_id = '$item_sql' AND deleted_at IS NULL")) {
                    throw new Exception(mysqli_error($conn));
                }
                insertPurchaseReceiveItemLots($conn, $purchase_receive_item_id, $lot_rows, $username, $now);
            }
            // BE-TRX-16: qty baru tidak boleh melebihi sisa PO.
            assertDocumentLinks($conn, $company_id, 'purchase_receive', $purchase_receive_id);
            return ['code' => 200, 'message' => 'Purchase receive item updated successfully'];
        });
}

$purchase_receive_item_id = route_param_or_null(5);

if ($purchase_receive_item_id) {
    switch ($method) {
        case 'GET':
            getDetailPurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $company_id);
            break;
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updatePurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT']);
    }
} else {
    switch ($method) {
        case 'GET':
            getAllPurchaseReceiveItems($conn, $purchase_receive_id, $company_id, $_GET);
            break;
        default:
            methodNotAllowed(['GET']);
    }
}
