<?php
// FE-PAGE-10 (purchase, opsi b): revisi atomik Purchase Receive Rejected -> Draft.
// Header, edit item (qty/harga/nama), lot, dan status ditulis dalam satu withDocumentLock.
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - Field header opsional; yang dikirim saja yang diubah dan divalidasi.
// - items wajib berisi SEMUA item aktif yang tidak dihapus. Item aktif yang tidak terdaftar ditolak (400).
// - Item tanpa id adalah item baru (R2-BE-78): wajib menyebut produk, packaging_size, qty, dan harga.
//   Lot-nya ikut dibuat (lots opsional, sama seperti create).
// - Item yang dihapus didaftarkan di removed_item_ids (soft delete, beserta lotnya).
// - Mengubah quantity wajib disertai `lots` (BE-TRX-18): jumlah lot harus sama dengan quantity.
//   `lots` opsional bila quantity tidak berubah; bila dikirim, lot lama diganti.
// - kurs (R2-BE-78) opsional. IDR dipaksa 1, valas mengikuti aturan create.
// - Qty baru tidak boleh melebihi sisa PO (BE-TRX-16, assertDocumentLinks).
// - Vat dan total item dihitung ulang server-side (FE-PAGE-02).

function revisePurchaseReceiveWithItems($conn, $purchase_receive_id, $input, $username, $company_id) {
    // ---- Validasi header ----
    $header = [];
    if (array_key_exists('ship_via_id', $input)) {
        $val = trim((string)$input['ship_via_id']);
        if ($val === '') { jsonResponse(400, 'ship_via_id cannot be empty'); return; }
        $header['ship_via_id'] = $val;
    }
    foreach (['receiving_date', 'ship_date'] as $field) {
        if (array_key_exists($field, $input)) {
            $header[$field] = sqlDate($input[$field], $field);
        }
    }

    // R2-BE-78: kurs penerimaan. Ditulis sebagai ekspresi SQL (angka atau NULL), bukan string ber-kutip.
    $kurs_expr = null;
    if (array_key_exists('kurs', $input)) {
        try {
            $kurs_expr = fxKursSqlForCurrency(purchaseReceiveCurrencyCodeForDoc($conn, $company_id, $purchase_receive_id), $input['kurs']);
        } catch (Exception $e) {
            jsonResponse(400, $e->getMessage());
            return;
        }
    }

    // Lokasi gudang (opsional, sama seperti create). '' = kosongkan. Diisi berarti lokasi harus milik perusahaan ini.
    $location_sql = null; // null: tidak diubah; selain itu ekspresi SQL ('NULL' atau id ber-kutip)
    if (array_key_exists('location_id', $input)) {
        $val = trim((string)$input['location_id']);
        if ($val === '') {
            $location_sql = 'NULL';
        } else {
            $loc = mysqli_real_escape_string($conn, $val);
            $cid = mysqli_real_escape_string($conn, $company_id);
            $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$loc' AND company_id = '$cid' AND deleted_at IS NULL LIMIT 1");
            if (!$location_check || mysqli_num_rows($location_check) === 0) {
                jsonResponse(404, 'Warehouse location not found');
                return;
            }
            $location_sql = "'$loc'";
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

    $qc_hold_enabled = isQcHoldEnabledForCompany($conn, $company_id);
    $rows = [];
    $seen = [];
    $po_item_rows = null; // dimuat sekali, hanya bila ada item baru
    foreach ($items as $i => $item) {
        if (!is_array($item)) { jsonResponse(400, "items[$i] must be an object"); return; }
        // R2-BE-78: item tanpa id adalah item baru.
        $item_id = trim((string)($item['id'] ?? ''));
        $is_new  = $item_id === '';
        if (!$is_new) {
            if (isset($seen[$item_id])) { jsonResponse(400, "items[$i].id is duplicated"); return; }
            $seen[$item_id] = true;
        }

        // R2-BE-17: product_id dan product_name ditulis bersama dari master, tidak boleh berbeda.
        $product_name = null;
        $product_id   = null;
        if (array_key_exists('product_name', $item) || array_key_exists('product_id', $item)) {
            $product = resolveDocumentItemProduct($conn, $company_id, $item['product_id'] ?? null, $item['product_name'] ?? null);
            if ($product === null) { jsonResponse(404, 'Product not found'); return; }
            if ($product['product_name'] === '') { jsonResponse(400, "items[$i].product_name cannot be empty"); return; }
            $product_name = $product['product_name'];
            $product_id   = $product['product_id'];
        }
        if ($is_new && $product_name === null) {
            jsonResponse(400, "items[$i].product_name is required for a new item");
            return;
        }
        $lots = null;
        if (array_key_exists('lots', $item) && $item['lots'] !== null) {
            if (!is_array($item['lots'])) { jsonResponse(400, "items[$i].lots must be an array"); return; }
            $lots = $item['lots'];
        }

        $row = [
            'id'           => $is_new ? null : $item_id,
            'product_name' => $product_name,
            'product_id'   => $product_id,
            'quantity'     => sqlPositiveDecimal((string)($item['quantity'] ?? ''), "items[$i].quantity"),
            'unit_price'   => sqlDecimal((string)($item['unit_price'] ?? ''), "items[$i].unit_price", false),
            'lots'         => $lots,
            'packaging_size' => null,
            'po_item_id'   => null,
        ];
        if ($is_new) {
            $row['packaging_size'] = sqlDecimal((string)($item['packaging_size'] ?? ''), "items[$i].packaging_size");
            // Baris PO yang dituju item baru. Dimuat sekali dari PO induk penerimaan.
            if ($po_item_rows === null) {
                $parent = dbOne($conn, "SELECT purchase_order_id FROM " . APP_SCHEMA . ".purchase_receive
                    WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$purchase_receive_id, $company_id]);
                if (!$parent) { jsonResponse(404, 'Purchase receive not found'); return; }
                $po_item_rows = loadPurchaseOrderItemsForLink($conn, (string)$parent['purchase_order_id']);
            }
            try {
                $row['po_item_id'] = resolvePurchaseOrderItemIdForReceive($po_item_rows,
                    $item['purchase_order_item_id'] ?? null, $product_id, (string)$product_name);
            } catch (BusinessRuleException $e) {
                jsonResponse($e->getCode() ?: 422, $e->getMessage());
                return;
            }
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
    $id_sql       = mysqli_real_escape_string($conn, $purchase_receive_id);
    $cid_sql      = mysqli_real_escape_string($conn, $company_id);
    $user_sql     = mysqli_real_escape_string($conn, $username);
    $status_table = APP_SCHEMA . '.purchase_status';
    $ppn_type_id  = purchaseOrderPpnTypeIdForDoc($conn, 'purchase_receive', $purchase_receive_id, $company_id);

    withDocumentLock($conn, APP_SCHEMA . '.purchase_receive', $status_table, $purchase_receive_id, $company_id, ['Rejected'], 'Purchase receive', 'revise',
        function () use ($conn, $purchase_receive_id, $company_id, $username, $header, $rows, $removed_ids, $kurs_expr, $location_sql, $qc_hold_enabled, $notes, $now, $id_sql, $cid_sql, $user_sql, $status_table, $ppn_type_id) {
            // BE-27: nilai lama header dan item sebelum revisi, dicatat per item di audit_log.changes.
            $audit_args  = [APP_SCHEMA . '.purchase_receive', $purchase_receive_id, ['ship_via_id', 'receiving_date', 'ship_date', 'location_id'], APP_SCHEMA . '.purchase_receive_item', 'purchase_receive_id', ['product_id', 'product_name', 'quantity', 'unit_price', 'packaging_size']];
            $audit_before = auditRevisionSnapshot($conn, ...$audit_args);
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            // 1. Header + kurs + status Draft
            $set = [];
            foreach ($header as $field => $val) {
                $set[] = "$field = '" . mysqli_real_escape_string($conn, (string)$val) . "'";
            }
            if ($kurs_expr !== null) {
                $set[] = "kurs = $kurs_expr";
            }
            if ($location_sql !== null) {
                $set[] = "location_id = $location_sql";
            }
            $set[] = "status_id = '$draft_id'";
            $set[] = "updated_by = '$user_sql'";
            $set[] = "updated_at = '$now'";
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive SET " . implode(', ', $set)
                    . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            // 2. Semua item aktif harus terdaftar (diubah atau dihapus)
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".purchase_receive_item
                WHERE purchase_receive_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            $listed = array_merge(array_column(array_filter($rows, fn($r) => $r['id'] !== null), 'id'), array_keys($removed_ids));
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $row) {
                if (!in_array($row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$row['id']}"];
                }
            }

            // 3. Edit item + lot (item lama)
            foreach ($rows as $row) {
                if ($row['id'] === null) {
                    continue; // item baru, dibuat di langkah 5
                }
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT quantity FROM " . APP_SCHEMA . ".purchase_receive_item
                    WHERE id = '$item_sql' AND purchase_receive_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                $current = $check ? mysqli_fetch_assoc($check) : null;
                if (!$current) {
                    return ['code' => 404, 'message' => "Purchase receive item {$row['id']} not found"];
                }

                // BE-TRX-18: quantity berubah wajib disertai lot yang jumlahnya sama dengan quantity.
                $qty_changed = bccomp((string)$current['quantity'], $row['quantity'], 3) !== 0;
                if ($qty_changed && $row['lots'] === null) {
                    return ['code' => 400, 'message' => 'lots wajib dikirim saat quantity diubah, agar jumlah lot sama dengan quantity'];
                }

                $lot_rows = null;
                if ($row['lots'] !== null) {
                    try {
                        $lot_rows = validateAndBuildPurchaseReceiveLots($row['lots'], $row['quantity'], 0, $qc_hold_enabled);
                    } catch (Exception $e) {
                        return ['code' => 400, 'message' => $e->getMessage()];
                    }
                }

                $item_set = [];
                if ($row['product_name'] !== null) {
                    $item_set[] = "product_name = '" . mysqli_real_escape_string($conn, $row['product_name']) . "'";
                    $item_set[] = "product_id = " . ($row['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product_id']) . "'" : 'NULL');
                }
                $item_set[] = "quantity = {$row['quantity']}";
                $item_set[] = "unit_price = {$row['unit_price']}";
                $item_set[] = "updated_by = '$user_sql'";
                $item_set[] = "updated_at = '$now'";
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item SET " . implode(', ', $item_set)
                        . " WHERE id = '$item_sql' AND purchase_receive_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
                recalcPurchaseItemTax($conn, 'purchase_receive_item', $row['id'], $ppn_type_id);

                if ($lot_rows !== null) {
                    if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item_lot SET deleted_at = '$now'
                            WHERE purchase_receive_item_id = '$item_sql' AND deleted_at IS NULL")) {
                        throw new Exception(mysqli_error($conn));
                    }
                    insertPurchaseReceiveItemLots($conn, $row['id'], $lot_rows, $username, $now);
                }
            }

            // 4. Hapus item (soft delete item dan lotnya)
            foreach (array_keys($removed_ids) as $rid) {
                $rid_sql = mysqli_real_escape_string($conn, $rid);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive_item
                    WHERE id = '$rid_sql' AND purchase_receive_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Purchase receive item $rid not found"];
                }
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item
                        SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                        WHERE id = '$rid_sql' AND purchase_receive_id = '$id_sql'")
                    || !mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item_lot
                        SET deleted_at = '$now' WHERE purchase_receive_item_id = '$rid_sql' AND deleted_at IS NULL")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // 5. Item baru: baris item, vat/total dari ppn_type PO, dan lot
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    continue;
                }
                try {
                    $lot_rows = validateAndBuildPurchaseReceiveLots($row['lots'], $row['quantity'], 0, $qc_hold_enabled);
                } catch (Exception $e) {
                    return ['code' => 400, 'message' => $e->getMessage()];
                }
                $new_id    = generateUUID();
                $amounts   = purchaseLineAmounts($conn, $ppn_type_id, $row['quantity'], $row['unit_price']);
                $name_sql  = mysqli_real_escape_string($conn, $row['product_name']);
                $pid_sql   = $row['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product_id']) . "'" : 'NULL';
                $po_sql    = $row['po_item_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['po_item_id']) . "'" : 'NULL';
                if (!mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".purchase_receive_item
                        (id, purchase_receive_id, product_name, product_id, purchase_order_item_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                        VALUES ('$new_id', '$id_sql', '$name_sql', $pid_sql, $po_sql, {$row['quantity']}, {$row['packaging_size']}, {$row['unit_price']},
                                '{$amounts['vat']}', '{$amounts['total']}', '$user_sql', '$now')")) {
                    throw new Exception(mysqli_error($conn));
                }
                insertPurchaseReceiveItemLots($conn, $new_id, $lot_rows, $username, $now);
            }

            // BE-TRX-16: supplier tetap sama dengan PO dan qty tetap dalam sisa PO.
            assertDocumentLinks($conn, $company_id, 'purchase_receive', $purchase_receive_id);
            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'revised', $username, $notes,
                auditRevisionChangesJson($audit_before, auditRevisionSnapshot($conn, ...$audit_args)));
            return ['code' => 200, 'message' => 'Purchase receive revised successfully'];
        });
}
