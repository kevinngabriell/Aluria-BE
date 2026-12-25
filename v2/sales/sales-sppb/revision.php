<?php
// FE-PAGE-10 (sales, opsi b): revisi atomik Sales SPPB Rejected -> Draft.
// Edit item (nama, qty, UoM, alamat kirim, tanggal kirim, keterangan) in place, lalu status pindah ke Draft,
// dalam satu withDocumentLock.
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - items wajib berisi SEMUA item aktif. Item aktif yang tidak terdaftar ditolak (400).
// - Setiap item wajib: product_name, quantity (> 0), uom_id, send_to_address, send_date (YYYY-MM-DD).

function reviseSalesSppbWithItems($conn, $sales_sppb_id, $input, $username, $company_id) {
    $items = $input['items'] ?? null;
    if (!is_array($items) || count($items) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }

    $rows = [];
    $seen = [];
    foreach ($items as $i => $item) {
        if (!is_array($item) || trim((string)($item['id'] ?? '')) === '') {
            jsonResponse(400, "items[$i].id is required");
            return;
        }
        $item_id = trim((string)$item['id']);
        if (isset($seen[$item_id])) { jsonResponse(400, "items[$i].id is duplicated"); return; }
        $seen[$item_id] = true;

        foreach (['uom_id', 'send_to_address', 'send_date'] as $field) {
            if (trim((string)($item[$field] ?? '')) === '') { jsonResponse(400, "items[$i].$field is required"); return; }
        }
        // R2-BE-17: product_id dan nama ditulis bersama dari master. Produk wajib ada, lewat product_id atau nama.
        $product = resolveDocumentItemProduct($conn, $company_id, $item['product_id'] ?? null, $item['product_name'] ?? null);
        if ($product === null) { jsonResponse(404, 'Product not found'); return; }
        if ($product['product_name'] === '') { jsonResponse(400, "items[$i].product_name is required"); return; }
        $send_date = sqlDate($item['send_date'], "items[$i].send_date");
        $description = isset($item['description']) && trim((string)$item['description']) !== '' ? trim((string)$item['description']) : null;

        $rows[] = [
            'id'              => $item_id,
            'product_id'      => $product['product_id'],
            'product_name'    => $product['product_name'],
            'quantity'        => sqlPositiveDecimal((string)$item['quantity'], "items[$i].quantity"),
            'uom_id'          => trim((string)$item['uom_id']),
            'send_to_address' => trim((string)$item['send_to_address']),
            'send_date'       => $send_date,
            'description'     => $description,
        ];
    }

    $notes        = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now          = date('Y-m-d H:i:s');
    $id_sql       = mysqli_real_escape_string($conn, $sales_sppb_id);
    $cid_sql      = mysqli_real_escape_string($conn, $company_id);
    $user_sql     = mysqli_real_escape_string($conn, $username);
    $status_table = APP_SCHEMA . '.sales_status';

    withDocumentLock($conn, APP_SCHEMA . '.sales_sppb', $status_table, $sales_sppb_id, $company_id, ['Rejected'], 'Sales SPPB', 'revise',
        function () use ($conn, $sales_sppb_id, $company_id, $username, $rows, $notes, $now, $id_sql, $cid_sql, $user_sql, $status_table) {
            // BE-27: nilai lama header dan item sebelum revisi, dicatat per item di audit_log.changes.
            $audit_args  = [APP_SCHEMA . '.sales_sppb', $sales_sppb_id, ['status_id'], APP_SCHEMA . '.sales_sppb_item', 'sales_sppb_id', ['product_id', 'product_name', 'quantity', 'uom_id', 'send_to_address', 'description']];
            $audit_before = auditRevisionSnapshot($conn, ...$audit_args);
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            // Semua item aktif harus terdaftar
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".sales_sppb_item
                WHERE sales_sppb_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            $listed = array_column($rows, 'id');
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $row) {
                if (!in_array($row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$row['id']}"];
                }
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_sppb SET status_id = '$draft_id', updated_by = '$user_sql', updated_at = '$now'
                    WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            foreach ($rows as $row) {
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_sppb_item
                    WHERE id = '$item_sql' AND sales_sppb_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Sales SPPB item {$row['id']} not found"];
                }
                $desc_sql = $row['description'] === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, $row['description']) . "'";
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_sppb_item
                        SET product_id = " . ($row['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product_id']) . "'" : 'NULL') . ",
                            product_name = '" . mysqli_real_escape_string($conn, $row['product_name']) . "',
                            quantity = {$row['quantity']},
                            uom_id = '" . mysqli_real_escape_string($conn, $row['uom_id']) . "',
                            send_to_address = '" . mysqli_real_escape_string($conn, $row['send_to_address']) . "',
                            send_date = '" . mysqli_real_escape_string($conn, $row['send_date']) . "',
                            description = $desc_sql,
                            updated_by = '$user_sql', updated_at = '$now'
                        WHERE id = '$item_sql' AND sales_sppb_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // BE-68: qty SPPB yang direvisi tetap dibatasi qty SO (sama dengan create dan approve).
            assertDocumentLinks($conn, $company_id, 'sales_sppb', $sales_sppb_id);

            insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'revised', $username, $notes,
                auditRevisionChangesJson($audit_before, auditRevisionSnapshot($conn, ...$audit_args)));
            return ['code' => 200, 'message' => 'Sales SPPB revised successfully'];
        });
}
