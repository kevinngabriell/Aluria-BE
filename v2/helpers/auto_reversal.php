<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/general_journal.php';

// R2-BE-97: jurnal pembalik otomatis. Jurnal posted yang punya auto_reverse_on dibalik pada tanggal itu:
// posting baru dengan source_module 'auto_reversal' dan source_document_id = id jurnal asal, baris dibalik
// (sama seperti pembalikan dokumen di invoice_void). Jurnal asal ditandai auto_reversed_journal_id.
// Dipakai oleh finance/auto-reversal (run) dan scripts/run_auto_reversal.php (cron harian).

// Menjadwalkan pembalikan untuk satu jurnal posted. reverse_on harus setelah tanggal jurnal.
function scheduleAutoReversal($conn, string $company_id, string $journal_id, string $reverse_on, string $username): void {
    $j = dbOne($conn, "SELECT id, transaction_date, source_module, transaction_status, auto_reversed_journal_id
        FROM " . APP_SCHEMA . ".general_journal
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL", [$journal_id, $company_id]);
    if (!$j) {
        throw new InvalidArgumentException('Jurnal tidak ditemukan');
    }
    if ($j['transaction_status'] !== 'posted') {
        throw new InvalidArgumentException('Hanya jurnal posted yang bisa dijadwalkan pembalikannya');
    }
    if ($j['source_module'] === 'auto_reversal' || str_ends_with((string)$j['source_module'], '_void')) {
        throw new InvalidArgumentException('Jurnal pembalikan tidak bisa dijadwalkan lagi');
    }
    if ($j['auto_reversed_journal_id'] !== null) {
        throw new InvalidArgumentException('Jurnal ini sudah dibalik');
    }
    if ($reverse_on <= (string)$j['transaction_date']) {
        throw new InvalidArgumentException('Tanggal pembalikan harus setelah tanggal jurnal');
    }
    // Pembalikan otomatis hanya untuk akrual. Membalik baris kas/bank akan mengubah saldo tanpa uang berpindah.
    $cash = dbOne($conn, "SELECT ac.account_code, ac.account_code_name
        FROM " . APP_SCHEMA . ".general_journal_detail gjd
        JOIN " . APP_SCHEMA . ".bank_account ba ON ba.account_code_id = gjd.account_code_id AND ba.company_id = ? AND ba.deleted_at IS NULL
        JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = gjd.account_code_id
        WHERE gjd.general_journal_id = ? AND gjd.deleted_at IS NULL LIMIT 1", [$company_id, $journal_id]);
    if ($cash) {
        throw new InvalidArgumentException("Jurnal ini memakai akun kas/bank ({$cash['account_code']} {$cash['account_code_name']}), jadi tidak bisa dibalik otomatis. Pembalikan otomatis hanya untuk jurnal akrual. Koreksi kas/bank lewat voucher atau pembatalan dokumennya");
    }
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".general_journal SET auto_reverse_on = ?, updated_by = ? WHERE id = ?",
        [$reverse_on, $username, $journal_id]);
}

// Memposting semua pembalikan yang jatuh tempo sampai $as_of. Satu jurnal gagal tidak menghentikan yang lain.
// Mengembalikan jumlah yang berhasil dan daftar yang gagal (mis. periode sudah ditutup).
function runAutoReversals($conn, string $company_id, string $as_of, string $username): array {
    $due = dbAll($conn, "SELECT id, transaction_date, memo, auto_reverse_on
        FROM " . APP_SCHEMA . ".general_journal
        WHERE company_id = ? AND transaction_status = 'posted' AND deleted_at IS NULL
          AND auto_reverse_on IS NOT NULL AND auto_reverse_on <= ? AND auto_reversed_journal_id IS NULL
        ORDER BY auto_reverse_on, id", [$company_id, $as_of]);

    $posted = [];
    $failed = [];
    foreach ($due as $j) {
        $details = dbAll($conn, "SELECT account_code_id, amount FROM " . APP_SCHEMA . ".general_journal_detail
            WHERE general_journal_id = ? AND deleted_at IS NULL", [$j['id']]);
        $lines = [];
        foreach ($details as $d) {
            $lines[] = [
                'account_code_id' => $d['account_code_id'],
                'amount'          => bcmul((string)$d['amount'], '-1', MONEY_SCALE),
                'memo'            => 'Pembalikan otomatis',
            ];
        }
        try {
            $reversal_id = postGeneralJournalEntry($conn, $company_id, (string)$j['auto_reverse_on'],
                'Pembalikan otomatis: ' . (string)$j['memo'], 'auto_reversal', $j['id'], $lines, $username);
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".general_journal SET auto_reversed_journal_id = ?, updated_by = ? WHERE id = ?",
                [$reversal_id, $username, $j['id']]);
            $posted[] = ['journal_id' => $j['id'], 'reversal_id' => $reversal_id];
        } catch (Throwable $e) {
            $failed[] = ['journal_id' => $j['id'], 'reason' => $e->getMessage()];
        }
    }
    return ['due' => count($due), 'posted' => $posted, 'failed' => $failed];
}
