<?php
// FE-PAGE-10 (purchase, opsi b): revisi atomik Purchase Invoice Rejected -> Draft.
// Header (nomor faktur, kurs), edit item, dan status ditulis dalam satu withDocumentLock.
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - Field header opsional; yang dikirim saja yang diubah dan divalidasi.
// - items wajib berisi SEMUA item aktif. Item aktif yang tidak terdaftar ditolak (400).
// - Periode akuntansi tanggal faktur harus terbuka (BE-TRX-21).
// - Qty baru tidak boleh melebihi sisa PO (BE-TRX-16, assertDocumentLinks).
// - Vat dan total item dihitung ulang server-side (FE-PAGE-02).

function revisePurchaseInvoiceWithItems($conn, $purchase_invoice_id, $input, $username, $company_id) {
    // ---- Validasi header ----
    $header = [];
    if (array_key_exists('invoice_display_number', $input)) {
        $val = trim((string)$input['invoice_display_number']);
        if ($val === '') { jsonResponse(400, 'invoice_display_number cannot be empty'); return; }
        $header['invoice_display_number'] = $val;
    }
    if (isset($input['kurs']) && $input['kurs'] !== '') {
        // BE-28: kurs dipaksa 1 untuk IDR lewat satu helper (fxKursSqlForCurrency).
        $header['kurs'] = fxKursSqlForCurrency(getPurchaseInvoiceCurrencyCode($conn, $company_id, $purchase_invoice_id), $input['kurs']);
    }

    // ---- Validasi item ----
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

        // R2-BE-17: product_id dan nama ditulis bersama dari master (lihat resolveDocumentItemProduct).
        $product = null;
        if (array_key_exists('product_name', $item) || array_key_exists('product_id', $item)) {
            $product = resolveDocumentItemProduct($conn, $company_id, $item['product_id'] ?? null, $item['product_name'] ?? null);
            if ($product === null) { jsonResponse(404, 'Product not found'); return; }
            if ($product['product_name'] === '') { jsonResponse(400, "items[$i].product_name cannot be empty"); return; }
        }
        $rows[] = [
            'id'           => $item_id,
            'product'      => $product,
            'quantity'     => sqlPositiveDecimal((string)($item['quantity'] ?? ''), "items[$i].quantity"),
            'unit_price'   => sqlDecimal((string)($item['unit_price'] ?? ''), "items[$i].unit_price", false),
        ];
    }

    // ---- Transaksi tunggal ----
    $notes        = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now          = date('Y-m-d H:i:s');
    $id_sql       = mysqli_real_escape_string($conn, $purchase_invoice_id);
    $cid_sql      = mysqli_real_escape_string($conn, $company_id);
    $user_sql     = mysqli_real_escape_string($conn, $username);
    $status_table = APP_SCHEMA . '.purchase_status';
    $ppn_type_id  = purchaseOrderPpnTypeIdForDoc($conn, 'purchase_invoice', $purchase_invoice_id, $company_id);

    withDocumentLock($conn, APP_SCHEMA . '.purchase_invoice', $status_table, $purchase_invoice_id, $company_id, ['Rejected'], 'Purchase invoice', 'revise',
        function () use ($conn, $purchase_invoice_id, $company_id, $username, $header, $rows, $notes, $now, $id_sql, $cid_sql, $user_sql, $status_table, $ppn_type_id) {
            // BE-27: nilai lama header dan item sebelum revisi, dicatat per item di audit_log.changes.
            $audit_args  = [APP_SCHEMA . '.purchase_invoice', $purchase_invoice_id, ['invoice_display_number', 'kurs'], APP_SCHEMA . '.purchase_invoice_item', 'purchase_invoice_id', ['product_id', 'product_name', 'quantity', 'unit_price']];
            $audit_before = auditRevisionSnapshot($conn, ...$audit_args);
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            // BE-TRX-21: tanggal faktur yang tersimpan harus berada di periode terbuka.
            $current_pi = dbOne($conn, "SELECT invoice_date FROM " . APP_SCHEMA . ".purchase_invoice
                WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$purchase_invoice_id, $company_id]);
            if ($current_pi) {
                assertAccountingPeriodOpen($conn, $company_id, substr((string)$current_pi['invoice_date'], 0, 10));
            }

            // 1. Header + status Draft
            $set = [];
            foreach ($header as $field => $val) {
                $set[] = $field === 'kurs'
                    ? "kurs = $val"
                    : "$field = '" . mysqli_real_escape_string($conn, (string)$val) . "'";
            }
            $set[] = "status_id = '$draft_id'";
            $set[] = "updated_by = '$user_sql'";
            $set[] = "updated_at = '$now'";
            try {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice SET " . implode(', ', $set)
                        . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            } catch (mysqli_sql_exception $e) {
                if (isDuplicateKeyException($e)) {
                    return ['code' => 409, 'message' => 'Purchase invoice number already used'];
                }
                throw $e;
            }

            // 2. Semua item aktif harus terdaftar
            $active = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".purchase_invoice_item
                WHERE purchase_invoice_id = '$id_sql' AND deleted_at IS NULL");
            if (!$active) {
                throw new Exception(mysqli_error($conn));
            }
            $listed = array_column($rows, 'id');
            foreach (mysqli_fetch_all($active, MYSQLI_ASSOC) as $row) {
                if (!in_array($row['id'], $listed, true)) {
                    return ['code' => 400, 'message' => "items must include every active item; missing {$row['id']}"];
                }
            }

            // 3. Edit item
            foreach ($rows as $row) {
                $item_sql = mysqli_real_escape_string($conn, $row['id']);
                $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_invoice_item
                    WHERE id = '$item_sql' AND purchase_invoice_id = '$id_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$check || mysqli_num_rows($check) === 0) {
                    return ['code' => 404, 'message' => "Purchase invoice item {$row['id']} not found"];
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
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice_item SET " . implode(', ', $item_set)
                        . " WHERE id = '$item_sql' AND purchase_invoice_id = '$id_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
                recalcPurchaseItemTax($conn, 'purchase_invoice_item', $row['id'], $ppn_type_id);
            }

            // BE-TRX-16: qty tetap dalam sisa PO.
            assertDocumentLinks($conn, $company_id, 'purchase_invoice', $purchase_invoice_id);
            insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'revised', $username, $notes,
                auditRevisionChangesJson($audit_before, auditRevisionSnapshot($conn, ...$audit_args)));
            return ['code' => 200, 'message' => 'Purchase invoice revised successfully'];
        });
}
