<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';
require_once __DIR__ . '/../../helpers/document_common.php';

// R2-BE-97: checklist tutup bulan. Hanya membaca data; tidak mengubah apa pun.
//
//   GET /month-end?month=YYYY-MM   (reports.general_ledger.view)
//
// Setiap cek punya status: ok, warn (perlu dicek, tidak menghalangi), atau fail (sebaiknya beres sebelum tutup).
// 'ready' = true bila tidak ada yang fail. Penutupan periode tetap dilakukan di finance/accounting-period.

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
    $draft = documentStatusCode('Draft');

    $checks = [];
    $add = function (string $key, string $label, string $status, int $count, string $detail) use (&$checks) {
        $checks[] = ['key' => $key, 'label' => $label, 'status' => $status, 'count' => $count, 'detail' => $detail];
    };

    // 1. Status periode.
    $period = dbOne($conn, "SELECT status FROM $app.accounting_period WHERE company_id = ? AND period = ? AND deleted_at IS NULL LIMIT 1", [$company_id, $month]);
    $closed = ($period['status'] ?? 'open') === 'closed';
    $add('period_status', 'Periode sudah ditutup', $closed ? 'ok' : 'warn', $closed ? 0 : 1,
        $closed ? 'Periode ' . $month . ' sudah ditutup.' : 'Periode ' . $month . ' masih terbuka. Tutup lewat menu Periode setelah semua cek beres.');

    // 2. Dokumen masih draft pada tanggal bulan itu.
    $draft_count = 0;
    foreach ([
        ['sales_invoice', 'invoice_date', 'Faktur penjualan'],
        ['purchase_invoice', 'invoice_date', 'Faktur pembelian'],
        ['sales_return', 'return_date', 'Retur penjualan'],
        ['purchase_return', 'return_date', 'Retur pembelian'],
    ] as [$table, $date_col, $label]) {
        $n = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.$table WHERE company_id = ? AND $date_col BETWEEN ? AND ? AND status_id = ? AND deleted_at IS NULL",
            [$company_id, $start, $end, $draft]);
        $draft_count += $n;
        if ($n > 0) {
            $add("draft_$table", "$label masih draft", 'fail', $n, "$n dokumen $label bulan ini masih draft. Setujui atau batalkan sebelum tutup.");
        }
    }
    if ($draft_count === 0) {
        $add('draft_documents', 'Tidak ada dokumen draft', 'ok', 0, 'Semua dokumen bulan ini sudah diproses.');
    }

    // 3. Jurnal belum posted pada bulan itu (menunggu persetujuan atau tertahan).
    $unposted = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.general_journal
        WHERE company_id = ? AND transaction_date BETWEEN ? AND ? AND transaction_status <> 'posted' AND deleted_at IS NULL",
        [$company_id, $start, $end]);
    $add('unposted_journals', 'Jurnal belum diposting', $unposted > 0 ? 'warn' : 'ok', $unposted,
        $unposted > 0 ? "$unposted jurnal bulan ini belum posted. Cek jurnal manual yang menunggu persetujuan." : 'Semua jurnal bulan ini sudah posted.');

    // 4. Jurnal posted yang tidak seimbang (debit-equivalent sum bukan nol).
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

    // 5. Baris jurnal yang akunnya tidak ada di master akun (tidak masuk neraca saldo).
    $unmapped = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.general_journal_detail d
        JOIN $app.general_journal gj ON gj.id = d.general_journal_id AND gj.transaction_status = 'posted' AND gj.deleted_at IS NULL
        LEFT JOIN $app.account_code ac ON ac.id = d.account_code_id
        WHERE gj.company_id = ? AND gj.transaction_date BETWEEN ? AND ? AND d.deleted_at IS NULL AND ac.id IS NULL",
        [$company_id, $start, $end]);
    $add('unmapped_lines', 'Semua baris jurnal punya akun', $unmapped === 0 ? 'ok' : 'fail', $unmapped,
        $unmapped === 0 ? 'Semua baris jurnal terpetakan ke akun.' : "$unmapped baris jurnal memakai akun yang tidak ada.");

    // 6. Akun PPN sudah dipetakan (rekap PPN bergantung pada ini).
    $ppn_out = findAccountByRole($conn, $company_id, 'ppn_output');
    $ppn_in  = findAccountByRole($conn, $company_id, 'ppn_input');
    $missing = ($ppn_out === null ? 1 : 0) + ($ppn_in === null ? 1 : 0);
    $add('ppn_accounts', 'Akun PPN keluaran dan masukan sudah dipetakan', $missing === 0 ? 'ok' : 'warn', $missing,
        $missing === 0 ? 'Akun PPN sudah dipetakan.' : 'Ada akun PPN yang belum dipetakan. Rekap PPN akan tidak lengkap.');

    // 7. Pembalik otomatis yang jatuh tempo sampai akhir bulan tapi belum diposting.
    $due = monthEndCount($conn, "SELECT COUNT(*) AS c FROM $app.general_journal
        WHERE company_id = ? AND transaction_status = 'posted' AND deleted_at IS NULL
          AND auto_reverse_on IS NOT NULL AND auto_reverse_on <= ? AND auto_reversed_journal_id IS NULL",
        [$company_id, $end]);
    $add('auto_reversals_due', 'Pembalik otomatis sudah diposting', $due === 0 ? 'ok' : 'warn', $due,
        $due === 0 ? 'Tidak ada pembalik yang tertunda.' : "$due pembalik jatuh tempo belum diposting. Jalankan pembalikan otomatis.");

    // 8. Anggaran tahun ini sudah diisi (informasi untuk laporan anggaran vs realisasi).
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

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.general_ledger.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    jsonResponse(200, 'Month-end checklist found', buildMonthEndChecklist($conn, $company_id, $_GET));
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
