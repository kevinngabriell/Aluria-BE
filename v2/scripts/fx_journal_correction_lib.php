<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Shared logic for the P0-1 FX journal correction (dry-run + actual apply).
 * Kept in one place so the script that WRITES to prod computes the exact same
 * corrected amounts as the dry-run report that was reviewed before applying.
 */

// A kurs/exchange_rate below this is almost certainly not a real IDR rate — it's
// either "not filled in" (0, meaning the invoice/payment really is in IDR) or a
// value mangled by the DetailPurchaseInvoice.js revise-kurs bug fixed alongside
// this script (typing "16.000" got parsed as 16 instead of 16000 by parseFloat).
const PLAUSIBLE_KURS_FLOOR = 100;

// Confirmed with the client on 2026-12-02 (see ~/Downloads/LIST DATA PERUBAHAN KURS.xlsx) —
// the real kurs for every journal_id that was flagged needs_review by effectiveRate() below.
// Keyed by general_journal.id. Once a journal_id is in here, its row is treated as confirmed,
// not needs_review, using this rate instead of the truncated one stored on the record.
const CONFIRMED_KURS = [
    '29a3b081-8c3a-11f1-93b5-525400d7fdd0' => 16397, // SI01038016 / VIK/25/I/0001
    '29a3a43d-8c3a-11f1-93b5-525400d7fdd0' => 16397, // 470521 / VIK/25/I/0002
    '29a3ab94-8c3a-11f1-93b5-525400d7fdd0' => 16397, // PMN250005TH / VIK/25/I/0003
    '29a3abde-8c3a-11f1-93b5-525400d7fdd0' => 16397, // PMN250008TH / VIK/25/I/0004
    '29a3b35c-8c3a-11f1-93b5-525400d7fdd0' => 16397, // 800558322 / VIK/25/I/0005
    '29a3ac28-8c3a-11f1-93b5-525400d7fdd0' => 16397, // PMN250012TH / VIK/25/II/0008
    '29a3a120-8c3a-11f1-93b5-525400d7fdd0' => 19750, // 24000649 RH / VIK/25/II/0009
    '29a3a3aa-8c3a-11f1-93b5-525400d7fdd0' => 19750, // 25008588 21 00048 / VIK/25/II/0010
    '29a3a3f4-8c3a-11f1-93b5-525400d7fdd0' => 19750, // 25010308 21 00048 / VIK/25/II/0011
    '29a39cf6-8c3a-11f1-93b5-525400d7fdd0' => 16397, // 250306RA0301 / VIK/25/III/0014
    '29a3ac72-8c3a-11f1-93b5-525400d7fdd0' => 16397, // PMN250017TH / VIK/25/III/0016
    '29a3a0cf-8c3a-11f1-93b5-525400d7fdd0' => 16397, // 235/12-2025 / VIK/25/VI/0023
    '29a3a186-8c3a-11f1-93b5-525400d7fdd0' => 15125, // 24014816 21 00048 / VIK/24/III/0022
    '29a3aa6d-8c3a-11f1-93b5-525400d7fdd0' => 16490, // PMN240026TH / VIK/24/IX/0056
    '29a3b038-8c3a-11f1-93b5-525400d7fdd0' => 16490, // SI01036395 / VIK/24/IX/0057
    '29a3a57d-8c3a-11f1-93b5-525400d7fdd0' => 16490, // 67218 / VIK/24/IX/0058
    '29a3a27c-8c3a-11f1-93b5-525400d7fdd0' => 16490, // 24017697 21 00048 / VIK/24/VI/0037
    '29a3aa24-8c3a-11f1-93b5-525400d7fdd0' => 16490, // PMN240020TH / VIK/24/VII/0046
    '29a3a1d6-8c3a-11f1-93b5-525400d7fdd0' => 16490, // 24016351 21 00048 / VIK/24/VII/0047
    '29a3a231-8c3a-11f1-93b5-525400d7fdd0' => 16490, // 24017367 21 00048 / VIK/24/VIII/0048
    '29a3aab6-8c3a-11f1-93b5-525400d7fdd0' => 16490, // PMN240028TH / VIK/24/X/0063
    '29a3ab47-8c3a-11f1-93b5-525400d7fdd0' => 16490, // PMN250002TH / VIK/24/X/0064
    '29a3a946-8c3a-11f1-93b5-525400d7fdd0' => 2294,  // IPHS20241209 / VIK/24/XI/0062
    '29a3b1b4-8c3a-11f1-93b5-525400d7fdd0' => 16490, // 25020085 / VIK/24/XI/0065
    '29a3afed-8c3a-11f1-93b5-525400d7fdd0' => 2294,  // SG-24100 / VIK/24/XI/0066
    '29a3a5c7-8c3a-11f1-93b5-525400d7fdd0' => 16490, // 69256 / VIK/24/XI/0067
    '29a3a73b-8c3a-11f1-93b5-525400d7fdd0' => 2294,  // HT-11SC0124110066 / VIK/24/XI/0068
    '29a3a488-8c3a-11f1-93b5-525400d7fdd0' => 17071, // 494356 / VIK/25/IX/0034
    '29a3a083-8c3a-11f1-93b5-525400d7fdd0' => 17071, // 228/12-2025 / VIK/25/VI/0024
];

function fxConnectProd(): mysqli {
    $conn = new mysqli('100.98.160.119', $_ENV['DB_USER'], $_ENV['DB_PASS'], 'aluria', 3306);
    if ($conn->connect_error) {
        fwrite(STDERR, "DB connection failed: {$conn->connect_error}\n");
        exit(1);
    }
    return $conn;
}

function effectiveRate(float $raw, ?string $journal_id = null): array {
    if ($journal_id !== null && isset(CONFIRMED_KURS[$journal_id])) {
        return [(float)CONFIRMED_KURS[$journal_id], false, true]; // confirmed by client
    }
    if ($raw <= 0) return [1.0, false, false];              // not filled -> treated as IDR, not valas
    if ($raw < PLAUSIBLE_KURS_FLOOR) return [$raw, true, false]; // suspiciously small -> needs manual review
    return [$raw, false, false];
}

function moneyFmt($n): string {
    return number_format((float)$n, 2, '.', ',');
}

/**
 * Finds every General Journal entry (purchase_invoice recognition + finance_payment
 * settlement) posted at face value instead of converted by kurs/exchange_rate, and
 * returns one row per mismatched journal with the correct amount and the diff.
 * Read-only (SELECT only). Does not write anything.
 */
function computeFxMismatchRows(mysqli $conn, ?string $company_id = null): array {
    $rows = [];

    $company_filter = $company_id ? "AND pi.company_id = '" . $conn->real_escape_string($company_id) . "'" : '';
    $result = $conn->query("
        SELECT pi.id, pi.invoice_display_number, pi.kurs, gj.id AS journal_id, po.po_display_number,
               (SELECT SUM(pii.total) FROM purchase_invoice_item pii WHERE pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL) AS total_fc,
               (SELECT ABS(gjd.amount) FROM general_journal_detail gjd WHERE gjd.general_journal_id = gj.id LIMIT 1) AS posted_amount
        FROM purchase_invoice pi
        JOIN general_journal gj ON gj.source_module = 'purchase_invoice' AND gj.source_document_id = pi.id AND gj.deleted_at IS NULL
        LEFT JOIN purchase_order po ON po.id = pi.purchase_order_id
        WHERE pi.deleted_at IS NULL $company_filter
        ORDER BY pi.company_id, pi.created_at
    ");
    while ($r = $result->fetch_assoc()) {
        $total_fc = (float)($r['total_fc'] ?? 0);
        if ($total_fc <= 0) continue;
        [$rate, $needs_review, $confirmed] = effectiveRate((float)$r['kurs'], $r['journal_id']);
        $corrected = round($total_fc * $rate, 2);
        $posted    = (float)$r['posted_amount'];
        $diff      = round($corrected - $posted, 2);
        if (abs($diff) < 0.01) continue; // already correct (kurs is 1/unused, or already fixed)

        $rows[] = [
            'keterangan'    => 'Pengakuan Hutang (invoice pembelian disetujui)',
            'source_module' => 'purchase_invoice',
            'no_invoice'    => $r['invoice_display_number'],
            'no_po'         => $r['po_display_number'] ?? '-',
            'journal_id'    => $r['journal_id'],
            'raw_kurs'      => $r['kurs'],
            'used_rate'     => $rate,
            'face_value'    => $total_fc,
            'posted_idr'    => $posted,
            'corrected_idr' => $corrected,
            'diff_idr'      => $diff,
            'needs_review'  => $needs_review ? 'YA - kurs terlihat salah ketik (kurang nol), konfirmasi kurs asli dulu' : ($confirmed ? 'Dikonfirmasi klien 2026-12-02' : ''),
        ];
    }

    $company_filter = $company_id ? "AND fp.company_id = '" . $conn->real_escape_string($company_id) . "'" : '';
    $result = $conn->query("
        SELECT fp.id, fp.invoice_number, fp.paid_amount, fp.exchange_rate, gj.id AS journal_id, po.po_display_number,
               (SELECT ABS(gjd.amount) FROM general_journal_detail gjd WHERE gjd.general_journal_id = gj.id LIMIT 1) AS posted_amount
        FROM finance_payment fp
        JOIN general_journal gj ON gj.source_module = 'finance_payment' AND gj.source_document_id = fp.id AND gj.deleted_at IS NULL
        LEFT JOIN purchase_invoice pi ON pi.invoice_display_number = fp.invoice_number AND pi.company_id = fp.company_id AND pi.deleted_at IS NULL
        LEFT JOIN purchase_order po ON po.id = pi.purchase_order_id
        WHERE fp.deleted_at IS NULL $company_filter
        ORDER BY fp.company_id, fp.payment_date
    ");
    while ($r = $result->fetch_assoc()) {
        $paid_fc = (float)$r['paid_amount'];
        if ($paid_fc <= 0) continue;
        [$rate, $needs_review, $confirmed] = effectiveRate((float)($r['exchange_rate'] ?? 0), $r['journal_id']);
        $corrected = round($paid_fc * $rate, 2);
        $posted    = (float)($r['posted_amount'] ?? 0);
        $diff      = round($corrected - $posted, 2);
        if (abs($diff) < 0.01) continue;

        $rows[] = [
            'keterangan'    => 'Pembayaran ke Supplier',
            'source_module' => 'finance_payment',
            'no_invoice'    => $r['invoice_number'],
            'no_po'         => $r['po_display_number'] ?? '-',
            'journal_id'    => $r['journal_id'],
            'raw_kurs'      => $r['exchange_rate'],
            'used_rate'     => $rate,
            'face_value'    => $paid_fc,
            'posted_idr'    => $posted,
            'corrected_idr' => $corrected,
            'diff_idr'      => $diff,
            'needs_review'  => $needs_review ? 'YA - kurs terlihat salah ketik (kurang nol), konfirmasi kurs asli dulu' : ($confirmed ? 'Dikonfirmasi klien 2026-12-02' : ''),
        ];
    }

    return $rows;
}
