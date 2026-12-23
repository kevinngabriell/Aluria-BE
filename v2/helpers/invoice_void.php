<?php
// BE-TRX-21: pembatalan (void) faktur approved lewat jurnal pembalik, bukan delete.
//
// Urutan di dalam transaksi (dipanggil dari voidPurchaseInvoice / voidSalesInvoice):
//   1. assertNoPaymentsForInvoice()  -> tolak bila sudah ada pembayaran nyata (409).
//   2. Status diubah ke Voided, dan kolom voided_at/voided_by/void_reason diisi.
//   3. removeBaselinePayment()       -> baris saldo awal (payment_date NULL) dihapus lunak,
//                                       sehingga saldo AR/AP ikut hilang.
//   4. reverseJournalForDocument()   -> semua jurnal posted milik dokumen dibalik dengan
//                                       mengalikan setiap baris dengan -1, diposting hari ini.
//
// Jurnal pembalik diposting dengan tanggal hari ini (bukan tanggal dokumen), supaya periode
// yang sudah ditutup tidak perlu dibuka lagi. Guard periode tetap berlaku untuk tanggal hari ini.

require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/business_rule.php';

function assertNoPaymentsForInvoice($conn, string $company_id, string $invoice_number, string $label): void {
    $row = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND invoice_number = ? AND payment_date IS NOT NULL AND deleted_at IS NULL",
        [$company_id, $invoice_number]);
    if ((int)($row['n'] ?? 0) > 0) {
        throw new BusinessRuleException("$label $invoice_number sudah punya pembayaran. Batalkan pembayarannya dulu", 409);
    }
}

function removeBaselinePayment($conn, string $company_id, string $invoice_number, string $username): void {
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".finance_payment
        SET deleted_at = ?, updated_by = ?, updated_at = ?
        WHERE company_id = ? AND invoice_number = ? AND payment_date IS NULL AND deleted_at IS NULL",
        [$now, $username, $now, $company_id, $invoice_number]);
}

/**
 * Membalik semua jurnal posted milik satu dokumen. Mengembalikan id jurnal pembalik, atau null
 * bila dokumen tidak punya jurnal (mis. total nol).
 */
function reverseJournalForDocument($conn, string $company_id, string $source_module, string $source_document_id, string $username): ?string {
    $entries = dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".general_journal
        WHERE company_id = ? AND source_module = ? AND source_document_id = ?
          AND transaction_status = 'posted' AND deleted_at IS NULL",
        [$company_id, $source_module, $source_document_id]);
    if (empty($entries)) {
        return null;
    }

    $lines = [];
    foreach ($entries as $entry) {
        $details = dbAll($conn, "SELECT account_code_id, amount FROM " . APP_SCHEMA . ".general_journal_detail
            WHERE general_journal_id = ? AND deleted_at IS NULL", [$entry['id']]);
        foreach ($details as $d) {
            $lines[] = [
                'account_code_id' => $d['account_code_id'],
                'amount'          => bcmul((string)$d['amount'], '-1', MONEY_SCALE),
                'memo'            => 'Pembalikan',
            ];
        }
    }

    return postGeneralJournalEntry($conn, $company_id, date('Y-m-d'),
        "Pembalikan $source_module $source_document_id",
        $source_module . '_void', $source_document_id, $lines, $username);
}
