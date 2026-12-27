<?php
// FE-PAGE-10 (sales, opsi b): revisi atomik Sales Invoice Rejected -> Draft.
// Alamat tagihan dan alamat kirim diperbaiki, lalu status pindah ke Draft, dalam satu withDocumentLock.
// Quantity, harga, dan pajak sengaja tidak bisa diubah di sini: itu terbawa dari rantai SO/SPPB/DO
// (lihat komentar di DetailSalesInvoice).
//
// Aturan:
// - Hanya dari status Rejected (409 selain itu). Hasilnya Draft.
// - bill_to_address dan ship_to_address wajib dan tidak boleh kosong.
// - Customer tetap harus sama dengan SO (BE-TRX-16, assertDocumentLinks).

function reviseSalesInvoiceWithAddresses($conn, $sales_invoice_id, $input, $username, $company_id) {
    $bill_to = trim((string)($input['bill_to_address'] ?? ''));
    $ship_to = trim((string)($input['ship_to_address'] ?? ''));
    if ($bill_to === '') { jsonResponse(400, 'bill_to_address cannot be empty'); return; }
    if ($ship_to === '') { jsonResponse(400, 'ship_to_address cannot be empty'); return; }

    $notes        = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $now          = date('Y-m-d H:i:s');
    $id_sql       = mysqli_real_escape_string($conn, $sales_invoice_id);
    $cid_sql      = mysqli_real_escape_string($conn, $company_id);
    $user_sql     = mysqli_real_escape_string($conn, $username);
    $bill_sql     = mysqli_real_escape_string($conn, $bill_to);
    $ship_sql     = mysqli_real_escape_string($conn, $ship_to);
    $status_table = APP_SCHEMA . '.sales_status';

    withDocumentLock($conn, APP_SCHEMA . '.sales_invoice', $status_table, $sales_invoice_id, $company_id, ['Rejected'], 'Sales invoice', 'revise',
        function () use ($conn, $sales_invoice_id, $company_id, $username, $notes, $now, $id_sql, $cid_sql, $user_sql, $bill_sql, $ship_sql, $status_table) {
            // BE-27: nilai lama header dan item sebelum revisi, dicatat per item di audit_log.changes.
            $audit_args  = [APP_SCHEMA . '.sales_invoice', $sales_invoice_id, ['bill_to_address', 'ship_to_address'], APP_SCHEMA . '.sales_invoice_item', 'sales_invoice_id', ['product_name', 'quantity', 'unit_price']];
            $audit_before = auditRevisionSnapshot($conn, ...$audit_args);
            $draft_id = getDocumentStatusId($conn, $status_table, 'Draft');
            if (!$draft_id) {
                return ['code' => 500, 'message' => 'Draft status is not configured'];
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_invoice
                    SET bill_to_address = '$bill_sql', ship_to_address = '$ship_sql', status_id = '$draft_id',
                        updated_by = '$user_sql', updated_at = '$now'
                    WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            // BE-TRX-16: customer tetap sama dengan SO.
            assertDocumentLinks($conn, $company_id, 'sales_invoice', $sales_invoice_id);
            insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'revised', $username, $notes,
                auditRevisionChangesJson($audit_before, auditRevisionSnapshot($conn, ...$audit_args)));
            return ['code' => 200, 'message' => 'Sales invoice revised successfully'];
        });
}
