<?php

require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/posted_ledger.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/finance_payment.php';
require_once __DIR__ . '/cash_balance_snapshot.php'; // cashBalanceSyncRow

// ── Revaluasi kas valas akhir periode (PSAK 10, butir 3 v77) ─────────────────
// Saldo rekening valas dinyatakan dalam mata uang rekening. Di GL, saldonya tercatat dalam IDR
// dengan kurs transaksi. Di akhir periode saldo valas dinilai ulang dengan kurs penutupan, dan
// selisihnya dibukukan sebagai selisih kurs yang belum direalisasi.
//
// Rumus per rekening:
//   saldo_valas  = SUM voucher posted (± sesuai category_type) + SUM pelunasan posted (± sesuai customer/supplier)
//   nilai_wajar  = ROUND(saldo_valas × kurs_penutupan, 2)
//   saldo_GL     = SUM jurnal posted untuk account_code rekening sampai period_end
//   penyesuaian  = nilai_wajar − saldo_GL   (positif = keuntungan, arah debit pada akun kas)
//
// Penyesuaian dihitung ulang dari saldo GL setiap periode, jadi tidak perlu jurnal pembalikan.
// Selisih lama sudah ada di saldo GL, dan hanya perubahan kurs serta transaksi baru yang muncul lagi.
//
// Asumsi yang dijaga kode:
//  - Satu account_code_id hanya dipakai satu rekening valas. Kalau dipakai bersama, rekening itu ditolak.
//  - Pelunasan yang memakai rekening valas diasumsikan dalam mata uang rekening itu.

class FxRevaluationException extends RuntimeException {}

// Baris jurnal revaluasi. $adjustment positif = kas bertambah (debit pada akun kas).
// Sisi lawan memakai akun selisih kurs. Tanda mengikuti saldo normal akun (sama dengan helper lain).
function buildRevaluationLines(string $bank_account_code_id, string $adjustment, string $fx_account_id, string $fx_account_type): array {
    $adjustment = roundMoneyHalfUp($adjustment, 2);
    $fx_debit   = bcmul($adjustment, '-1', 2); // debit-equivalent sisi lawan
    $is_debit_normal = in_array($fx_account_type, ['asset', 'expense'], true);
    return [
        ['account_code_id' => $bank_account_code_id, 'amount' => $adjustment],
        ['account_code_id' => $fx_account_id, 'amount' => $is_debit_normal ? $fx_debit : $adjustment],
    ];
}

// Saldo valas rekening sampai $period_end (inklusif).
// BE-91: jurnal manual di akun rekening ini ikut (foreign_amount, sudah bertanda). Kaki transfer masuk
// (finance_transaction.transfer_to_bank_account_id, BE-96) juga ikut sebagai penambahan.
// Dokumen yang di-void sesudah period_end masih dihitung, karena di GL jurnal aslinya sudah masuk dan
// pembaliknya baru bertanggal hari void.
function bankValasBalance($conn, string $company_id, string $bank_account_id, string $period_end): string {
    $live = fn(string $doc, string $module): string => "($doc.transaction_status = 'posted' OR ($doc.transaction_status = 'voided'
              AND EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".general_journal vj WHERE vj.company_id = $doc.company_id AND vj.source_module = '$module'
                  AND vj.source_document_id = $doc.id AND vj.transaction_status = 'posted' AND vj.deleted_at IS NULL
                  AND vj.transaction_date > '" . mysqli_real_escape_string($conn, $period_end) . "')))";
    $live_ft = $live('ft', 'finance_transaction_void');
    $live_fp = $live('fp', 'finance_payment_void');
    $row = dbOne($conn, "SELECT COALESCE(SUM(s.amt), 0) AS balance FROM (
            SELECT CASE WHEN fc.category_type = 'debit' THEN ft.amount ELSE -ft.amount END AS amt
            FROM " . APP_SCHEMA . ".finance_transaction ft
            LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
            WHERE ft.bank_account_id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL
              AND $live_ft AND ft.transaction_date <= ?
            UNION ALL
            SELECT ft.amount AS amt
            FROM " . APP_SCHEMA . ".finance_transaction ft
            WHERE ft.transfer_to_bank_account_id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL
              AND $live_ft AND ft.transaction_date <= ?
            UNION ALL
            SELECT CASE WHEN fp.customer_id IS NOT NULL THEN fp.paid_amount - fp.bank_fee_amount ELSE -(fp.paid_amount + fp.bank_fee_amount) END AS amt
            FROM " . APP_SCHEMA . ".finance_payment fp
            WHERE fp.bank_account_id = ? AND fp.company_id = ? AND fp.deleted_at IS NULL
              AND $live_fp AND fp.paid_amount IS NOT NULL AND fp.payment_date <= ?
            UNION ALL
            SELECT gjd.foreign_amount AS amt
            FROM " . APP_SCHEMA . ".general_journal_detail gjd
            JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL
                AND gj.transaction_status = 'posted' AND gj.company_id = ? AND gj.transaction_date <= ?
            JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ? AND ba.account_code_id = gjd.account_code_id
            WHERE gjd.foreign_amount IS NOT NULL AND gjd.deleted_at IS NULL
        ) s", [$bank_account_id, $company_id, $period_end,
               $bank_account_id, $company_id, $period_end,
               $bank_account_id, $company_id, $period_end,
               $company_id, $period_end, $bank_account_id]);
    return bcadd((string)$row['balance'], '0', 2);
}

// Hitung penyesuaian satu rekening tanpa menulis apa pun. Mengembalikan array dengan status:
//   'ok' (siap diposting), 'skip' (tidak perlu, mis. rekening IDR atau sudah nol), atau 'error' (alasannya di 'message').
function computeBankRevaluation($conn, string $company_id, string $bank_account_id, string $period_end): array {
    $bank = dbOne($conn, "SELECT ba.id, ba.account_code_id, cur.currency_name AS currency_code, cur.id AS currency_id
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        WHERE ba.id = ? AND ba.company_id = ? AND ba.deleted_at IS NULL LIMIT 1", [$bank_account_id, $company_id]);
    if (!$bank) return ['status' => 'error', 'message' => 'Rekening tidak ditemukan', 'bank_account_id' => $bank_account_id];
    $base = ['bank_account_id' => $bank_account_id, 'currency' => $bank['currency_code'], 'period_end' => $period_end];

    $currency = strtoupper((string)($bank['currency_code'] ?? 'IDR'));
    if ($currency === '' || $currency === 'IDR') return $base + ['status' => 'skip', 'message' => 'Rekening IDR, tidak ada revaluasi'];
    if (!$bank['account_code_id']) return $base + ['status' => 'error', 'message' => 'Rekening belum dipetakan ke akun GL'];

    $shared = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".bank_account
        WHERE account_code_id = ? AND company_id = ? AND deleted_at IS NULL", [$bank['account_code_id'], $company_id]);
    if ((int)$shared['n'] > 1) return $base + ['status' => 'error', 'message' => 'Akun GL dipakai lebih dari satu rekening; revaluasi per rekening tidak bisa dilakukan'];

    // Voucher posted tanpa jurnal masuk saldo valas tapi tidak masuk GL. Revaluasi jadi salah, jadi ditolak.
    $unposted = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_transaction ft
        WHERE ft.bank_account_id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL AND ft.transaction_status = 'posted'
          AND ft.transaction_date <= ?
          AND NOT EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".general_journal gj
              WHERE gj.source_module = 'finance_transaction' AND gj.source_document_id = ft.id AND gj.deleted_at IS NULL)",
        [$bank_account_id, $company_id, $period_end]);
    if ((int)$unposted['n'] > 0) {
        return $base + ['status' => 'error', 'message' => 'Ada ' . (int)$unposted['n'] . ' voucher posted tanpa jurnal GL; jalankan scripts/backfill_voucher_journals.php dulu'];
    }

    // BE-91: saldo valas hanya dihitung dari voucher dan pelunasan. Jurnal lain di akun yang sama (mis. jurnal
    // manual saldo awal) masuk saldo GL dalam IDR tanpa jumlah valasnya. Kalau dibiarkan, selisihnya
    // salah besar. Sumber yang valasnya terlacak: voucher, pelunasan, pembalikannya, dan revaluasi sebelumnya.
    $untracked = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".general_journal_detail gjd
        JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
        WHERE gjd.account_code_id = ? AND gjd.deleted_at IS NULL AND gj.company_id = ? AND gj.transaction_date <= ?
          AND gjd.foreign_amount IS NULL
          AND gj.source_module NOT IN ('finance_transaction', 'finance_transaction_void', 'finance_payment', 'finance_payment_void', 'fx_revaluation')",
        [$bank['account_code_id'], $company_id, $period_end]);
    if ((int)$untracked['n'] > 0) {
        return $base + ['status' => 'error', 'message' => 'Ada ' . (int)$untracked['n'] . ' baris jurnal di akun rekening ini yang tidak punya jumlah valas. Isi jumlah valas pada jurnal manual, atau pindahkan saldo itu ke voucher, lalu coba lagi'];
    }

    $already = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".fx_revaluation
        WHERE company_id = ? AND bank_account_id = ? AND period_end = ? LIMIT 1", [$company_id, $bank_account_id, $period_end]);
    if ($already) return $base + ['status' => 'skip', 'message' => 'Sudah direvaluasi untuk periode ini'];

    $rate_row = dbOne($conn, "SELECT rate FROM " . APP_SCHEMA . ".currency_closing_rate
        WHERE company_id = ? AND currency_id = ? AND period_end = ? AND deleted_at IS NULL LIMIT 1",
        [$company_id, $bank['currency_id'], $period_end]);
    if (!$rate_row) return $base + ['status' => 'error', 'message' => "Kurs penutupan $currency untuk $period_end belum diisi"];

    $valas   = bankValasBalance($conn, $company_id, $bank_account_id, $period_end);
    $rate    = bcadd((string)$rate_row['rate'], '0', 6);
    $fair    = roundMoneyHalfUp(bcmul($valas, $rate, 6), 2);

    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $gl = dbOne($conn, "SELECT COALESCE(SUM(pl.amount), 0) AS balance FROM " . postedLedgerSubquery($cid_sql) . " pl
        WHERE pl.account_code_id = ? AND pl.transaction_date <= ?", [$bank['account_code_id'], $period_end]);
    $carrying = bcadd((string)$gl['balance'], '0', 2);

    $adjustment = bcsub($fair, $carrying, 2);
    $result = $base + [
        'valas_balance' => $valas, 'closing_rate' => $rate, 'fair_idr' => $fair,
        'carrying_idr'  => $carrying, 'adjustment_idr' => $adjustment, 'account_code_id' => $bank['account_code_id'],
    ];
    if (bccomp($adjustment, '0', 2) === 0) return $result + ['status' => 'skip', 'message' => 'Tidak ada selisih'];
    return $result + ['status' => 'ok', 'message' => ''];
}

// Posting revaluasi satu rekening. Mengembalikan hasil compute + 'general_journal_id' bila diposting.
// Dijalankan di transaksi sendiri. Gagal = rollback, tidak ada catatan parsial.
function postBankRevaluation($conn, string $company_id, string $bank_account_id, string $period_end, string $username): array {
    $calc = computeBankRevaluation($conn, $company_id, $bank_account_id, $period_end);
    if ($calc['status'] !== 'ok') return $calc;

    $fx_account = getDefaultAccountCode($conn, $company_id, 'is_default_exchange_difference');
    if (!$fx_account) {
        return array_merge($calc, ['status' => 'error', 'message' => 'Akun default selisih kurs (is_default_exchange_difference) belum diatur']);
    }

    $lines = buildRevaluationLines($calc['account_code_id'], $calc['adjustment_idr'], $fx_account['id'], $fx_account['account_type']);
    $memo  = "Revaluasi kas valas {$calc['currency']} per $period_end (kurs penutupan {$calc['closing_rate']})";

    txBegin($conn);
    try {
        // source_document_id = id baris fx_revaluation, bukan id rekening: uq_gj_source_active hanya mengizinkan
        // satu jurnal aktif per dokumen sumber, jadi id rekening gagal mulai periode kedua.
        $row_id = generateUUID();
        $gj_id  = postGeneralJournalEntry($conn, $company_id, $period_end, $memo, 'fx_revaluation', $row_id, $lines, $username);
        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".fx_revaluation
            (id, company_id, bank_account_id, period_end, valas_balance, closing_rate, carrying_idr, adjustment_idr, general_journal_id, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [$row_id, $company_id, $bank_account_id, $period_end, $calc['valas_balance'], $calc['closing_rate'],
             $calc['carrying_idr'], $calc['adjustment_idr'], $gj_id, $username]);
        // Snapshot saldo kas membaca rekening dari baris fx_revaluation, yang baru ada sesudah jurnalnya diposting.
        cashBalanceSyncRow($conn, $company_id, $gj_id);
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        return array_merge($calc, ['status' => 'error', 'message' => $e->getMessage()]);
    }
    return array_merge($calc, ['status' => 'posted', 'general_journal_id' => $gj_id]);
}

// Impor kurs penutupan dari CSV (currency_code,period_end,rate). Kolom pertama berisi label ISO
// (currency_name, mis. USD/EUR/IDR), bukan id internal currency_code. Baris pertama boleh header.
// Upsert ke currency_closing_rate. Mengembalikan jumlah baris. Melempar RuntimeException kalau ada baris tidak valid.
// Pemanggil yang menjalankan dry-run wajib membungkusnya dalam transaksi yang di-rollback.
function importClosingRatesCsv($conn, string $company_id, string $path, string $username): int {
    $fh = fopen($path, 'r');
    if (!$fh) throw new RuntimeException("Tidak bisa membuka $path");
    $line_no = 0;
    $loaded  = 0;
    try {
        while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            $line_no++;
            if (count($row) < 3 || trim((string)$row[0]) === '') continue;
            if ($line_no === 1 && strtolower(trim((string)$row[0])) === 'currency_code') continue;
            $code = strtoupper(trim((string)$row[0]));
            $date = trim((string)$row[1]);
            $rate = trim((string)$row[2]);
            $d = DateTime::createFromFormat('Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date || !preg_match('/^\d+(\.\d+)?$/', $rate) || bccomp($rate, '0', 6) <= 0) {
                throw new RuntimeException("Baris $line_no di " . basename($path) . " tidak valid");
            }
            $cur = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".currency WHERE currency_name = ? AND deleted_at IS NULL LIMIT 1", [$code]);
            if (!$cur) throw new RuntimeException("Baris $line_no: mata uang $code tidak ada");
            dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".currency_closing_rate (id, company_id, currency_id, period_end, rate, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE rate = VALUES(rate), deleted_at = NULL",
                [generateUUID(), $company_id, $cur['id'], $date, $rate, $username]);
            $loaded++;
        }
    } finally {
        fclose($fh);
    }
    return $loaded;
}
