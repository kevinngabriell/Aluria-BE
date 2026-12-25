<?php

require_once __DIR__ . '/fx_revaluation.php';
require_once __DIR__ . '/fx_rate.php';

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

// Sisa tagihan valas per invoice sampai $as_of (inklusif). Mengembalikan:
//   ['items' => [ [invoice_number, currency_id, currency_code, valas, kurs, carrying], ... ], 'errors' => [...]]
// Hanya invoice yang sudah diakui (invoice_date <= as_of) dan sisanya > 0.
function subledgerOpenItems($conn, string $company_id, string $side, string $as_of): array {
    $cid   = mysqli_real_escape_string($conn, $company_id);
    $asof  = mysqli_real_escape_string($conn, $as_of);
    $party = $side === 'ar' ? 'customer_id' : 'supplier_id';

    // BE-09: saldo dikelompokkan per pihak + nomor faktur. Nomor yang kembar antar pihak tidak boleh digabung.
    $balances = mysqli_query($conn, "SELECT fp.$party AS party_id, fp.invoice_number,
            COALESCE(MAX(CASE WHEN fp.payment_date IS NULL THEN fp.due_amount END), MAX(fp.due_amount)) AS due,
            SUM(CASE WHEN fp.transaction_status = 'posted' AND fp.payment_date IS NOT NULL THEN COALESCE(fp.paid_amount, 0) ELSE 0 END) AS paid,
            SUM(CASE WHEN fp.transaction_status = 'posted' AND fp.payment_date IS NOT NULL THEN COALESCE(fp.discount_amount, 0) ELSE 0 END) AS disc,
            SUM(CASE WHEN fp.transaction_status = 'posted' AND fp.payment_date IS NOT NULL THEN COALESCE(fp.withholding_tax_amount, 0) ELSE 0 END) AS wh
        FROM " . APP_SCHEMA . ".finance_payment fp
        WHERE fp.company_id = '$cid' AND fp.$party IS NOT NULL AND fp.deleted_at IS NULL
          AND (fp.payment_date IS NULL OR fp.payment_date <= '$asof')
        GROUP BY fp.$party, fp.invoice_number");
    $balance_rows = $balances ? mysqli_fetch_all($balances, MYSQLI_ASSOC) : [];

    if ($side === 'ar') {
        $info_sql = "SELECT si.customer_id AS party_id, si.invoice_display_number AS invoice_number, si.invoice_date, si.kurs, si.currency_id,
                COALESCE(cur.currency_name, 'IDR') AS currency_code
            FROM " . APP_SCHEMA . ".sales_invoice si
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = si.currency_id
            WHERE si.company_id = '$cid' AND si.deleted_at IS NULL ORDER BY si.created_at ASC";
    } else {
        $info_sql = "SELECT pi.supplier_id AS party_id, pi.invoice_display_number AS invoice_number, pi.invoice_date, pi.kurs, po.currency_id,
                COALESCE(cur.currency_name, 'IDR') AS currency_code
            FROM " . APP_SCHEMA . ".purchase_invoice pi
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            WHERE pi.company_id = '$cid' AND pi.deleted_at IS NULL ORDER BY pi.created_at ASC";
    }
    $info = [];
    $info_result = mysqli_query($conn, $info_sql);
    foreach ($info_result ? mysqli_fetch_all($info_result, MYSQLI_ASSOC) : [] as $r) {
        $key = $r['party_id'] . '|' . $r['invoice_number'];
        if (!isset($info[$key])) $info[$key] = $r; // invoice tertua untuk pihak dan nomor itu
    }

    $items  = [];
    $errors = [];
    foreach ($balance_rows as $b) {
        // R2-BE-96: PPh yang dipotong juga melunasi tagihan, sama dengan FINANCE_INVOICE_OUTSTANDING_SQL.
        $valas = bcsub(bcsub(bcsub((string)$b['due'], (string)$b['paid'], 6), (string)$b['disc'], 6), (string)$b['wh'], 2);
        if (bccomp($valas, '0', 2) <= 0) continue;

        $inv = $info[$b['party_id'] . '|' . $b['invoice_number']] ?? null;
        if ($inv === null) {
            $errors[] = "Invoice {$b['invoice_number']} punya sisa tapi tidak ditemukan di master";
            continue;
        }
        if ($inv['invoice_date'] > $as_of) continue; // belum diakui pada tanggal itu

        $currency = strtoupper((string)$inv['currency_code']);
        $is_foreign = $currency !== '' && $currency !== 'IDR';
        if ($is_foreign && ($inv['kurs'] === null || bccomp((string)$inv['kurs'], '0', 6) <= 0)) {
            $errors[] = "Invoice {$b['invoice_number']} ($currency) belum punya kurs; pengakuan lama perlu koreksi jurnal dulu";
            continue;
        }
        $kurs = $is_foreign ? bcadd((string)$inv['kurs'], '0', 6) : '1.000000';
        $items[] = [
            'party_id'       => $b['party_id'],
            'invoice_number' => $b['invoice_number'],
            'currency_id'    => $inv['currency_id'],
            'currency_code'  => $is_foreign ? $currency : 'IDR',
            'valas'          => $valas,
            'kurs'           => $kurs,
            'carrying'       => roundMoneyHalfUp(bcmul($valas, $kurs, 6), 2),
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
          AND gj.transaction_date <= ? AND gj.source_module <> ?",
        [$account['id'], $company_id, $period_end, FX_SUBLEDGER_SOURCE]);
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
                FX_SUBLEDGER_SOURCE, $row_id, $rev, $username);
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
