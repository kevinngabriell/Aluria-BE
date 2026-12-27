<?php
// FE-PAGE-10 (sales, opsi b): revisi atomik Sales Profit Rejected -> Draft.
// Koreksi landed cost per item, lalu status pindah ke Draft, dalam satu withDocumentLock.
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - items wajib berisi SEMUA item aktif, kecuali yang dihapus. Item aktif yang tidak terdaftar ditolak (400).
// - Item yang dihapus didaftarkan di removed_item_ids (soft delete). Item tanpa id adalah item baru (R2-BE-78).
// - Landed cost dihitung ulang dengan resolveProfitItemLandedCost (sama seperti create/update).
//   Pada metode 'manual', landed_cost wajib dikirim dan dipakai apa adanya.

function reviseSalesProfitWithItems($conn, $sales_profit_id, $input, $username, $company_id) {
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

    $method = getLandedCostMethod($conn, $company_id);
    $rows = [];
    $seen = [];
    foreach ($items as $i => $item) {
        if (!is_array($item)) { jsonResponse(400, "items[$i] must be an object"); return; }
        // R2-BE-78: item tanpa id adalah item baru.
        $item_id = trim((string)($item['id'] ?? ''));
        $is_new  = $item_id === '';
        if (!$is_new) {
            if (isset($seen[$item_id])) { jsonResponse(400, "items[$i].id is duplicated"); return; }
            $seen[$item_id] = true;
        }
        // Item baru boleh menaut ke PO (opsional), sama seperti pembuatan Profit.
        $po_id = null;
        if ($is_new && trim((string)($item['purchase_order_id'] ?? '')) !== '') {
            $po_id = trim((string)$item['purchase_order_id']);
            if (!isTenantRefValid($conn, 'purchase_order', $po_id, $company_id)) { jsonResponse(404, 'Purchase order not found'); return; }
        }

        // R2-BE-17: product_id dan nama ditulis bersama dari master. Produk wajib ada, lewat product_id atau nama.
        $product = resolveDocumentItemProduct($conn, $company_id, $item['product_id'] ?? null, $item['product_name'] ?? null);
        if ($product === null) { jsonResponse(404, 'Product not found'); return; }
        if ($product['product_name'] === '') { jsonResponse(400, "items[$i].product_name is required"); return; }
        $landed_raw = $item['landed_cost'] ?? null;
        if ($method === 'manual') {
            if ($landed_raw === null || trim((string)$landed_raw) === '') { jsonResponse(400, "items[$i].landed_cost is required"); return; }
            sqlDecimal((string)$landed_raw, "items[$i].landed_cost");
        }
        $rows[] = [
            'id'           => $is_new ? null : $item_id,
            'product_id'   => $product['product_id'],
            'product_name' => $product['product_name'],
            'quantity'     => sqlPositiveDecimal((string)($item['quantity'] ?? ''), "items[$i].quantity"),
            'price'        => sqlDecimal((string)($item['price'] ?? ''), "items[$i].price"),
            'landed_cost'  => $landed_raw === null ? null : (string)$landed_raw,
            'purchase_order_id' => $po_id,
        ];
    }

    $removed_ids = [];
    foreach ($removed as $i => $rid) {
        $rid = trim((string)$rid);
        if ($rid === '') { jsonResponse(400, "removed_item_ids[$i] cannot be empty"); return; }
        if (isset($seen[$rid])) { jsonResponse(400, "removed_item_ids[$i] is also listed in items"); return; }
        $removed_ids[$rid] = true;
    }

    $notes    = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now      = date('Y-m-d H:i:s');
    $id_sql   = mysqli_real_escape_string($conn, $sales_profit_id);
    $cid_sql  = mysqli_real_escape_string($conn, $company_id);
    $user_sql = mysqli_real_escape_string($conn, $username);
    $status_table = APP_SCHEMA . '.sales_status';

    withDocumentLock($conn, APP_SCHEMA . '.sales_profit', $status_table, $sales_profit_id, $company_id, ['Rejected'], 'Sales profit', 'revise',
        function () use ($conn, $sales_profit_id, $company_id, $username, $rows, $removed_ids, $method, $notes, $now, $id_sql, $cid_sql, $user_sql, $status_table) {
            // BE-27: nilai lama header dan item sebelum revisi, dicatat per item di audit_log.changes.
            $audit_args  = [APP_SCHEMA . '.sales_profit', $sales_profit_id, ['status_id'], APP_SCHEMA . '.sales_profit_item', 'sales_profit_id', ['product_name', 'quantity', 'price', 'landed_cost']];
            $audit_before = auditRevisionSnapshot($conn, ...$audit_args);
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            // Semua item aktif harus terdaftar (diubah atau dihapus)
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".sales_profit_item
                WHERE sales_profit_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            $listed = array_merge(array_column(array_filter($rows, fn($r) => $r['id'] !== null), 'id'), array_keys($removed_ids));
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $row) {
                if (!in_array($row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$row['id']}"];
                }
            }

            $header = dbOne($conn, "SELECT sales_order_id FROM " . APP_SCHEMA . ".sales_profit WHERE id = ? AND company_id = ? LIMIT 1",
                [$sales_profit_id, $company_id]);
            $so_id = $header['sales_order_id'] ?? null;

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit SET status_id = '$draft_id', updated_by = '$user_sql', updated_at = '$now'
                    WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            // Item lama: edit in place (item baru dibuat di langkah berikutnya)
            foreach ($rows as $row) {
                if ($row['id'] === null) {
                    continue;
                }
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT product_id FROM " . APP_SCHEMA . ".sales_profit_item
                    WHERE id = '$item_sql' AND sales_profit_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                $current = $check ? mysqli_fetch_assoc($check) : null;
                if (!$current) {
                    return ['code' => 404, 'message' => "Sales profit item {$row['id']} not found"];
                }

                // Landed cost: manual memakai nilai dari body; selain itu dihitung ulang dari SO/Surat Jalan.
                $landed_cost = resolveProfitItemLandedCost($conn, $company_id, $so_id, $sales_profit_id, [
                    'product_id'   => (string)($row['product_id'] ?? ''),
                    'product_name' => $row['product_name'],
                    'landed_cost'  => $row['landed_cost'],
                ], $method);

                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit_item
                        SET product_id = " . ($row['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product_id']) . "'" : 'NULL') . ",
                            product_name = '" . mysqli_real_escape_string($conn, $row['product_name']) . "',
                            quantity = {$row['quantity']}, price = {$row['price']}, landed_cost = $landed_cost,
                            updated_by = '$user_sql', updated_at = '$now'
                        WHERE id = '$item_sql' AND sales_profit_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // Hapus item (soft delete)
            foreach (array_keys($removed_ids) as $rid) {
                $rid_sql = mysqli_real_escape_string($conn, $rid);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_profit_item
                    WHERE id = '$rid_sql' AND sales_profit_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Sales profit item $rid not found"];
                }
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit_item
                        SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                        WHERE id = '$rid_sql' AND sales_profit_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // Item baru (R2-BE-78): landed cost dihitung seperti pembuatan Profit.
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    continue;
                }
                $new_id       = generateUUID();
                $landed_cost  = resolveProfitItemLandedCost($conn, $company_id, $so_id, $sales_profit_id, [
                    'product_id'   => (string)($row['product_id'] ?? ''),
                    'product_name' => $row['product_name'],
                    'landed_cost'  => $row['landed_cost'],
                ], $method);
                $po_sql       = $row['purchase_order_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['purchase_order_id']) . "'" : 'NULL';
                $pid_sql      = $row['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product_id']) . "'" : 'NULL';
                if (!mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".sales_profit_item
                        (id, sales_profit_id, purchase_order_id, product_name, product_id, quantity, price, landed_cost, created_by, created_at)
                        VALUES ('$new_id', '$id_sql', $po_sql, '" . mysqli_real_escape_string($conn, $row['product_name']) . "', $pid_sql,
                                {$row['quantity']}, {$row['price']}, $landed_cost, '$user_sql', '$now')")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // BE-68: revisi Profit dibatasi qty SO dan pihak yang sama (sama dengan create).
            assertDocumentLinks($conn, $company_id, 'sales_profit', $sales_profit_id);

            insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'revised', $username, $notes,
                auditRevisionChangesJson($audit_before, auditRevisionSnapshot($conn, ...$audit_args)));
            return ['code' => 200, 'message' => 'Sales profit revised successfully'];
        });
}
