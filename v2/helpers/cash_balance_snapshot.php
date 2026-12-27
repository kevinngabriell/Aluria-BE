<?php

// R2-BE-94: snapshot saldo kas per rekening per bulan. Dipakai untuk saldo "sampai sekarang" (kas di
// dashboard, saldo bank, dan kas di analitik overview) tanpa membaca seluruh riwayat setiap kali cache kosong.
//
// Sumber kebenaran tetap buildCashBookUnion(). Snapshot hanya turunannya, dan dijaga lewat tiga hal:
//  1. Setiap tulisan ke finance_transaction / finance_payment (dan perubahan status, void, rekening,
//     mata uang, kategori) memanggil cashBalanceSyncRow() atau cashBalanceRebuildIfBuilt() di transaksi
//     yang sama. Daftar titik ada di docs/cash_balance_snapshot.md.
//  2. Sinkron satu baris itu idempoten: kurangi kontribusi yang tercatat di cash_book_row_ledger, lalu tulis
//     kontribusi sekarang dari union. Memanggilnya dua kali untuk baris yang sama tidak mengubah hasil.
//  3. scripts/rebuild_cash_balance.php --check membandingkan snapshot dengan union, dan menjadi jaring
//     pengaman untuk titik yang terlewat.
//
// Pembaca hanya memakai snapshot untuk perusahaan yang ada di cash_book_balance_state. Yang belum dibangun
// tetap memakai union, jadi perilaku sebelum rebuild tidak berubah.

require_once __DIR__ . '/cash_book.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/general_journal.php'; // txBegin / txCommit / txRollback

// Perusahaan sudah punya snapshot. $lock_share = true memasang FOR SHARE: penulis menunggu kalau rebuild
// sedang berjalan, sehingga rebuild selalu melihat semua penulisan yang sudah commit.
function cashBalanceIsBuilt(mysqli $conn, string $company_id, bool $lock_share = false): bool {
    $lock = $lock_share ? ' FOR SHARE' : '';
    return dbOne($conn, "SELECT company_id FROM " . APP_SCHEMA . ".cash_book_balance_state WHERE company_id = ?$lock", [$company_id]) !== null;
}

// Sinkron satu baris voucher / pembayaran. Panggil SETELAH tulisan ke baris itu, di dalam transaksi yang sama.
// Tidak melakukan apa-apa untuk perusahaan yang belum dibangun.
function cashBalanceSyncRow(mysqli $conn, string $company_id, string $row_id): void {
    if (!cashBalanceIsBuilt($conn, $company_id, true)) return;

    // Kunci baris sumber. Penulis kedua ke baris yang sama menunggu sampai penulis pertama commit,
    // lalu membaca keadaan terbaru.
    dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".finance_transaction WHERE id = ? FOR UPDATE", [$row_id]);
    dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".finance_payment WHERE id = ? FOR UPDATE", [$row_id]);

    $ledger_table = APP_SCHEMA . '.cash_book_row_ledger';
    $monthly_table = APP_SCHEMA . '.cash_book_balance_monthly';

    // $row_id = id voucher, pelunasan, atau jurnal. Baris ledger-nya: id itu sendiri, ditambah suffix kaki masuk
    // transfer dan pembalik void, atau (untuk jurnal) id setiap baris jurnalnya.
    // Kurangi kontribusi yang tercatat sebelumnya (bank dan bulan lama bisa berbeda dari sekarang).
    $ledger_ids = [];
    foreach (['', CASH_BOOK_TRANSFER_IN_SUFFIX] as $leg) {
        array_push($ledger_ids, $row_id . $leg, $row_id . $leg . CASH_BOOK_VOID_SUFFIX);
    }
    foreach (dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".general_journal_detail WHERE general_journal_id = ?", [$row_id]) as $d) {
        $ledger_ids[] = $d['id'];
    }
    foreach ($ledger_ids as $ledger_id) {
        $old = dbOne($conn, "SELECT bank_account_id, period_month, amount FROM $ledger_table WHERE row_id = ? FOR UPDATE", [$ledger_id]);
        if ($old !== null) {
            dbExec($conn, "UPDATE $monthly_table SET amount = amount - ? WHERE company_id = ? AND bank_account_id = ? AND period_month = ?",
                [$old['amount'], $company_id, $old['bank_account_id'], $old['period_month']]);
            dbExec($conn, "DELETE FROM $ledger_table WHERE row_id = ?", [$ledger_id]);
        }
    }

    // Tulis kontribusi sekarang. Baris yang dihapus, berstatus selain posted, atau tanpa rekening tidak
    // muncul di union, sehingga hanya pengurangan di atas yang berlaku.
    $rows = dbAll($conn,
        "SELECT u.row_id, IF(u.source_id IS NULL, 'fp', 'ft') AS source_kind, u.bank_account_id,
                DATE_FORMAT(u.transaction_date, '%Y-%m-01') AS period_month, u.signed_amount AS amount
         FROM (" . buildCashBookUnion($company_id, null, null, $row_id) . ") u
         WHERE u.bank_account_id IS NOT NULL");
    foreach ($rows as $current) {
        dbExec($conn, "INSERT INTO $ledger_table (row_id, company_id, source_kind, bank_account_id, period_month, amount) VALUES (?, ?, ?, ?, ?, ?)",
            [$current['row_id'], $company_id, $current['source_kind'], $current['bank_account_id'], $current['period_month'], $current['amount']]);
        dbExec($conn, "INSERT INTO $monthly_table (company_id, bank_account_id, period_month, amount) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE amount = amount + VALUES(amount)",
            [$company_id, $current['bank_account_id'], $current['period_month'], $current['amount']]);
    }
}

// Sinkron untuk titik generik (dual approval, void) yang menerima nama tabel. Tabel lain diabaikan.
function cashBalanceSyncTable(mysqli $conn, string $table, string $company_id, string $id): void {
    if (preg_match('/(^|\.)finance_(transaction|payment)$/', $table)) {
        cashBalanceSyncRow($conn, $company_id, $id);
    }
}

// Bangun ulang snapshot satu perusahaan dari buildCashBookUnion(). Dipakai untuk pembangunan awal dan
// untuk perubahan yang memengaruhi banyak baris sekaligus (rekening, mata uang, kategori).
function cashBalanceRebuildCompany(mysqli $conn, string $company_id): void {
    $cid = mysqli_real_escape_string($conn, $company_id);
    $ledger_table = APP_SCHEMA . '.cash_book_row_ledger';
    $monthly_table = APP_SCHEMA . '.cash_book_balance_monthly';

    txBegin($conn);
    try {
        // Penulisan state ini mengunci baris state. Penulis yang memegang FOR SHARE menyelesaikan dulu.
        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".cash_book_balance_state (company_id, built_at) VALUES (?, NOW())
            ON DUPLICATE KEY UPDATE built_at = NOW()", [$company_id]);
        dbExec($conn, "DELETE FROM $ledger_table WHERE company_id = ?", [$company_id]);
        dbExec($conn, "DELETE FROM $monthly_table WHERE company_id = ?", [$company_id]);

        if (!mysqli_query($conn,
            "INSERT INTO $ledger_table (row_id, company_id, source_kind, bank_account_id, period_month, amount)
             SELECT u.row_id, '$cid', IF(u.source_id IS NULL, 'fp', 'ft'), u.bank_account_id,
                    DATE_FORMAT(u.transaction_date, '%Y-%m-01'), u.signed_amount
             FROM (" . buildCashBookUnion($company_id) . ") u
             WHERE u.bank_account_id IS NOT NULL")) {
            throw new Exception(mysqli_error($conn));
        }
        if (!mysqli_query($conn,
            "INSERT INTO $monthly_table (company_id, bank_account_id, period_month, amount)
             SELECT company_id, bank_account_id, period_month, SUM(amount)
             FROM $ledger_table WHERE company_id = '$cid'
             GROUP BY company_id, bank_account_id, period_month")) {
            throw new Exception(mysqli_error($conn));
        }
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
}

// Bangun ulang hanya kalau perusahaan sudah punya snapshot. Perusahaan yang belum dibangun dilewati,
// karena pembangunan awalnya dilakukan lewat scripts/rebuild_cash_balance.php.
function cashBalanceRebuildIfBuilt(mysqli $conn, string $company_id): void {
    if (cashBalanceIsBuilt($conn, $company_id, true)) {
        cashBalanceRebuildCompany($conn, $company_id);
    }
}

// Baris (bank_account_id, amount) yang jumlahnya = saldo kas per rekening pada $as_of, sama dengan saldo akhir Buku Kas.
// Perusahaan yang punya snapshot membaca bulan-bulan sebelumnya dari cash_book_balance_monthly, dan hanya bulan
// berjalan dari union. Mutasi bertanggal sesudah $as_of tidak ikut. $company_id sudah di-escape.
function cashBalanceRowsSql(mysqli $conn, string $company_id, string $as_of): string {
    $union = fn(?string $from): string => "SELECT u.bank_account_id, u.signed_amount AS amount
        FROM (" . buildCashBookUnion($company_id, $from, $as_of) . ") u";
    if (!cashBalanceIsBuilt($conn, $company_id)) return $union(null);
    $month = substr($as_of, 0, 7) . '-01';
    return "SELECT m.bank_account_id, m.amount FROM " . APP_SCHEMA . ".cash_book_balance_monthly m
        WHERE m.company_id = '$company_id' AND m.period_month < '$month'
        UNION ALL " . $union($month);
}

// Saldo semua rekening yang belum dihapus, dalam IDR. Rekening bersaldo di depan, terbesar dulu.
// Tanpa LIMIT, supaya totalnya tidak bergantung pada banyaknya rekening. Pemanggil boleh memotong daftarnya.
function cashBalanceAccounts(mysqli $conn, string $company_id, string $as_of): array {
    $rows = dbAll($conn, "SELECT ba.id, ba.bank_name, ba.bank_number, cur.currency_code, COALESCE(b.balance, 0) AS balance
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        LEFT JOIN (SELECT r.bank_account_id, SUM(r.amount) AS balance
                   FROM (" . cashBalanceRowsSql($conn, $company_id, $as_of) . ") r GROUP BY r.bank_account_id) b
               ON b.bank_account_id = ba.id
        WHERE ba.company_id = '$company_id' AND ba.deleted_at IS NULL
        ORDER BY COALESCE(b.balance, 0) = 0, b.balance DESC, ba.bank_name, ba.id");
    foreach ($rows as &$row) $row['balance'] = bcadd((string)$row['balance'], '0', 2);
    return $rows;
}

// Total kas semua rekening dalam IDR.
function cashBalanceTotal(mysqli $conn, string $company_id, string $as_of): string {
    return array_reduce(cashBalanceAccounts($conn, $company_id, $as_of), fn($sum, $row) => bcadd($sum, $row['balance'], 2), '0.00');
}
