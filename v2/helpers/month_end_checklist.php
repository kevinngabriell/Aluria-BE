<?php
// Checklist tutup bulan. Dipakai GET /month-end (menampilkan) dan POST /accounting-period (menolak penutupan
// selama masih ada yang 'fail'). Hanya membaca data.
//
// Status: ok, warn (perlu dicek, tidak menghalangi), atau fail (periode tidak bisa ditutup).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/tax_accounts.php';
require_once __DIR__ . '/document_common.php';
require_once __DIR__ . '/period_adjustment.php';

// Dokumen yang belum final pada tanggal bulan itu. Kunci status ada di tabel status (status_id berisi UUID),
// jadi kode 'DRAFT' tidak boleh dibandingkan langsung dengan status_id.
const MONTH_END_PENDING_DOCUMENTS = [
    ['sales_invoice',    'invoice_date',   DOCUMENT_STATUS_TABLE_SALES,    'Faktur penjualan',  'fail'],
    ['purchase_invoice', 'invoice_date',   DOCUMENT_STATUS_TABLE_PURCHASE, 'Faktur pembelian',  'fail'],
    ['sales_return',     'return_date',    DOCUMENT_STATUS_TABLE_SALES,    'Retur penjualan',   'fail'],
    ['purchase_return',  'return_date',    DOCUMENT_STATUS_TABLE_PURCHASE, 'Retur pembelian',   'fail'],
    ['purchase_receive', 'receiving_date', DOCUMENT_STATUS_TABLE_PURCHASE, 'Penerimaan barang', 'warn'],
    ['sales_delivery',   'delivery_date',  DOCUMENT_STATUS_TABLE_SALES,    'Surat jalan',       'warn'],
];

function monthEndCount($conn, string $sql, array $params): int {
    $row = dbOne($conn, $sql, $params);
    return (int)($row['c'] ?? 0);
}

function buildMonthEndChecklist($conn, string $company_id, $params): array {
    $month = trim((string)($params['month'] ?? '')) ?: date('Y-m');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        throw new InvalidArgumentException('month harus berformat YYYY-MM');
    }
    $start = $month . '-01';
    $end   = date('Y-m-t', strtotime($start));
    $app   = APP_SCHEMA;
    $today = date('Y-m-d');

    $checks = [];
    $add = function (string $key, string $label, string $status, int $count, string $detail) use (&$checks) {
        $checks[] = ['key' => $key, 'label' => $label, 'status' => $status, 'count' => $count, 'detail' => $detail];
    };

    // Status periode.
    $period = dbOne($conn, "SELECT status FROM $app.accounting_period WHERE company_id = ? AND period = ? AND deleted_at IS NULL LIMIT 1", [$company_id, $month]);
    $closed = ($period['status'] ?? 'open') === 'closed';
    $add('period_status', 'Periode sudah ditutup', $closed ? 'ok' : 'warn', $closed ? 0 : 1,
        $closed ? 'Periode ' . $month . ' sudah ditutup.' : 'Periode ' . $month . ' masih terbuka. Tutup lewat menu Periode setelah semua cek beres.');

    // Bulan yang belum berakhir belum bisa ditutup: transaksi berikutnya akan ditolak.
    $ended = $end < $today;
    $add('period_ended', 'Bulan sudah berakhir', $ended || $closed ? 'ok' : 'fail', $ended || $closed ? 0 : 1,
        $ended || $closed ? 'Semua tanggal bulan ini sudah lewat.' : "Bulan ini baru berakhir $end. Tutup setelah tanggal itu.");

    // Periode ditutup berurutan, supaya saldo awal bulan ini tidak berubah lagi.
    $earlier = dbAll($conn, "SELECT x.period FROM (SELECT DISTINCT DATE_FORMAT(transaction_date, '%Y-%m') AS period FROM $app.general_journal
            WHERE company_id = ? AND transaction_status = 'posted' AND deleted_at IS NULL AND transaction_date < ?) x
        LEFT JOIN $app.accounting_period ap ON ap.company_id = ? AND ap.period = x.period AND ap.deleted_at IS NULL AND ap.status = 'closed'
        WHERE ap.period IS NULL ORDER BY x.period", [$company_id, $start, $company_id]);
    $add('earlier_periods', 'Bulan sebelumnya sudah ditutup', $earlier ? 'fail' : 'ok', count($earlier),
        $earlier ? count($earlier) . " bulan sebelumnya masih terbuka, mulai {$earlier[0]['period']}. Tutup berurutan." : 'Tidak ada bulan sebelumnya yang masih terbuka.');

    // Dokumen yang belum final pada tanggal bulan itu.
    $pending_docs = 0;
    foreach (MONTH_END_PENDING_DOCUMENTS as [$table, $date_col, $status_table, $label, $severity]) {
        $n = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.$table d JOIN $app.$status_table st ON st.id = d.status_id
            WHERE d.company_id = ? AND d.$date_col BETWEEN ? AND ? AND d.deleted_at IS NULL
              AND (st.status_code IN (?, ?) OR st.status_name IN ('Submitted', 'Pending Approval'))",
            [$company_id, $start, $end, documentStatusCode('Draft'), documentStatusCode('Menunggu Approval')]);
        $pending_docs += $n;
        if ($n > 0) {
            $add("draft_$table", "$label belum final", $severity, $n, "$n dokumen $label bulan ini masih draft atau menunggu persetujuan. Setujui atau batalkan sebelum tutup.");
        }
    }
    if ($pending_docs === 0) {
        $add('draft_documents', 'Tidak ada dokumen draft', 'ok', 0, 'Semua dokumen bulan ini sudah diproses.');
    }

    // Pembayaran, voucher, dan jurnal manual yang belum final. Setelah periode ditutup, ketiganya tidak bisa diposting lagi.
    foreach ([
        ['finance_payment', 'payment_date', "transaction_status IN ('draft', 'submitted', 'partially_approved') AND deleted_at IS NULL", 'pending_payments', 'pembayaran', 'Pembayaran sudah final'],
        ['finance_transaction', 'transaction_date', "transaction_status IN ('draft', 'submitted', 'partially_approved') AND deleted_at IS NULL", 'pending_vouchers', 'voucher kas/bank', 'Voucher kas/bank sudah final'],
        ['general_journal_request', 'transaction_date', "status = 'submitted'", 'pending_manual_journals', 'usulan jurnal manual', 'Usulan jurnal manual sudah final'],
    ] as [$table, $date_col, $condition, $key, $noun, $label]) {
        $n = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.$table WHERE company_id = ? AND $date_col BETWEEN ? AND ? AND $condition", [$company_id, $start, $end]);
        $add($key, $label, $n > 0 ? 'fail' : 'ok', $n, $n > 0 ? "$n $noun bulan ini belum final. Setujui atau tolak sebelum tutup." : "Tidak ada $noun yang tertunda.");
    }
    $void_requests = monthEndCount($conn, "SELECT (SELECT COUNT(*) FROM $app.finance_payment WHERE company_id = ? AND payment_date BETWEEN ? AND ? AND void_status IS NOT NULL AND deleted_at IS NULL)
        + (SELECT COUNT(*) FROM $app.finance_transaction WHERE company_id = ? AND transaction_date BETWEEN ? AND ? AND void_status IS NOT NULL AND deleted_at IS NULL) AS c",
        [$company_id, $start, $end, $company_id, $start, $end]);
    if ($void_requests > 0) {
        $add('pending_voids', 'Permintaan void menunggu persetujuan', 'warn', $void_requests, "$void_requests permintaan void menunggu persetujuan. Pembaliknya bertanggal hari disetujui.");
    }

    // Jurnal yang tersimpan tetapi belum posted.
    $unposted = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.general_journal
        WHERE company_id = ? AND transaction_date BETWEEN ? AND ? AND transaction_status <> 'posted' AND deleted_at IS NULL",
        [$company_id, $start, $end]);
    $add('unposted_journals', 'Jurnal belum diposting', $unposted > 0 ? 'warn' : 'ok', $unposted,
        $unposted > 0 ? "$unposted jurnal bulan ini belum posted. Cek jurnal manual yang menunggu persetujuan." : 'Semua jurnal bulan ini sudah posted.');

    // Jurnal posted yang tidak seimbang (debit-equivalent sum bukan nol).
    $unbalanced = monthEndCount($conn, "SELECT COUNT(*) AS c FROM (
            SELECT gj.id FROM $app.general_journal gj
            JOIN $app.general_journal_detail d ON d.general_journal_id = gj.id AND d.deleted_at IS NULL
            JOIN $app.account_code ac ON ac.id = d.account_code_id
            WHERE gj.company_id = ? AND gj.transaction_status = 'posted' AND gj.deleted_at IS NULL
              AND gj.transaction_date BETWEEN ? AND ?
            GROUP BY gj.id
            HAVING ROUND(SUM(CASE WHEN ac.account_type IN ('asset', 'expense') THEN d.amount ELSE -d.amount END), 2) <> 0
        ) x", [$company_id, $start, $end]);
    $add('unbalanced_journals', 'Jurnal posted seimbang', $unbalanced === 0 ? 'ok' : 'fail', $unbalanced,
        $unbalanced === 0 ? 'Semua jurnal bulan ini seimbang.' : "$unbalanced jurnal tidak seimbang. Periksa sebelum laporan dipakai.");

    // Baris jurnal yang akunnya tidak ada di master akun (tidak masuk neraca saldo).
    $unmapped = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.general_journal_detail d
        JOIN $app.general_journal gj ON gj.id = d.general_journal_id AND gj.transaction_status = 'posted' AND gj.deleted_at IS NULL
        LEFT JOIN $app.account_code ac ON ac.id = d.account_code_id
        WHERE gj.company_id = ? AND gj.transaction_date BETWEEN ? AND ? AND d.deleted_at IS NULL AND ac.id IS NULL",
        [$company_id, $start, $end]);
    $add('unmapped_lines', 'Semua baris jurnal punya akun', $unmapped === 0 ? 'ok' : 'fail', $unmapped,
        $unmapped === 0 ? 'Semua baris jurnal terpetakan ke akun.' : "$unmapped baris jurnal memakai akun yang tidak ada.");

    // Akun PPN sudah dipetakan (rekap PPN bergantung pada ini).
    $ppn_out = findAccountByRole($conn, $company_id, 'ppn_output');
    $ppn_in  = findAccountByRole($conn, $company_id, 'ppn_input');
    $missing = ($ppn_out === null ? 1 : 0) + ($ppn_in === null ? 1 : 0);
    $add('ppn_accounts', 'Akun PPN keluaran dan masukan sudah dipetakan', $missing === 0 ? 'ok' : 'warn', $missing,
        $missing === 0 ? 'Akun PPN sudah dipetakan.' : 'Ada akun PPN yang belum dipetakan. Rekap PPN akan tidak lengkap.');

    // Pembalik otomatis yang jatuh tempo sampai akhir bulan tapi belum diposting.
    $due = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.general_journal
        WHERE company_id = ? AND transaction_status = 'posted' AND deleted_at IS NULL
          AND auto_reverse_on IS NOT NULL AND auto_reverse_on <= ? AND auto_reversed_journal_id IS NULL",
        [$company_id, $end]);
    $add('auto_reversals_due', 'Pembalik otomatis sudah diposting', $due === 0 ? 'ok' : 'warn', $due,
        $due === 0 ? 'Tidak ada pembalik yang tertunda.' : "$due pembalik jatuh tempo belum diposting. Jalankan pembalikan otomatis.");

    // Persediaan dan saldo valas akhir bulan. Bulan yang sudah ditutup tidak bisa disesuaikan lagi, jadi hanya peringatan.
    $costing = getLandedCostMethod($conn, $company_id);
    if ($costing === 'manual') {
        $inv = computeInventoryAdjustment($conn, $company_id, inventoryAdjustmentDate($month));
        if ($inv['status'] !== 'skip') {
            $open = in_array($inv['status'], ['ok', 'error'], true);
            $add('inventory_adjustment', 'Persediaan sudah disesuaikan', $open ? ($closed ? 'warn' : 'fail') : 'ok', $open ? 1 : 0,
                $inv['status'] === 'ok'
                    ? 'HPP bulan ini masih memuat nilai pembelian. Posting penyesuaian persediaan (pengaruh kumulatif ke HPP Rp ' . number_format((float)$inv['cogs_adjust'], 2, ',', '.') . ').'
                    : ($inv['status'] === 'error' ? $inv['message'] . '.' : 'Persediaan di buku besar sama dengan nilai stok gudang.'));
        }
    }
    $fx   = previewFxRevaluation($conn, $company_id, $end);
    $open = in_array($fx['status'], ['ready', 'error'], true);
    $add('fx_revaluation', 'Saldo valas sudah direvaluasi', $open ? ($closed ? 'warn' : 'fail') : 'ok', $open ? max(1, count($fx['errors'])) : 0,
        $fx['status'] === 'none' ? 'Tidak ada saldo valas pada akhir bulan ini.'
            : ($fx['status'] === 'done' ? 'Saldo valas sudah dinilai dengan kurs penutupan.'
            : ($fx['status'] === 'ready' ? 'Kurs penutupan sudah diisi. Posting revaluasi sebelum tutup.' : implode('; ', $fx['errors']) . '.')));

    // Anggaran tahun ini sudah diisi (informasi untuk laporan anggaran vs realisasi).
    $year = (int)substr($month, 0, 4);
    $budget = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.budget WHERE company_id = ? AND budget_year = ? AND deleted_at IS NULL", [$company_id, $year]);
    $add('budget', 'Anggaran tahun ini sudah diisi', $budget > 0 ? 'ok' : 'warn', $budget > 0 ? 0 : 1,
        $budget > 0 ? "Anggaran $year sudah ada." : "Anggaran $year belum diisi. Laporan anggaran vs realisasi akan kosong.");

    $fails = count(array_filter($checks, fn($c) => $c['status'] === 'fail'));
    $warns = count(array_filter($checks, fn($c) => $c['status'] === 'warn'));

    return [
        'month'  => $month,
        'ready'  => $fails === 0,
        'summary'=> ['fail' => $fails, 'warn' => $warns, 'ok' => count($checks) - $fails - $warns],
        'checks' => $checks,
    ];
}

/** Menolak penutupan periode selama checklist-nya masih punya 'fail'. */
function assertPeriodCanBeClosed($conn, string $company_id, string $month): void {
    $list  = buildMonthEndChecklist($conn, $company_id, ['month' => $month]);
    $fails = array_values(array_filter($list['checks'], fn($c) => $c['status'] === 'fail'));
    if ($fails) {
        throw new BusinessRuleException("Periode $month belum bisa ditutup. " . implode(' ', array_map(fn($c) => $c['detail'], $fails)), 409);
    }
}
