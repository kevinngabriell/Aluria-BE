<?php

require_once __DIR__ . '/fx_revaluation.php';
require_once __DIR__ . '/fx_rate.php';
require_once __DIR__ . '/ar_ap_as_of.php';

// ── Revaluasi piutang dan utang valas akhir periode (PSAK 10) ────────────────
// Berlaku untuk sisa tagihan valas yang belum lunas per tanggal akhir periode (period_end).
//
// Rumus per mata uang c dan sisi (ar = piutang, ap = utang):
//   nilai_historis_i = ROUND(sisa_valas_i × kurs_faktur_i, 2)   (sama dengan yang diakui di jurnal)
//   nilai_wajar_i    = ROUND(sisa_valas_i × kurs_penutupan_c, 2)
//   penyesuaian_c    = Σ nilai_wajar_i − Σ nilai_historis_i      (arah: kenaikan saldo akun)
//
// Jurnal penyesuaian diposting pada period_end. Jurnal pembalikan dengan jumlah sama dan tanda
// terbalik diposting pada period_end + 1 hari. Dengan begitu:
//  - Laporan per period_end menampilkan nilai wajar.
//  - Pelunasan sesudahnya dihitung terhadap nilai historis, tanpa melacak selisih per invoice.
//
// Penjagaan (semua dicek sebelum ada yang diposting):
//  - Saldo GL akun piutang/utang (tanpa jurnal revaluasi) harus sama dengan total nilai historis sub-ledger.
//    Kalau tidak, ada jurnal manual atau data lama yang tidak konsisten, dan revaluasi ditolak.
//  - Invoice valas tanpa kurs ditolak (pengakuan lama dicatat face value; perlu koreksi jurnal dulu).
//  - Kurs penutupan untuk mata uang yang punya sisa wajib ada.
//  - Satu mata uang + sisi + periode hanya diposting sekali (fx_revaluation_subledger, unique key).

const FX_SUBLEDGER_SOURCE = 'fx_revaluation_subledger';
// Jurnal pembalik memakai source_module sendiri: uq_gj_source_active hanya mengizinkan satu jurnal aktif per
// (source_module, source_document_id), jadi dengan modul yang sama pembaliknya selalu ditolak dan revaluasi batal.
const FX_SUBLEDGER_REVERSAL_SOURCE = 'fx_revaluation_subledger_rev';

// Penyesuaian satu sisi (akun natural) dan baris lawan ke akun selisih kurs.
// $adjustment = kenaikan saldo akun (natural increase). Untuk aset (piutang) = arah debit.
// Untuk liabilitas (utang) = arah kredit. Baris lawan selalu menyeimbangkan debit-equivalent.
function buildSubledgerRevaluationLines(string $account_id, string $account_type, string $adjustment, string $fx_account_id, string $fx_account_type): array {
    $adj = roundMoneyHalfUp($adjustment, 2);
    $account_debit_normal = in_array($account_type, ['asset', 'expense'], true);
    $account_debit_eq = $account_debit_normal ? $adj : bcmul($adj, '-1', 2);
    $fx_debit_eq = bcmul($account_debit_eq, '-1', 2);
    $fx_debit_normal = in_array($fx_account_type, ['asset', 'expense'], true);
    return [
        ['account_code_id' => $account_id, 'amount' => $adj],
        ['account_code_id' => $fx_account_id, 'amount' => $fx_debit_normal ? $fx_debit_eq : bcmul($fx_debit_eq, '-1', 2)],
    ];
}

// Sisa tagihan per invoice pada $as_of (inklusif). Mengembalikan:
//   ['items' => [ [invoice_number, currency_id, currency_code, valas, kurs, carrying], ... ], 'errors' => [...]]
// Sumbernya arApAsOfRows, sama dengan laporan Piutang & Hutang: invoice dan pembayaran yang baru di-void, atau
// retur yang baru dibuat, sesudah $as_of belum mengubah sisa per tanggal itu.
function subledgerOpenItems($conn, string $company_id, string $side, string $as_of): array {
    $items  = [];
    $errors = [];
    foreach (arApAsOfRows($conn, $company_id, $as_of, $side) as $r) {
        if ($r['document_id'] === null) {
            $errors[] = "Invoice {$r['invoice_number']} punya sisa tapi tidak ditemukan di master";
            continue;
        }
        $currency   = strtoupper(trim((string)$r['currency_code']));
        $is_foreign = !fxIsIdrCurrency($currency);
        // arApAsOfRows mengisi kurs kosong dengan 1. Untuk valas itu berarti invoice diakui tanpa kurs.
        if ($is_foreign && bccomp((string)$r['kurs'], '1', 6) === 0) {
            $errors[] = "Invoice {$r['invoice_number']} ($currency) belum punya kurs; pengakuan lama perlu koreksi jurnal dulu";
            continue;
        }
        $items[] = [
            'party_id'       => $r['partner_id'],
            'invoice_number' => $r['invoice_number'],
            'currency_id'    => $r['currency_id'],
            'currency_code'  => $is_foreign ? $currency : 'IDR',
            'valas'          => bcadd((string)$r['outstanding_valas'], '0', 2),
            'kurs'           => $is_foreign ? bcadd((string)$r['kurs'], '0', 6) : '1.000000',
            'carrying'       => bcadd((string)$r['outstanding'], '0', 2),
        ];
    }
    return ['items' => $items, 'errors' => $errors];
}

// Hitung penyesuaian per mata uang asing untuk satu sisi. Tidak menulis apa pun.
// Mengembalikan ['status' => 'ok'|'error', 'message', 'account' => [...], 'currencies' => [ code => [...] ]].
function computeSubledgerRevaluation($conn, string $company_id, string $side, string $period_end): array {
    $account_flag = $side === 'ar' ? 'is_default_receivable' : 'is_default_payable';
    $label        = $side === 'ar' ? 'piutang' : 'utang';
    $open = subledgerOpenItems($conn, $company_id, $side, $period_end);
    if ($open['errors']) {
        return ['status' => 'error', 'message' => implode('; ', $open['errors']), 'currencies' => []];
    }

    $account = getDefaultAccountCode($conn, $company_id, $account_flag);
    if (!$account) return ['status' => 'error', 'message' => "Akun default $label ($account_flag) belum diatur", 'currencies' => []];

    // Penjagaan: GL akun (tanpa jurnal revaluasi) harus sama dengan total nilai historis sub-ledger.
    $gl = dbOne($conn, "SELECT COALESCE(SUM(gjd.amount), 0) AS balance
        FROM " . APP_SCHEMA . ".general_journal_detail gjd
        JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
        WHERE gjd.deleted_at IS NULL AND gjd.account_code_id = ? AND gj.company_id = ?
          AND gj.transaction_date <= ? AND gj.source_module NOT IN (?, ?)",
        [$account['id'], $company_id, $period_end, FX_SUBLEDGER_SOURCE, FX_SUBLEDGER_REVERSAL_SOURCE]);
    $gl_balance = bcadd((string)$gl['balance'], '0', 2);

    $historical = '0.00';
    foreach ($open['items'] as $it) $historical = bcadd($historical, $it['carrying'], 2);
    if (bccomp($gl_balance, $historical, 2) !== 0) {
        return ['status' => 'error', 'message' => "Saldo GL $label ($gl_balance) tidak sama dengan sub-ledger ($historical). Periksa jurnal manual di akun {$account['account_code']} sebelum revaluasi",
            'currencies' => [], 'account' => $account];
    }

    // Kelompokkan per mata uang asing.
    $by_currency = [];
    foreach ($open['items'] as $it) {
        if ($it['currency_code'] === 'IDR') continue;
        $c = $it['currency_code'];
        $by_currency[$c] ??= ['currency_id' => $it['currency_id'], 'invoices' => 0, 'valas' => '0', 'carrying' => '0.00', 'fair' => '0.00'];
        $by_currency[$c]['invoices']++;
        $by_currency[$c]['valas']    = bcadd($by_currency[$c]['valas'], $it['valas'], 2);
        $by_currency[$c]['carrying'] = bcadd($by_currency[$c]['carrying'], $it['carrying'], 2);
    }

    $results = [];
    $all_ok  = true;
    foreach ($by_currency as $code => $agg) {
        $rate_row = dbOne($conn, "SELECT rate FROM " . APP_SCHEMA . ".currency_closing_rate
            WHERE company_id = ? AND currency_id = ? AND period_end = ? AND deleted_at IS NULL LIMIT 1",
            [$company_id, $agg['currency_id'], $period_end]);
        $existing = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".fx_revaluation_subledger
            WHERE company_id = ? AND side = ? AND currency_id = ? AND period_end = ? LIMIT 1",
            [$company_id, $side, $agg['currency_id'], $period_end]);
        $row = ['currency' => $code, 'valas_balance' => $agg['valas'], 'invoices' => $agg['invoices'], 'carrying_idr' => $agg['carrying']];

        if ($existing) { $results[] = $row + ['status' => 'skip', 'message' => 'Sudah direvaluasi untuk periode ini']; continue; }
        if (!$rate_row) {
            $results[] = $row + ['status' => 'error', 'message' => "Kurs penutupan $code untuk $period_end belum diisi"];
            $all_ok = false;
            continue;
        }
        $rate = bcadd((string)$rate_row['rate'], '0', 6);
        $fair = '0.00';
        foreach ($open['items'] as $it) {
            if ($it['currency_code'] !== $code) continue;
            $fair = bcadd($fair, roundMoneyHalfUp(bcmul($it['valas'], $rate, 6), 2), 2);
        }
        $adj = bcsub($fair, $agg['carrying'], 2);
        $row += ['closing_rate' => $rate, 'fair_idr' => $fair, 'adjustment_idr' => $adj, 'currency_id' => $agg['currency_id']];
        if (bccomp($adj, '0', 2) === 0) { $results[] = $row + ['status' => 'skip', 'message' => 'Tidak ada selisih']; continue; }
        $results[] = $row + ['status' => 'ok', 'message' => ''];
    }

    return [
        'status'     => $all_ok ? 'ok' : 'error',
        'message'    => $all_ok ? '' : 'Ada mata uang tanpa kurs penutupan',
        'account'    => $account,
        'gl_balance' => $gl_balance,
        'historical' => $historical,
        'currencies' => $results,
    ];
}

// Posting penyesuaian dan pembalikannya untuk semua mata uang yang berstatus 'ok'.
// Setiap mata uang di transaksinya sendiri. Gagal = rollback untuk mata uang itu.
function postSubledgerRevaluation($conn, string $company_id, string $side, string $period_end, string $username): array {
    $calc = computeSubledgerRevaluation($conn, $company_id, $side, $period_end);
    if ($calc['status'] !== 'ok') return $calc;

    $fx = getDefaultAccountCode($conn, $company_id, 'is_default_exchange_difference');
    if (!$fx) return array_merge($calc, ['status' => 'error', 'message' => 'Akun default selisih kurs (is_default_exchange_difference) belum diatur']);

    $reverse_date = (new DateTime($period_end))->modify('+1 day')->format('Y-m-d');
    $label        = $side === 'ar' ? 'piutang' : 'utang';
    $out = [];
    foreach ($calc['currencies'] as $c) {
        if ($c['status'] !== 'ok') { $out[] = $c; continue; }

        $row_id = generateUUID();
        $lines  = buildSubledgerRevaluationLines($calc['account']['id'], $calc['account']['account_type'], $c['adjustment_idr'], $fx['id'], $fx['account_type']);
        $rev    = array_map(fn($l) => ['account_code_id' => $l['account_code_id'], 'amount' => bcmul($l['amount'], '-1', 2)], $lines);

        txBegin($conn);
        try {
            $gj = postGeneralJournalEntry($conn, $company_id, $period_end,
                "Revaluasi $label valas {$c['currency']} per $period_end (kurs penutupan {$c['closing_rate']})",
                FX_SUBLEDGER_SOURCE, $row_id, $lines, $username);
            $gj_rev = postGeneralJournalEntry($conn, $company_id, $reverse_date,
                "Pembalikan revaluasi $label valas {$c['currency']} per $period_end",
                FX_SUBLEDGER_REVERSAL_SOURCE, $row_id, $rev, $username);
            dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".fx_revaluation_subledger
                (id, company_id, side, currency_id, period_end, invoices, valas_balance, closing_rate, carrying_idr, fair_idr, adjustment_idr,
                 general_journal_id, reversal_general_journal_id, reversal_date, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                [$row_id, $company_id, $side, $c['currency_id'], $period_end, $c['invoices'], $c['valas_balance'], $c['closing_rate'],
                 $c['carrying_idr'], $c['fair_idr'], $c['adjustment_idr'], $gj, $gj_rev, $reverse_date, $username]);
            txCommit($conn);
            $out[] = array_merge($c, ['status' => 'posted', 'general_journal_id' => $gj, 'reversal_general_journal_id' => $gj_rev, 'reversal_date' => $reverse_date]);
        } catch (Throwable $e) {
            txRollback($conn);
            $out[] = array_merge($c, ['status' => 'error', 'message' => $e->getMessage()]);
        }
    }
    return array_merge($calc, ['currencies' => $out]);
}
