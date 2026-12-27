<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Koreksi faktur penjualan PPN 11/12 yang sudah diposting dengan PPN 12% penuh (seharusnya efektif 11%).
 *
 * Default = DRY-RUN: hanya SELECT, mencetak koreksi per faktur.
 * --apply : satu transaksi untuk semua faktur yang siap. Per faktur:
 *   1. Jurnal 'sales_invoice_tax_correction': Dr PPN Keluaran / Cr Piutang sampai sisa tagihan habis; kelebihannya
 *      Cr Uang Muka Pelanggan, karena sudah dibayar dan harus dikembalikan ke pelanggan.
 *   2. Tagihan (baris baseline finance_payment) dikurangi sebesar bagian piutang.
 *   3. sales_invoice.tax_method menjadi 'ppn_master', jadi faktur tampil 11% dan retur berikutnya memakai 11%.
 *
 * Jurnal koreksi dipakai, bukan void lalu terbit ulang: void ditolak selama faktur masih punya retur atau
 * pembayaran. Retur lama tetap seperti saat diposting; kelebihan PPN-nya sudah diperhitungkan di sini.
 * Tanggal jurnal = --date (default hari ini), atau tanggal faktur kalau lebih baru. Periodenya harus terbuka.
 * Faktur yang sudah punya nomor Faktur Pajak juga perlu Faktur Pajak Pengganti (di luar aplikasi).
 * Aman diulang: faktur yang sudah dikoreksi tidak terpilih lagi.
 *
 * Usage:
 *   php v2/scripts/correct_sales_ppn_11_12.php --company=<company_id> [--date=YYYY-MM-DD] [--apply] [--host=<db_host>]
 *
 * Exit code: 0 = semua siap/selesai, 2 = ada faktur yang ditahan (alasannya dicetak).
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php'; // fxConnect(), fxTargetLabel(), fxConfirmTarget()
require_once __DIR__ . '/sales_correction_lib.php';
require_once __DIR__ . '/../helpers/general_journal.php';
require_once __DIR__ . '/../helpers/finance_payment.php';
require_once __DIR__ . '/../helpers/invoice_void.php';
require_once __DIR__ . '/../helpers/invoice_tax_split.php';
require_once __DIR__ . '/../helpers/tax_accounts.php';
require_once __DIR__ . '/../helpers/audit_log.php';

const PPN_CORRECTION_USERNAME = 'correct-sales-ppn-11-12';
const PPN_CORRECTION_MODULE   = 'sales_invoice_tax_correction';

/** Faktur 11/12 yang sudah diposting dengan metode 12% penuh dan belum dikoreksi. */
function ppnCorrectionCandidates(mysqli $conn, string $company_id): array {
    $app  = APP_SCHEMA;
    $rows = dbAll($conn, "SELECT si.id, si.invoice_display_number AS number, si.invoice_date, si.kurs, si.customer_id,
            si.tax_invoice_number, si.tax_method, pt.ppn_percentage, pt.ppn_name
        FROM $app.sales_invoice si
        JOIN $app.sales_status ss ON ss.id = si.status_id AND ss.status_code = 'APPROVED'
        JOIN $app.sales_order so ON so.id = si.sales_order_id AND so.company_id = si.company_id
        JOIN $app.ppn_type pt ON pt.id = so.ppn_type_id
        WHERE si.company_id = ? AND si.deleted_at IS NULL
          AND NOT EXISTS (SELECT 1 FROM $app.general_journal c WHERE c.company_id = si.company_id AND c.source_module = ?
              AND c.source_document_id = si.id AND c.deleted_at IS NULL)
        ORDER BY si.invoice_date, si.id", [$company_id, PPN_CORRECTION_MODULE]);
    $default = getSalesInvoiceTaxMethod($conn, $company_id);
    return array_values(array_filter($rows, fn($r) => ppnIsElevenTwelfths((float)$r['ppn_percentage'], $r['ppn_name'])
        && ($r['tax_method'] ?: $default) === 'item_tax'));
}

/** Rencana koreksi satu faktur. 'hold' berisi alasan kalau tidak bisa dikoreksi otomatis. Hanya membaca. */
function planPpnCorrection(mysqli $conn, string $company_id, array $si, string $date): array {
    $app      = APP_SCHEMA;
    $items    = dbAll($conn, "SELECT quantity, unit_price, tax FROM $app.sales_invoice_item WHERE sales_invoice_id = ? AND deleted_at IS NULL", [$si['id']]);
    $ret_rows = dbAll($conn, "SELECT r.return_display_number, r.refund_method, ss.status_code, i.amount, i.ppn_amount
        FROM $app.sales_return r
        JOIN $app.sales_status ss ON ss.id = r.status_id
        JOIN $app.sales_return_item i ON i.sales_return_id = r.id AND i.deleted_at IS NULL
        WHERE r.sales_invoice_id = ? AND r.company_id = ? AND r.deleted_at IS NULL", [$si['id'], $company_id]);
    $returns  = array_values(array_filter($ret_rows, fn($r) => $r['status_code'] === 'APPROVED'));

    $plan = ['si' => $si, 'returns' => count($returns), 'hold' => null]
        + salesPpnExcess($items, $returns, (float)$si['ppn_percentage'], (string)$si['ppn_name']);
    $plan['date'] = max($date, substr((string)$si['invoice_date'], 0, 10));

    $receivable = getDefaultAccountCode($conn, $company_id, 'is_default_receivable');
    $ppn        = findAccountByRole($conn, $company_id, 'ppn_output');
    $credit     = getDefaultAccountCode($conn, $company_id, 'is_default_customer_advance');
    $posted     = [];
    foreach (dbAll($conn, "SELECT d.account_code_id, SUM(d.amount) AS amount FROM $app.general_journal_detail d
            JOIN $app.general_journal j ON j.id = d.general_journal_id AND j.deleted_at IS NULL AND j.transaction_status = 'posted'
            WHERE j.company_id = ? AND j.source_module = 'sales_invoice' AND j.source_document_id = ? AND d.deleted_at IS NULL
            GROUP BY d.account_code_id", [$company_id, $si['id']]) as $row) {
        $posted[$row['account_code_id']] = (string)$row['amount'];
    }

    // Sisa tagihan dan pembayaran yang masih menunggu approval, per pelanggan + nomor faktur.
    $bal     = dbOne($conn, "SELECT b.outstanding FROM (" . financeInvoiceBalanceSql('customer_id',
        mysqli_real_escape_string($conn, $company_id), mysqli_real_escape_string($conn, (string)$si['customer_id'])) . ") b
        WHERE b.invoice_number = ?", [$si['number']]);
    $pending = dbOne($conn, "SELECT COALESCE(SUM(" . FINANCE_PAYMENT_SETTLEMENT_ROW_SQL . "), 0) AS total FROM $app.finance_payment
        WHERE company_id = ? AND customer_id = ? AND invoice_number = ? AND payment_date IS NOT NULL AND deleted_at IS NULL
          AND transaction_status IN ('draft', 'submitted', 'partially_approved')", [$company_id, $si['customer_id'], $si['number']]);
    $plan['outstanding'] = bcadd((string)($bal['outstanding'] ?? '0'), '0', 2);
    $plan['pending']     = bcadd((string)$pending['total'], '0', 2);
    $plan += salesPpnExcessSplit($plan['excess'], $plan['outstanding']);
    $plan['accounts'] = ['ppn' => $ppn['id'] ?? null, 'receivable' => $receivable['id'] ?? null, 'credit' => $credit['id'] ?? null];

    $kurs  = (string)($si['kurs'] ?? '');
    $after = bcsub($plan['outstanding'], $plan['receivable'], 2);
    $plan['hold'] = match (true) {
        bccomp($plan['excess'], '0', 2) <= 0 => 'tidak ada kelebihan PPN',
        $kurs !== '' && bccomp($kurs, '0', 6) > 0 && bccomp($kurs, '1', 6) !== 0 => 'faktur valas, koreksi manual',
        !$receivable || !$ppn => 'akun default piutang atau PPN Keluaran belum ada',
        bccomp($posted[$receivable['id']] ?? '0', $plan['total_posted'], 2) !== 0
            || bccomp($posted[$ppn['id']] ?? '0', $plan['ppn_posted'], 2) !== 0 => 'jurnal faktur tidak sama dengan hitungan 12%, periksa manual',
        !$bal => 'baris tagihan (baseline) tidak ditemukan',
        in_array('DRAFT', array_column($ret_rows, 'status_code'), true) => 'ada retur Draft dengan PPN 12%, tolak atau selesaikan dulu',
        bccomp($plan['pending'], $after, 2) > 0 => "pembayaran menunggu approval {$plan['pending']} melebihi sisa tagihan setelah koreksi $after, tolak lalu buat ulang dengan nilai benar",
        bccomp($plan['customer_credit'], '0', 2) > 0 && !$credit => 'akun default uang muka pelanggan belum diatur',
        isAccountingPeriodClosed($conn, $company_id, $plan['date']) => "periode {$plan['date']} sudah ditutup",
        default => null,
    };
    return $plan;
}

function applyPpnCorrection(mysqli $conn, string $company_id, array $plan): void {
    $app = APP_SCHEMA;
    $si  = $plan['si'];
    $acc = $plan['accounts'];
    $gj  = postGeneralJournalEntry($conn, $company_id, $plan['date'], "Koreksi PPN 11/12 faktur {$si['number']}",
        PPN_CORRECTION_MODULE, $si['id'], salesPpnCorrectionLines($plan, $acc['ppn'], $acc['receivable'], $acc['credit']), PPN_CORRECTION_USERNAME);
    $now = date('Y-m-d H:i:s');
    if (bccomp($plan['receivable'], '0', 2) > 0) {
        dbExec($conn, "UPDATE $app.finance_payment SET due_amount = due_amount - ?, updated_by = ?, updated_at = ?
            WHERE company_id = ? AND customer_id = ? AND invoice_number = ? AND payment_date IS NULL AND deleted_at IS NULL",
            [$plan['receivable'], PPN_CORRECTION_USERNAME, $now, $company_id, $si['customer_id'], $si['number']]);
    }
    dbExec($conn, "UPDATE $app.sales_invoice SET tax_method = 'ppn_master', updated_by = ?, updated_at = ? WHERE id = ? AND company_id = ?",
        [PPN_CORRECTION_USERNAME, $now, $si['id'], $company_id]);
    insertAuditLog($conn, $company_id, 'sales_invoice', $si['id'], 'updated', PPN_CORRECTION_USERNAME, "Koreksi PPN 11/12, jurnal $gj",
        auditFieldDiff(['tax_method' => $si['tax_method']], ['tax_method' => 'ppn_master']));
}

$opts       = getopt('', ['company:', 'date:', 'apply', 'host:']);
$company_id = (string)($opts['company'] ?? '');
$date       = (string)($opts['date'] ?? date('Y-m-d'));
$apply      = array_key_exists('apply', $opts);
$parsed     = DateTime::createFromFormat('Y-m-d', $date);
if ($company_id === '' || !$parsed || $parsed->format('Y-m-d') !== $date) {
    fwrite(STDERR, "Wajib --company=<company_id>. --date harus YYYY-MM-DD yang valid.\n");
    exit(1);
}

$conn = fxConnect($opts['host'] ?? null);
echo 'Target DB: ' . fxTargetLabel($conn) . "\n";
echo 'Mode: ' . ($apply ? 'APPLY (menulis ke database)' : 'DRY-RUN (tanpa tulisan)') . "\n\n";
if ($apply) fxConfirmTarget($conn);

$ready = $held = 0;
$sum   = ['excess' => '0.00', 'receivable' => '0.00', 'customer_credit' => '0.00'];
if ($apply) txBegin($conn);
try {
    foreach (ppnCorrectionCandidates($conn, $company_id) as $si) {
        if ($apply) {
            dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".sales_invoice WHERE id = ? FOR UPDATE", [$si['id']]);
            lockFinanceInvoiceDue($conn, $company_id, 'customer_id', (string)$si['customer_id'], (string)$si['number']);
        }
        $p = planPpnCorrection($conn, $company_id, $si, $date);
        printf("%s  (%s)\n", $si['number'], substr((string)$si['invoice_date'], 0, 10));
        printf("  DPP %s | PPN diposting %s | PPN benar %s | kelebihan PPN di %d baris retur %s\n",
            moneyFmt($p['dpp']), moneyFmt($p['ppn_posted']), moneyFmt($p['ppn_correct']), $p['returns'], moneyFmt($p['return_ppn_excess']));
        printf("  Sisa tagihan %s | menunggu approval %s\n", moneyFmt($p['outstanding']), moneyFmt($p['pending']));
        printf("  Koreksi %s: Dr PPN Keluaran %s / Cr Piutang %s / Cr Uang Muka Pelanggan %s\n",
            $p['date'], moneyFmt($p['excess']), moneyFmt($p['receivable']), moneyFmt($p['customer_credit']));
        if (!empty($si['tax_invoice_number'])) echo "  Perlu Faktur Pajak Pengganti untuk {$si['tax_invoice_number']}\n";
        if ($p['hold'] !== null) {
            $held++;
            echo "  [DITAHAN] {$p['hold']}\n\n";
            continue;
        }
        if ($apply) applyPpnCorrection($conn, $company_id, $p);
        $ready++;
        foreach ($sum as $k => $v) $sum[$k] = bcadd($v, $p[$k], 2);
        echo $apply ? "  [DIPOSTING]\n\n" : "  [SIAP]\n\n";
    }
    if ($apply) txCommit($conn);
} catch (Throwable $e) {
    if ($apply) txRollback($conn);
    fwrite(STDERR, "GAGAL, tidak ada yang tersimpan: {$e->getMessage()}\n");
    exit(1);
}

printf("%s: %d faktur, kelebihan PPN %s (piutang %s, dikembalikan ke pelanggan %s). Ditahan: %d.\n",
    $apply ? 'Diposting' : 'Siap', $ready, moneyFmt($sum['excess']), moneyFmt($sum['receivable']), moneyFmt($sum['customer_credit']), $held);
exit($held ? 2 : 0);
