<?php

// BE-TRX-21: periode akuntansi yang sudah ditutup tidak boleh menerima posting jurnal baru.
// Tabel accounting_period (migrasi v72): satu baris per (company_id, period 'YYYY-MM') dengan
// status 'open' atau 'closed'. Periode tanpa baris dianggap open, sehingga perilaku lama tidak
// berubah sampai company menutup periode untuk pertama kali.
//
// Guard dipasang di postGeneralJournalEntry(), jadi semua posting (invoice, pembayaran, dst.)
// ikut terkunci. Dokumen dengan tanggal di periode tertutup tetap bisa dibuat sebagai draft,
// tetapi approve-nya ditolak sampai periodenya dibuka lagi.

require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/db.php';

function accountingPeriodOf(string $date): string {
    return substr($date, 0, 7);
}

function isAccountingPeriodClosed($conn, string $company_id, string $date): bool {
    $row = dbOne($conn, "SELECT status FROM " . APP_SCHEMA . ".accounting_period
        WHERE company_id = ? AND period = ? AND deleted_at IS NULL LIMIT 1",
        [$company_id, accountingPeriodOf($date)]);
    return $row !== null && $row['status'] === 'closed';
}

function assertAccountingPeriodOpen($conn, string $company_id, string $date): void {
    if (isAccountingPeriodClosed($conn, $company_id, $date)) {
        $period = accountingPeriodOf($date);
        throw new BusinessRuleException("Periode $period sudah ditutup; jurnal untuk tanggal $date tidak bisa diposting", 409);
    }
}
