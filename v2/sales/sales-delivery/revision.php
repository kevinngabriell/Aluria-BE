<?php
// FE-PAGE-10 (sales, opsi b): revisi atomik Sales Delivery Rejected -> Draft.
// Header (tanggal kirim, alamat kirim), edit item (qty, catatan), dan status ditulis dalam satu withDocumentLock.
//
// Catatan: updateSalesDelivery tidak pernah memproses `items`. Jadi perubahan qty/catatan yang dikirim
// FE sebelumnya diabaikan BE tanpa error. Endpoint ini adalah jalur pertama yang benar-benar menulisnya.
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - delivery_date dan ship_to_address wajib dan tidak boleh kosong.
// - items wajib berisi SEMUA item aktif. Item aktif yang tidak terdaftar ditolak (400).
// - Qty baru tidak boleh melebihi sisa SO (BE-TRX-16, assertDocumentLinks).

function reviseSalesDeliveryWithItems($conn, $sales_delivery_id, $input, $username, $company_id) {
    $delivery_date = sqlDate($input['delivery_date'] ?? '', 'delivery_date');
    $ship_to = trim((string)($input['ship_to_address'] ?? ''));
    if ($ship_to === '') { jsonResponse(400, 'ship_to_address cannot be empty'); return; }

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
        $notes =isset($item['notes']) && trim((string)$item['notes']) !== '' ? trim((string)$item['notes']) : null;
        $rows[] = [
            'id'           => $item_id,
            'product_name' => $product_name,
            'product_id'   => $product_id,
            'quantity'     => sqlPositiveDecimal((string)($item['quantity'] ?? ''), "items[$i].quantity"),
            'notes'        => $notes,
        ];
    }

    $audit_notes  = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now          = date('Y-m-d H:i:s');
    $id_sql       = mysqli_real_escape_string($conn, $sales_delivery_id);
    $cid_sql      = mysqli_real_escape_string($conn, $company_id);
    $user_sql     = mysqli_real_escape_string($conn, $username);
    $date_sql     = mysqli_real_escape_string($conn, $delivery_date);
    $ship_sql     = mysqli_real_escape_string($conn, $ship_to);
    $status_table = APP_SCHEMA . '.sales_status';

    withDocumentLock($conn, APP_SCHEMA . '.sales_delivery', $status_table, $sales_delivery_id, $company_id, ['Rejected'], 'Sales delivery', 'revise',
        function () use ($conn, $sales_delivery_id, $company_id, $username, $rows, $audit_notes, $now, $id_sql, $cid_sql, $user_sql, $date_sql, $ship_sql, $status_table) {
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            // Semua item aktif harus terdaftar
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".sales_delivery_item
                WHERE sales_delivery_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            $listed = array_column($rows, 'id');
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $row) {
                if (!in_array($row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$row['id']}"];
                }
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_delivery
                    SET delivery_date = '$date_sql', ship_to_address = '$ship_sql', status_id = '$draft_id',
                        updated_by = '$user_sql', updated_at = '$now'
                    WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            foreach ($rows as $row) {
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_delivery_item
                    WHERE id = '$item_sql' AND sales_delivery_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Sales delivery item {$row['id']} not found"];
                }
                $set = ["quantity = {$row['quantity']}", "notes = " . ($row['notes'] === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, $row['notes']) . "'")];
                if ($row['product_name'] !== null) {
                    $set[] = "product_name = '" . mysqli_real_escape_string($conn, $row['product_name']) . "'";
                    $set[] = "product_id = " . ($row['product_id'] !== null ? "'" . mysqli_real_escape_string($conn, $row['product_id']) . "'" : 'NULL');
                }
                $set[] = "updated_by = '$user_sql'";
                $set[] = "updated_at = '$now'";
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_delivery_item SET " . implode(', ', $set)
                        . " WHERE id = '$item_sql' AND sales_delivery_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            // BE-TRX-16: qty tetap dalam sisa SO.
            assertDocumentLinks($conn, $company_id, 'sales_delivery', $sales_delivery_id);
            insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'revised', $username, $audit_notes);
            return ['code' => 200, 'message' => 'Sales delivery revised successfully'];
        });
}
