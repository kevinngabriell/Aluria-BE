<?php

// Aturan saldo buku besar yang dipakai bersama oleh Buku Besar dan Neraca Saldo, supaya saldo awal,
// mutasi, dan saldo akhir per akun selalu sama di kedua laporan. Hanya fungsi murni (tanpa koneksi DB),
// jadi bisa diuji lewat tests/ledger_balance_test.php.

require_once __DIR__ . '/posted_ledger.php'; // trialBalanceDebitEquivalent

// Baris virtual ekuitas: laba (rugi) yang terkumpul sebelum 1 Januari tahun date_from. Labelnya sama dengan Neraca.
const LEDGER_RETAINED_EARNINGS_LABEL = 'Laba Ditahan';

// Awal tahun buku untuk akun nominal. Belum ada setting tahun fiskal, jadi tahun buku = tahun kalender.
function ledgerNominalYearStart(string $date_from): string {
    return substr($date_from, 0, 4) . '-01-01';
}

// BE-RPT-11: kondisi mutasi untuk saldo awal (sebelum date_from).
// Akun neraca (aset, liabilitas, ekuitas) membawa saldo dari awal waktu.
// Akun nominal (pendapatan, beban) hanya membawa mutasi sejak 1 Januari tahun date_from, karena saldonya
// ditutup tiap tahun. Laba tahun-tahun sebelumnya pindah ke baris virtual Laba Ditahan (lihat di bawah).
// $account_type_expr: ekspresi SQL untuk tipe akun (kolom, atau literal '...').
function glOpeningCondition(string $account_type_expr, string $date_column, string $date_from): string {
    $nominal_from = ledgerNominalYearStart($date_from);
    return "$date_column < '$date_from' AND ($account_type_expr NOT IN ('revenue', 'expense') OR $date_column >= '$nominal_from')";
}

// Kebalikan glOpeningCondition() untuk akun nominal: mutasi tahun-tahun sebelum tahun date_from.
// Bagian ini tidak ada di saldo awal akun mana pun, jadi harus tampil sebagai Laba Ditahan supaya seimbang.
function ledgerPriorYearCondition(string $account_type_expr, string $date_column, string $date_from): string {
    $nominal_from = ledgerNominalYearStart($date_from);
    return "$account_type_expr IN ('revenue', 'expense') AND $date_column < '$nominal_from'";
}

// Laba (rugi) tahun-tahun sebelumnya dari baris ['account_type', 'prior_year_net'] per akun: pendapatan - beban.
// Kalau tahun lama sudah ditutup lewat jurnal penutup, hasilnya nol dan baris virtual tidak tampil.
function ledgerRetainedEarnings(array $rows): string {
    $total = '0.00';
    foreach ($rows as $row) {
        $net = bcadd((string)($row['prior_year_net'] ?? '0'), '0', 2);
        if ($row['account_type'] === 'revenue') {
            $total = bcadd($total, $net, 2);
        } elseif ($row['account_type'] === 'expense') {
            $total = bcsub($total, $net, 2);
        }
    }
    return $total;
}

// Memisahkan net normal akun menjadi kolom debit dan kredit (debit-equivalent). Untuk saldo awal dan saldo akhir.
function trialBalanceSplitSide(string $account_type, string $net): array {
    $dr_eq = trialBalanceDebitEquivalent($account_type, bcadd($net, '0', 2));
    return [
        'debit'  => bccomp($dr_eq, '0', 2) > 0 ? $dr_eq : '0.00',
        'credit' => bccomp($dr_eq, '0', 2) < 0 ? bcmul($dr_eq, '-1', 2) : '0.00',
    ];
}

// Mutasi kotor dari jumlah baris positif dan jumlah baris negatif satu akun (keduanya dalam tanda saldo normal).
// Akun normal debit: baris positif = debit, negatif = kredit. Akun lain sebaliknya. Tidak saling dikurangi.
function trialBalanceGrossMovement(string $account_type, string $increase, string $decrease): array {
    $increase = bcadd($increase, '0', 2);
    $decrease = bcadd(ltrim($decrease, '-'), '0', 2);
    return in_array($account_type, ['asset', 'expense'], true)
        ? ['debit' => $increase, 'credit' => $decrease]
        : ['debit' => $decrease, 'credit' => $increase];
}

/**
 * Baris dan total Neraca Saldo dari hasil query per akun. Kunci tiap baris: account_code_id, account_code,
 * account_code_name, account_type, is_deleted, opening_net, increase, decrease, prior_year_net.
 * Saldo akhir = saldo awal + mutasi, sama dengan Buku Besar. Laba tahun lalu ditambahkan sebagai baris virtual.
 */
function buildTrialBalanceRows(array $account_rows): array {
    $rows   = [];
    $totals = [
        'opening'  => ['debit' => '0.00', 'credit' => '0.00'],
        'movement' => ['debit' => '0.00', 'credit' => '0.00'],
        'closing'  => ['debit' => '0.00', 'credit' => '0.00'],
    ];

    $retained = ledgerRetainedEarnings($account_rows);
    if (bccomp($retained, '0', 2) !== 0) {
        $account_rows[] = [
            'account_code_id' => null, 'account_code' => '', 'account_code_name' => LEDGER_RETAINED_EARNINGS_LABEL,
            'account_type' => 'equity', 'is_deleted' => false, 'is_virtual' => true,
            'opening_net' => $retained, 'increase' => '0', 'decrease' => '0',
        ];
    }

    foreach ($account_rows as $row) {
        $type     = $row['account_type'];
        $opening  = trialBalanceSplitSide($type, (string)$row['opening_net']);
        $movement = trialBalanceGrossMovement($type, (string)$row['increase'], (string)$row['decrease']);
        $net      = bcadd(bcadd((string)$row['opening_net'], (string)$row['increase'], 2), (string)$row['decrease'], 2);
        $closing  = trialBalanceSplitSide($type, $net);
        if (bccomp($movement['debit'], '0', 2) === 0 && bccomp($movement['credit'], '0', 2) === 0
            && bccomp($opening['debit'], '0', 2) === 0 && bccomp($opening['credit'], '0', 2) === 0) {
            continue;
        }
        foreach (['opening' => $opening, 'movement' => $movement, 'closing' => $closing] as $key => $side) {
            $totals[$key]['debit']  = bcadd($totals[$key]['debit'], $side['debit'], 2);
            $totals[$key]['credit'] = bcadd($totals[$key]['credit'], $side['credit'], 2);
        }
        $rows[] = [
            'account_code_id'   => $row['account_code_id'],
            'account_code'      => $row['account_code'],
            'account_code_name' => $row['account_code_name'],
            'account_type'      => $type,
            'is_deleted'        => (bool)$row['is_deleted'],
            'is_virtual'        => (bool)($row['is_virtual'] ?? false),
            // debit/credit = mutasi kotor periode.
            'debit'             => $movement['debit'],
            'credit'            => $movement['credit'],
            'opening'           => $opening,
            'closing'           => $closing,
        ];
    }

    return ['rows' => $rows, 'totals' => $totals];
}

/**
 * Saldo satu halaman rincian (Buku Besar, Buku Kas).
 *   closing_balance      = saldo akhir PERIODE (saldo awal + seluruh mutasi periode), sama di semua halaman.
 *   page_opening_balance = saldo sebelum baris pertama halaman ini.
 *   page_closing_balance = saldo setelah baris terakhir halaman ini.
 */
function ledgerPageBalances(string $opening, string $period_movement, string $preceding, string $page_movement): array {
    $page_opening = bcadd($opening, $preceding, 2);
    return [
        'closing_balance'      => bcadd($opening, $period_movement, 2),
        'page_opening_balance' => $page_opening,
        'page_closing_balance' => bcadd($page_opening, $page_movement, 2),
    ];
}
