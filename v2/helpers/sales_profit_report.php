<?php

// ── Definisi bersama laporan profitabilitas (BE-RPT-10) ───────────────────────
// Dipakai oleh laporan HPP (reports/cogs-report), analytics keuangan, dan dashboard.
//  - Tanggal dokumen = tanggal SO (so_date). Profit tanpa SO memakai tanggal input (created_at).
//    Filter periode memakai tanggal dokumen, bukan waktu input.
//  - Hanya profit berstatus APPROVED.
//  - landed_cost adalah biaya PER UNIT (lihat calculateSalesProfitTotal: quantity * (price - landed_cost)),
//    jadi HPP per baris = landed_cost * quantity.
//  - Margin = laba kotor / pendapatan. Satu rumus, dipakai di semua laporan.
//  - Produk dikelompokkan per product_id. Nama produk hanya label, supaya rename tidak memecah histori
//    dan dua produk dengan nama sama tidak tergabung.

const SALES_PROFIT_DOC_DATE_SQL = "COALESCE(so.so_date, DATE(sp.created_at))";

// Kunci grup per produk. Item tanpa product_id (input manual) dikelompokkan per nama.
const SALES_PROFIT_PRODUCT_KEY_SQL = "COALESCE(CAST(spi.product_id AS CHAR), CONCAT('name:', spi.product_name))";

// FROM untuk laporan profitabilitas. Alias: sp (profit), spi (item), ss (status), so (SO asal).
function salesProfitApprovedFromSql(): string {
    return APP_SCHEMA . ".sales_profit sp
        JOIN " . APP_SCHEMA . ".sales_profit_item spi ON spi.sales_profit_id = sp.id AND spi.deleted_at IS NULL
        JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = sp.status_id AND ss.status_code = 'APPROVED'
        LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id";
}

// Margin laba kotor dalam persen. Pendapatan nol menghasilkan 0.
function salesProfitMarginPercent(string $revenue, string $gross_profit) {
    return bccomp($revenue, '0', 2) > 0 ? round((float)bcdiv($gross_profit, $revenue, 8) * 100, 2) : 0;
}
