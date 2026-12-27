<?php

require_once __DIR__ . '/db.php';

// ── Jatuh tempo invoice (BE-RPT-09, v81) ──────────────────────────────────────
// due_date disimpan di invoice saat dibuat dan dihitung ulang saat tanggal invoice diubah.
// Memakai TOP pelanggan/supplier saat itu. Setelah itu tidak ikut berubah kalau TOP master diubah,
// sehingga mengubah TOP hari ini tidak menggeser aging invoice lama.
// Invoice yang belum punya due_date (sebelum v81 dan belum di-backfill) memakai TOP master saat ini
// sebagai fallback di sqlArDueDate() / sqlApDueDate().

function refreshSalesInvoiceDueDate($conn, string $sales_invoice_id, string $company_id): void {
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".sales_invoice si
        JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id
        SET si.due_date = DATE_ADD(si.invoice_date, INTERVAL COALESCE(c.customer_top_days, 0) DAY)
        WHERE si.id = ? AND si.company_id = ? AND si.invoice_date IS NOT NULL", [$sales_invoice_id, $company_id]);
}

function refreshPurchaseInvoiceDueDate($conn, string $purchase_invoice_id, string $company_id): void {
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice pi
        JOIN " . APP_SCHEMA . ".supplier s ON s.id = pi.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = s.supplier_term_id
        SET pi.due_date = DATE_ADD(pi.invoice_date, INTERVAL COALESCE(pt.days, 0) DAY)
        WHERE pi.id = ? AND pi.company_id = ? AND pi.invoice_date IS NOT NULL", [$purchase_invoice_id, $company_id]);
}

// Jatuh tempo AR/AP untuk query yang sudah join si/c atau pi/pt. Dipakai di SQL, bukan di PHP.
function sqlArDueDate(): string {
    return "COALESCE(si.due_date, DATE_ADD(si.invoice_date, INTERVAL COALESCE(c.customer_top_days, 0) DAY))";
}

function sqlApDueDate(): string {
    return "COALESCE(pi.due_date, DATE_ADD(pi.invoice_date, INTERVAL COALESCE(pt.days, 0) DAY))";
}
