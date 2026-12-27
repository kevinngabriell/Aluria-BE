<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/finance_payment.php'; // FINANCE_INVOICE_OUTSTANDING_SQL

// ── Pencocokan finance_payment ke faktur (BE-08, BE-09) ───────────────────────
// Sebelumnya faktur dicocokkan hanya lewat invoice_display_number + company. Nomor faktur pembelian
// ditentukan supplier, jadi dua pihak bisa memakai nomor yang sama. Akibatnya:
//   - BE-08: join menggandakan baris pembayaran dan saldo AR/AP ikut dobel.
//   - BE-09: kurs pelunasan diambil dari faktur pihak lain.
//
// Aturan join sekarang:
//   - Kalau kolom finance_payment.invoice_id sudah ada (migrasi 2026-12-25_*), join memakai id faktur.
//     Baris lama yang invoice_id-nya NULL tetap dicocokkan lewat pihak + nomor.
//   - Kalau kolom belum ada, join memakai pihak (customer_id / supplier_id) + nomor faktur + deleted_at IS NULL.
//     Join ini memakai subquery turunan satu baris per (company, pihak, nomor), supaya tidak ada duplikasi.
// Alias hasil join: si (sales_invoice) dan pi (purchase_invoice). Kolom kurs dan tanggalnya tersedia di alias itu.
// Pemanggil wajib sudah meng-escape $company_id.

const FINANCE_INVOICE_ID_COLUMN = 'invoice_id';

// Apakah finance_payment.invoice_id sudah ada. Hasilnya di-cache per request.
function financeHasInvoiceIdColumn($conn): bool {
    static $cached = null;
    if ($cached !== null) return $cached;
    $row = dbOne($conn, "SELECT COUNT(*) AS n FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'finance_payment' AND COLUMN_NAME = ?", [APP_SCHEMA, FINANCE_INVOICE_ID_COLUMN]);
    if ($row === null) return false; // tidak di-cache, supaya request berikutnya bisa mencoba lagi
    $cached = (int)$row['n'] > 0;
    return $cached;
}

// JOIN ke faktur penjualan (alias si) untuk baris finance_payment fp dengan customer_id.
function financeSalesInvoiceJoinSql($conn, string $company_id): string {
    $app = APP_SCHEMA;
    if (financeHasInvoiceIdColumn($conn)) {
        return "LEFT JOIN $app.sales_invoice si
            ON si.company_id = fp.company_id AND si.deleted_at IS NULL AND si.customer_id = fp.customer_id
           AND si.invoice_display_number = fp.invoice_number
           AND (fp.invoice_id IS NULL OR si.id = fp.invoice_id)";
    }
    // Subquery turunan satu baris per (company, pihak, nomor). Kurs = kurs paling awal (sama dengan
    // fxSqlSalesKursForInvoice()), NULL dianggap 1 (IDR).
    return "LEFT JOIN (
            SELECT sx.company_id, sx.customer_id, sx.invoice_display_number,
                   MIN(sx.id) AS id, MIN(sx.invoice_date) AS invoice_date, MAX(sx.due_date) AS due_date,
                   MAX(sx.currency_id) AS currency_id,
                   MAX(sx.voided_at) AS voided_at,
                   CAST(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(NULLIF(sx.kurs, 0), 1) ORDER BY sx.created_at ASC SEPARATOR ','), ',', 1) AS DECIMAL(18, 6)) AS kurs
            FROM $app.sales_invoice sx
            WHERE sx.company_id = '$company_id' AND sx.deleted_at IS NULL AND sx.customer_id IS NOT NULL
            GROUP BY sx.company_id, sx.customer_id, sx.invoice_display_number
        ) si ON si.company_id = fp.company_id AND si.customer_id = fp.customer_id AND si.invoice_display_number = fp.invoice_number";
}

// JOIN ke faktur pembelian (alias pi) untuk baris finance_payment fp dengan supplier_id.
function financePurchaseInvoiceJoinSql($conn, string $company_id): string {
    $app = APP_SCHEMA;
    if (financeHasInvoiceIdColumn($conn)) {
        return "LEFT JOIN $app.purchase_invoice pi
            ON pi.company_id = fp.company_id AND pi.deleted_at IS NULL AND pi.supplier_id = fp.supplier_id
           AND pi.invoice_display_number = fp.invoice_number
           AND (fp.invoice_id IS NULL OR pi.id = fp.invoice_id)";
    }
    return "LEFT JOIN (
            SELECT px.company_id, px.supplier_id, px.invoice_display_number,
                   MIN(px.id) AS id, MIN(px.invoice_date) AS invoice_date, MAX(px.due_date) AS due_date,
                   MIN(px.purchase_order_id) AS purchase_order_id,
                   MAX(px.voided_at) AS voided_at,
                   CAST(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(NULLIF(px.kurs, 0), 1) ORDER BY px.created_at ASC SEPARATOR ','), ',', 1) AS DECIMAL(18, 6)) AS kurs
            FROM $app.purchase_invoice px
            WHERE px.company_id = '$company_id' AND px.deleted_at IS NULL AND px.supplier_id IS NOT NULL
            GROUP BY px.company_id, px.supplier_id, px.invoice_display_number
        ) pi ON pi.company_id = fp.company_id AND pi.supplier_id = fp.supplier_id AND pi.invoice_display_number = fp.invoice_number";
}

// Jurnal pembalik void milik satu dokumen (alias $alias). Tanggal jurnal inilah tanggal pembatalan di buku besar.
// $module tanpa suffix, mis. 'sales_invoice'. uq_gj_source_active menjamin paling banyak satu jurnal aktif per
// dokumen, jadi join ini tidak menggandakan baris. $doc = alias tabel yang punya kolom company_id dan id.
function voidJournalJoinSql(string $alias, string $module, string $doc, string $join_type = 'LEFT JOIN'): string {
    return "$join_type " . APP_SCHEMA . ".general_journal $alias ON $alias.company_id = $doc.company_id
            AND $alias.source_module = '{$module}_void' AND $alias.source_document_id = $doc.id
            AND $alias.transaction_status = 'posted' AND $alias.deleted_at IS NULL";
}

// Sisa piutang dalam IDR untuk baris yang GROUP BY fp.customer_id, fp.invoice_number (alias si dari join di atas).
// Dibulatkan ke 2 desimal per faktur. Kurs NULL berarti IDR.
function fxSqlArOutstandingIdrJoined(): string {
    return "ROUND((" . FINANCE_INVOICE_OUTSTANDING_SQL . ") * COALESCE(NULLIF(MAX(si.kurs), 0), 1), 2)";
}

// Sisa hutang dalam IDR untuk baris yang GROUP BY fp.supplier_id, fp.invoice_number (alias pi dari join di atas).
function fxSqlApOutstandingIdrJoined(): string {
    return "ROUND((" . FINANCE_INVOICE_OUTSTANDING_SQL . ") * COALESCE(NULLIF(MAX(pi.kurs), 0), 1), 2)";
}

// Status dokumen Approved (kode APPROVED). Dipakai sebagai EXISTS supaya tidak menggandakan baris.
// Draft, rejected, dan voided tidak lolos.
function salesInvoiceApprovedSql(string $app_alias_invoice, string $app_schema = APP_SCHEMA): string {
    return "EXISTS (SELECT 1 FROM $app_schema.sales_status sst
        WHERE sst.id = $app_alias_invoice.status_id AND sst.status_code = 'APPROVED')";
}

function purchaseInvoiceApprovedSql(string $app_alias_invoice, string $app_schema = APP_SCHEMA): string {
    return "EXISTS (SELECT 1 FROM $app_schema.purchase_status pst
        WHERE pst.id = $app_alias_invoice.status_id AND pst.status_code = 'APPROVED')";
}
