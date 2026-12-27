<?php
// FE-PAGE-10 (purchase, opsi b): revisi atomik Purchase Order Rejected -> Draft.
// Dipakai Purchase Order Local dan Import (tabel purchase_order yang sama). Header, edit item,
// hapus item, dan perubahan status ditulis dalam SATU withDocumentLock: bila salah satu langkah
// gagal, tidak ada yang tersimpan dan dokumen tetap Rejected.
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - Field header bersifat opsional; yang dikirim saja yang diubah dan divalidasi.
// - items wajib berisi SEMUA item aktif (diubah). Item yang dihapus didaftarkan di removed_item_ids.
//   Item aktif yang tidak terdaftar di keduanya ditolak (400), supaya tidak ada item yang terlewat.
// - Item tanpa id adalah item baru (R2-BE-78): wajib menyebut produk, packaging_size, quantity, dan unit_price.
//   Vat dan total-nya dihitung dari ppn_type PO, sama seperti createPurchaseOrderItem.
// - Vat dan total item dihitung ulang server-side (FE-PAGE-02).

function revisePurchaseOrderWithItems($conn, $purchase_order_id, $input, $username, $company_id) {
    // ---- Validasi header (sebelum transaksi dibuka) ----
    $header = [];

    $ref_fields = ['supplier_id', 'shipment_period_id', 'payment_method_id', 'term_id', 'origin_id', 'currency_id'];
    foreach ($ref_fields as $field) {
        if (array_key_exists($field, $input)) {
            $val = trim((string)$input[$field]);
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $header[$field] = $val;
        }
    }
    // BE-TRX-15: supplier harus milik company ini.
    if (isset($header['supplier_id']) && !isTenantRefValid($conn, 'supplier', $header['supplier_id'], $company_id)) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    if (array_key_exists('po_date', $input)) {
        $header['po_date'] = sqlDate($input['po_date'], 'po_date');
    }
    // eta_date opsional: string kosong mengosongkan nilai (sama seperti update).
    if (array_key_exists('eta_date', $input)) {
        $header['eta_date'] = trim((string)$input['eta_date']) === '' ? null : sqlDate($input['eta_date'], 'eta_date');
    }
    foreach (['shipping_marks', 'remarks'] as $field) {
        if (array_key_exists($field, $input)) {
            $val = trim((string)$input[$field]);
            $header[$field] = $val === '' ? null : $val;
        }
    }

    // ---- Validasi item ----
    $items = $input['items'] ?? null;
    if (!is_array($items) || count($items) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }
    $removed = $input['removed_item_ids'] ?? [];
    if (!is_array($removed)) {
        jsonResponse(400, 'removed_item_ids must be an array');
        return;
    }

    $rows = [];
    $seen = [];
    foreach ($items as $i => $item) {
        if (!is_array($item)) { jsonResponse(400, "items[$i] must be an object"); return; }
        // R2-BE-78: item tanpa id adalah item baru.
        $item_id = trim((string)($item['id'] ?? ''));
        $is_new  = $item_id === '';
        if (!$is_new) {
            if (isset($seen[$item_id])) {
                jsonResponse(400, "items[$i].id is duplicated");
                return;
            }
            $seen[$item_id] = true;
        }

        // R2-BE-17: product_id dan nama ditulis bersama dari master. Produk dicari lewat product_id bila dikirim,
        // bila tidak lewat nama. Dengan begitu id dan nama tidak pernah berbeda di satu baris.
        $product = null;
        if ($is_new || array_key_exists('product_name', $item) || array_key_exists('product_id', $item)) {
            $product = resolveDocumentItemProduct($conn, $company_id, $item['product_id'] ?? null, $item['product_name'] ?? null);
            if ($product === null) { jsonResponse(404, 'Product not found'); return; }
            if ($product['product_name'] === '') { jsonResponse(400, "items[$i].product_name cannot be empty"); return; }
        }
        $row = [
            'id'             => $is_new ? null : $item_id,
            'product'        => $product,
            'quantity'       => sqlPositiveDecimal((string)($item['quantity'] ?? ''), "items[$i].quantity"),
            'unit_price'     => sqlDecimal((string)($item['unit_price'] ?? ''), "items[$i].unit_price", false),
            'packaging_size' => null,
        ];
        if ($is_new) {
            $row['packaging_size'] = sqlDecimal((string)($item['packaging_size'] ?? ''), "items[$i].packaging_size");
        }
        $rows[] = $row;
    }

    $removed_ids = [];
    foreach ($removed as $i => $rid) {
        $rid = trim((string)$rid);
        if ($rid === '') { jsonResponse(400, "removed_item_ids[$i] cannot be empty"); return; }
        if (isset($seen[$rid])) { jsonResponse(400, "removed_item_ids[$i] is also listed in items"); return; }
        $removed_ids[$rid] = true;
    }

    // ---- Transaksi tunggal ----
    $notes        = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now          = date('Y-m-d H:i:s');
    $id_sql       = mysqli_real_escape_string($conn, $purchase_order_id);
    $cid_sql      = mysqli_real_escape_string($conn, $company_id);
    $user_sql     = mysqli_real_escape_string($conn, $username);
    $status_table = APP_SCHEMA . '.purchase_status';
    $ppn_type_id  = purchaseOrderPpnTypeIdForDoc($conn, 'purchase_order', $purchase_order_id, $company_id);

    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', $status_table, $purchase_order_id, $company_id, ['Rejected'], 'Purchase order', 'revise',
        function () use ($conn, $purchase_order_id, $company_id, $username, $header, $rows, $removed_ids, $notes, $now, $id_sql, $cid_sql, $user_sql, $status_table, $ppn_type_id) {
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            // R2-BE-27: nilai lama header dan item, dicatat ke audit_log.changes per item.
            $audit_fields_header = array_keys($header);
            $audit_fields_item   = ['product_id', 'product_name', 'quantity', 'unit_price'];
            $audit_before_header = auditItemSnapshot($conn, APP_SCHEMA . '.purchase_order', 'id', $purchase_order_id, $audit_fields_header);
            $audit_before_items  = auditItemSnapshot($conn, APP_SCHEMA . '.purchase_order_item', 'purchase_order_id', $purchase_order_id, $audit_fields_item);

            // 1. Header + status Draft
            $set = [];
            foreach ($header as $field => $val) {
                $set[] = $val === null ? "$field = NULL" : "$field = '" . mysqli_real_escape_string($conn, (string)$val) . "'";
            }
            $set[] = "status_id = '$draft_id'";
            $set[] = "updated_by = '$user_sql'";
            $set[] = "updated_at = '$now'";
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order SET " . implode(', ', $set)
                    . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            // 2. Semua item aktif harus terdaftar (diubah atau dihapus)
            $listed = array_merge(array_column($rows, 'id'), array_keys($removed_ids));
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".purchase_order_item
                WHERE purchase_order_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $row) {
                if (!in_array($row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$row['id']}"];
                }
            }

            // 3. Edit item (item baru dibuat di langkah 5)
            foreach ($rows as $row) {
                if ($row['id'] === null) {
                    continue;
                }
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_order_item
                    WHERE id = '$item_sql' AND purchase_order_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Purchase order item {$row['id']} not found"];
                }
                $item_set = [];
                if ($row['product'] !== null) {
                    $item_set[] = $row['product']['product_id'] !== null
                        ? "product_id = '" . mysqli_real_escape_string($conn, $row['product']['product_id']) . "'"
                        : "product_id = NULL";
                    $item_set[] = "product_name = '" . mysqli_real_escape_string($conn, $row['product']['product_name']) . "'";
                }
                $item_set[] = "quantity = {$row['quantity']}";
                $item_set[] = "unit_price = {$row['unit_price']}";
                $item_set[] = "updated_by = '$user_sql'";
                $item_set[] = "updated_at = '$now'";
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order_item SET " . implode(', ', $item_set)
                        . " WHERE id = '$item_sql' AND purchase_order_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
                recalcPurchaseItemTax($conn, 'purchase_order_item', $row['id'], $ppn_type_id,
                    ['quantity' => $row['quantity'], 'unit_price' => $row['unit_price']]);
            }

            // 4. Hapus item (soft delete, seperti deletePurchaseOrderItem)
            foreach (array_keys($removed_ids) as $rid) {
                $item_sql = mysqli_real_escape_string($conn, $rid);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_order_item
                    WHERE id = '$item_sql' AND purchase_order_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Purchase order item $rid not found"];
                }
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order_item
                        SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                        WHERE id = '$item_sql' AND purchase_order_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // 5. Item baru (R2-BE-78): vat dan total dari ppn_type PO, sama seperti createPurchaseOrderItem.
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    continue;
                }
                $amounts  = purchaseLineAmounts($conn, $ppn_type_id, $row['quantity'], $row['unit_price']);
                $new_id   = generateUUID();
                $name_sql = mysqli_real_escape_string($conn, $row['product']['product_name']);
                $pid_sql  = $row['product']['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product']['product_id']) . "'" : 'NULL';
                if (!mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".purchase_order_item
                        (id, purchase_order_id, product_name, product_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                        VALUES ('$new_id', '$id_sql', '$name_sql', $pid_sql, {$row['quantity']}, {$row['packaging_size']}, {$row['unit_price']},
                                '{$amounts['vat']}', '{$amounts['total']}', '$user_sql', '$now')")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            $audit_changes = json_encode([
                'header' => auditItemChanges($audit_before_header, auditItemSnapshot($conn, APP_SCHEMA . '.purchase_order', 'id', $purchase_order_id, $audit_fields_header)),
                'items'  => auditItemChanges($audit_before_items, auditItemSnapshot($conn, APP_SCHEMA . '.purchase_order_item', 'purchase_order_id', $purchase_order_id, $audit_fields_item)),
            ], JSON_UNESCAPED_UNICODE);
            insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'revised', $username, $notes, $audit_changes);
            return ['code' => 200, 'message' => 'Purchase order revised successfully'];
        });
}
