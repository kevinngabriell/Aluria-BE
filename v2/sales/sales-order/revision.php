<?php

// Revisi Sales Order yang Rejected dalam SATU transaksi (FE-PAGE-10, opsi b, 2026-12-23).
// Header, semua item, dan perubahan status ke Menunggu Approval ditulis lewat withDocumentLock(): kunci baris,
// cek status Rejected, lalu commit sekali di akhir. Satu baris gagal = seluruh revisi di-rollback dan
// SO tetap Rejected. Menggantikan urutan lama di FE (update → revise → updateItem).
//
// Body (PUT /api/v2/sales-order/{id}/revision):
//   so_date?, send_date? (YYYY-MM-DD), send_to_address?, notes?,
//   items: [{ id, quantity, unit_price }]   (wajib, semua item yang ditampilkan, kecuali yang dihapus)
//   removed_item_ids?: [id]                 (item yang dihapus, soft delete)
//   Item tanpa id adalah item baru (R2-BE-78): wajib menyebut produk, quantity, unit_price, uom_id,
//   currency_id, dan kurs (sama seperti pembuatan item SO). purchase_order_id opsional.

function reviseSalesOrderWithItems($conn, $sales_order_id, $input, $username, $company_id) {
    // Validasi seluruh input sebelum transaksi dibuka, supaya tidak ada yang tertulis bila ada baris salah.
    $header = [];
    foreach (['so_date', 'send_date'] as $field) {
        if (array_key_exists($field, $input)) {
            $val = (string)$input[$field];
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)
                || !checkdate((int)substr($val, 5, 2), (int)substr($val, 8, 2), (int)substr($val, 0, 4))) {
                jsonResponse(400, "$field must be a valid date (YYYY-MM-DD)");
                return;
            }
            $header[$field] = $val;
        }
    }
    if (array_key_exists('send_to_address', $input)) {
        $val = trim((string)$input['send_to_address']);
        if ($val === '') {
            jsonResponse(400, 'send_to_address cannot be empty');
            return;
        }
        $header['send_to_address'] = $val;
    }

    if (!isset($input['items']) || !is_array($input['items']) || count($input['items']) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }
    $removed = $input['removed_item_ids'] ?? [];
    if (!is_array($removed)) {
        jsonResponse(400, 'removed_item_ids must be an array');
        return;
    }
    // BE-79: nama produk semua item yang punya product_id diambil dalam satu query, bukan satu query per item.
    $batch_pids = [];
    foreach ($input['items'] as $item) {
        if (is_array($item)) {
            $batch_pids[] = $item['product_id'] ?? '';
        }
    }
    $product_names = loadProductNamesByIds($conn, $company_id, $batch_pids);

    $rows = [];
    $seen = [];
    foreach ($input['items'] as $i => $item) {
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
        // R2-BE-17: bila product_id dikirim, nama dan product_id ditulis dari master (tidak boleh berbeda).
        $product = null;
        if ($is_new || array_key_exists('product_id', $item) || array_key_exists('product_name', $item)) {
            $pid_key = strtolower(trim((string)($item['product_id'] ?? '')));
            if ($pid_key !== '') {
                // Produk lewat product_id: cukup dicocokkan dengan hasil batch di atas.
                if (!isset($product_names[$pid_key])) { jsonResponse(404, 'Product not found'); return; }
                $product = ['product_id' => $pid_key, 'product_name' => $product_names[$pid_key]];
            } else {
                $product = resolveDocumentItemProduct($conn, $company_id, null, $item['product_name'] ?? null);
                if ($product === null) { jsonResponse(404, 'Product not found'); return; }
            }
            if ($is_new && $product['product_name'] === '') { jsonResponse(400, "items[$i].product_name is required for a new item"); return; }
        }
        $row = [
            'id'               => $is_new ? null : $item_id,
            'product'          => $product,
            'quantity'         => sqlPositiveDecimal((string)($item['quantity'] ?? ''), "items[$i].quantity"),
            'unit_price'       => sqlDecimal((string)($item['unit_price'] ?? ''), "items[$i].unit_price", false),
            'uom_id'           => null,
            'currency_id'      => null,
            'kurs'             => null,
            'purchase_order_id' => null,
            'po_number'        => null,
        ];
        if ($is_new) {
            foreach (['uom_id', 'currency_id'] as $field) {
                if (trim((string)($item[$field] ?? '')) === '') { jsonResponse(400, "items[$i].$field is required for a new item"); return; }
                $row[$field] = trim((string)$item[$field]);
            }
            // Kurs memakai aturan pembuatan item SO: IDR dipaksa 1, valas wajib kurs > 0.
            $row['kurs'] = documentItemKurs($conn, $row['currency_id'], $item['kurs'] ?? '');
            // BE-67: PO sumber (opsional) harus milik company ini.
            $po_id = trim((string)($item['purchase_order_id'] ?? ''));
            if ($po_id !== '') {
                if (!isTenantRefValid($conn, 'purchase_order', $po_id, $company_id)) { jsonResponse(404, 'Purchase order not found'); return; }
                $used_in_so = findActiveSalesOrderUsingPurchaseOrder($conn, $company_id, $po_id, $sales_order_id);
                if ($used_in_so !== null) { jsonResponse(409, "Purchase order sudah dipakai di Sales Order $used_in_so"); return; }
                $row['purchase_order_id'] = $po_id;
            }
            // Nomor PO manual (dikosongkan bila item memakai PO sumber).
            $row['po_number'] = documentItemPoNumber($item['po_number'] ?? null, $row['purchase_order_id']);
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

    $notes   = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now     = date('Y-m-d H:i:s');
    $id_sql  = mysqli_real_escape_string($conn, $sales_order_id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $user_sql = mysqli_real_escape_string($conn, $username);
    $status_table = APP_SCHEMA . '.sales_status';

    // Hanya SO Rejected yang bisa diedit. Kirim ulang = status Menunggu Approval + notifikasi approver (setelah commit).
    withDocumentLock($conn, APP_SCHEMA . '.sales_order', $status_table, $sales_order_id, $company_id, ['Rejected'], 'Sales order', 'revise',
        function () use ($conn, $sales_order_id, $company_id, $username, $header, $rows, $removed_ids, $notes, $now, $id_sql, $cid_sql, $user_sql, $status_table) {
            $pending_id = getDocumentStatusId($conn, $status_table, 'Menunggu Approval');
            if (!$pending_id) {
                return ['code' => 500, 'message' => 'Sales status "Menunggu Approval" is not configured'];
            }

            // R2-BE-27: nilai lama header dan item, dicatat ke audit_log.changes per item.
            $audit_fields_header = array_keys($header);
            $audit_fields_item   = ['product_id', 'product_name', 'quantity', 'unit_price'];
            $audit_before_header = auditItemSnapshot($conn, APP_SCHEMA . '.sales_order', 'id', $sales_order_id, $audit_fields_header);
            $audit_before_items  = auditItemSnapshot($conn, APP_SCHEMA . '.sales_order_item', 'sales_order_id', $sales_order_id, $audit_fields_item);

            $set = [];
            foreach ($header as $field => $val) {
                $set[] = "$field = '" . mysqli_real_escape_string($conn, $val) . "'";
            }
            $set[] = "status_id = '$pending_id'";
            $set[] = "updated_by = '$user_sql'";
            $set[] = "updated_at = '$now'";
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_order SET " . implode(', ', $set)
                    . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            // Semua item aktif harus terdaftar (diubah atau dihapus); item yang terlewat akan tetap pada angka lama.
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".sales_order_item
                WHERE sales_order_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            $listed = array_merge(array_column(array_filter($rows, fn($r) => $r['id'] !== null), 'id'), array_keys($removed_ids));
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $active_row) {
                if (!in_array($active_row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$active_row['id']}"];
                }
            }

            // Item lama: edit in place (item baru dibuat di langkah berikutnya)
            foreach ($rows as $row) {
                if ($row['id'] === null) {
                    continue;
                }
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_order_item
                    WHERE id = '$item_sql' AND sales_order_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Sales order item {$row['id']} not found"];
                }
                $set_item = [];
                if ($row['product'] !== null) {
                    $set_item[] = "product_name = '" . mysqli_real_escape_string($conn, $row['product']['product_name']) . "'";
                    $set_item[] = "product_id = " . ($row['product']['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product']['product_id']) . "'" : 'NULL');
                }
                $set_item[] = "quantity = {$row['quantity']}";
                $set_item[] = "unit_price = {$row['unit_price']}";
                $set_item[] = "updated_by = '$user_sql'";
                $set_item[] = "updated_at = '$now'";
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_order_item SET " . implode(', ', $set_item)
                        . " WHERE id = '$item_sql' AND sales_order_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // Hapus item (soft delete)
            foreach (array_keys($removed_ids) as $rid) {
                $rid_sql = mysqli_real_escape_string($conn, $rid);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_order_item
                    WHERE id = '$rid_sql' AND sales_order_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Sales order item $rid not found"];
                }
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_order_item
                        SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                        WHERE id = '$rid_sql' AND sales_order_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // Item baru (R2-BE-78): kolom sama dengan pembuatan item SO.
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    continue;
                }
                $new_id   = generateUUID();
                $name_sql = mysqli_real_escape_string($conn, $row['product']['product_name']);
                $pid_sql  = $row['product']['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product']['product_id']) . "'" : 'NULL';
                $po_sql   = $row['purchase_order_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['purchase_order_id']) . "'" : 'NULL';
                if (!mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".sales_order_item
                        (id, sales_order_id, purchase_order_id, po_number, product_id, product_name, quantity, uom_id, currency_id, unit_price, kurs, created_by, created_at)
                        VALUES ('$new_id', '$id_sql', $po_sql, " . ($row['po_number'] !== null ? "'" . mysqli_real_escape_string($conn, $row['po_number']) . "'" : 'NULL') . ", $pid_sql, '$name_sql', {$row['quantity']},
                                '" . mysqli_real_escape_string($conn, $row['uom_id']) . "',
                                '" . mysqli_real_escape_string($conn, $row['currency_id']) . "',
                                {$row['unit_price']}, {$row['kurs']}, '$user_sql', '$now')")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            $audit_changes = json_encode([
                'header' => auditItemChanges($audit_before_header, auditItemSnapshot($conn, APP_SCHEMA . '.sales_order', 'id', $sales_order_id, $audit_fields_header)),
                'items'  => auditItemChanges($audit_before_items, auditItemSnapshot($conn, APP_SCHEMA . '.sales_order_item', 'sales_order_id', $sales_order_id, $audit_fields_item)),
            ], JSON_UNESCAPED_UNICODE);
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'revised', $username, $notes, $audit_changes);
            return [
                'code'         => 200,
                'message'      => 'Sales order revised successfully',
                'after_commit' => fn() => notifySalesOrderPendingApproval($conn, $company_id, $sales_order_id, null, $username),
            ];
        });
}
