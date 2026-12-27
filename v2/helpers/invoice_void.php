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
require_once __DIR__ . '/document_common.php';
require_once __DIR__ . '/finance_payment.php';

/**
 * BE-12: pembayaran dan baseline dicocokkan per pihak (customer_id / supplier_id) + nomor faktur.
 * Dua pihak dengan nomor faktur yang sama tidak boleh saling memengaruhi.
 *
 * R2-BE-125: hanya pembayaran yang masih hidup yang memblokir void. Pembayaran 'rejected' sudah
 * dibatalkan dan tidak boleh mengunci faktur. Status yang dihitung: draft, submitted,
 * partially_approved (menunggu persetujuan, termasuk "pending_approval" di layar) dan posted.
 */
const FINANCE_PAYMENT_LIVE_STATUSES = ['draft', 'submitted', 'partially_approved', 'posted'];

function assertNoPaymentsForInvoice($conn, string $company_id, string $party_column, string $party_id, string $invoice_number, string $label): void {
    assertFinancePartyColumn($party_column);
    $live = "'" . implode("', '", FINANCE_PAYMENT_LIVE_STATUSES) . "'";
    $row = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NOT NULL AND deleted_at IS NULL
          AND transaction_status IN ($live)",
        [$company_id, $invoice_number, $party_id]);
    if ((int)($row['n'] ?? 0) > 0) {
        throw new BusinessRuleException("$label $invoice_number sudah punya pembayaran. Batalkan pembayarannya dulu", 409);
    }
}

function removeBaselinePayment($conn, string $company_id, string $party_column, string $party_id, string $invoice_number, string $username): void {
    assertFinancePartyColumn($party_column);
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".finance_payment
        SET deleted_at = ?, updated_by = ?, updated_at = ?
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NULL AND deleted_at IS NULL",
        [$now, $username, $now, $company_id, $invoice_number, $party_id]);
}

/**
 * BE-13: faktur yang masih punya retur berstatus Draft atau Approved tidak boleh di-void, karena
 * nilai retur sudah mengurangi tagihan dan jurnal faktur akan dibalik dua kali. Pesan menyebut nomor retur.
 * $kind: 'sales' | 'purchase'. Retur terhubung ke faktur lewat sales_invoice_id / purchase_invoice_id.
 */
function assertNoOpenReturnsForInvoice($conn, string $kind, string $company_id, string $invoice_id): void {
    $cfg = $kind === 'purchase'
        ? ['table' => 'purchase_return', 'status_table' => 'purchase_status', 'fk' => 'purchase_invoice_id',
           'number' => 'return_display_number', 'label' => 'Retur pembelian']
        : ['table' => 'sales_return', 'status_table' => 'sales_status', 'fk' => 'sales_invoice_id',
           'number' => 'return_display_number', 'label' => 'Retur penjualan'];
    $codes = "'" . documentStatusCode('Draft') . "', '" . documentStatusCode('Approved') . "'";
    $rows = dbAll($conn, "SELECT r.{$cfg['number']} AS number
        FROM " . APP_SCHEMA . ".{$cfg['table']} r
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['status_table']} st ON st.id = r.status_id
        WHERE r.{$cfg['fk']} = ? AND r.company_id = ? AND r.deleted_at IS NULL
          AND COALESCE(st.status_code, '') IN ($codes)
        ORDER BY r.created_at ASC", [$invoice_id, $company_id]);
    if (!empty($rows)) {
        $numbers = implode(', ', array_map(fn($r) => (string)$r['number'], $rows));
        throw new BusinessRuleException("Faktur masih punya {$cfg['label']} aktif ($numbers). Batalkan atau tolak retur itu dulu sebelum faktur di-void", 409);
    }
}

/**
 * Jurnal koreksi yang menempel pada jurnal utama satu dokumen (source_document_id sama). Ikut dibalik saat
 * dokumennya di-void, supaya sisa koreksi tidak tertinggal di buku besar. Dibuat oleh:
 *   sales_invoice_tax_correction     : scripts/correct_sales_ppn_11_12.php
 *   finance_payment_discount_reclass : scripts/reclass_customer_discount.php
 */
const JOURNAL_CORRECTION_MODULES = [
    'sales_invoice'   => ['sales_invoice_tax_correction'],
    'finance_payment' => ['finance_payment_discount_reclass'],
];

/**
 * Membalik semua jurnal posted milik satu dokumen, termasuk jurnal koreksinya. Mengembalikan id jurnal
 * pembalik, atau null bila dokumen tidak punya jurnal (mis. total nol).
 */
function reverseJournalForDocument($conn, string $company_id, string $source_module, string $source_document_id, string $username): ?string {
    $modules      = [$source_module, ...(JOURNAL_CORRECTION_MODULES[$source_module] ?? [])];
    $placeholders = implode(',', array_fill(0, count($modules), '?'));
    $entries = dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".general_journal
        WHERE company_id = ? AND source_module IN ($placeholders) AND source_document_id = ?
          AND transaction_status = 'posted' AND deleted_at IS NULL",
        [$company_id, ...$modules, $source_document_id]);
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
