<?php
// BE-TRX-21: aturan usulan jurnal manual (maker-checker). File ini murni, tanpa DB, supaya bisa dites
// lewat tests/transaction_rules_test.php. Alur lengkap ada di finance/general-journal/index.php.
//
// Input per baris memakai kolom debit dan credit (bukan tanda), karena itu yang dipahami akuntan.
// Dikonversi ke konvensi postGeneralJournalEntry(): amount positif = sisi normal akun.
//   akun asset/expense : amount = debit - credit
//   akun lainnya       : amount = credit - debit

require_once __DIR__ . '/business_rule.php';

const MANUAL_JOURNAL_DEBIT_NORMAL_TYPES = ['asset', 'expense'];

/**
 * Memvalidasi dan merapikan baris usulan. Melempar BusinessRuleException (400) bila tidak valid.
 * Mengembalikan baris dengan debit dan credit bertipe string dua desimal.
 */
function normalizeManualJournalLines(array $lines): array {
    if (count($lines) < 2) {
        throw new BusinessRuleException('Jurnal manual minimal 2 baris', 400);
    }

    $normalized   = [];
    $debit_total  = '0.00';
    $credit_total = '0.00';
    foreach (array_values($lines) as $i => $line) {
        $n       = $i + 1;
        $account = trim((string)($line['account_code_id'] ?? ''));
        if ($account === '') {
            throw new BusinessRuleException("Baris $n: account_code_id wajib diisi", 400);
        }

        $debit  = trim((string)($line['debit'] ?? '0'));
        $credit = trim((string)($line['credit'] ?? '0'));
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $debit) || !preg_match('/^\d+(\.\d{1,2})?$/', $credit)) {
            throw new BusinessRuleException("Baris $n: debit dan credit harus angka tanpa tanda minus, maksimal 2 desimal", 400);
        }
        $debit  = bcadd($debit, '0', 2);
        $credit = bcadd($credit, '0', 2);

        $has_debit  = bccomp($debit, '0', 2) > 0;
        $has_credit = bccomp($credit, '0', 2) > 0;
        if ($has_debit === $has_credit) {
            throw new BusinessRuleException("Baris $n: isi tepat satu dari debit atau credit (yang satunya 0)", 400);
        }

        $debit_total  = bcadd($debit_total, $debit, 2);
        $credit_total = bcadd($credit_total, $credit, 2);

        $memo = isset($line['memo']) && trim((string)$line['memo']) !== '' ? trim((string)$line['memo']) : null;

        // BE-91: jumlah valas opsional (selalu positif, tanda mengikuti debit/credit). Wajib untuk rekening valas,
        // dicek di finance/general-journal karena perlu tabel bank_account.
        $foreign = null;
        if (isset($line['foreign_amount']) && trim((string)$line['foreign_amount']) !== '') {
            $foreign = trim((string)$line['foreign_amount']);
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $foreign) || bccomp($foreign, '0', 2) <= 0) {
                throw new BusinessRuleException("Baris $n: jumlah valas harus angka positif, maksimal 2 desimal", 400);
            }
            $foreign = bcadd($foreign, '0', 2);
        }

        $normalized[] = ['account_code_id' => $account, 'debit' => $debit, 'credit' => $credit, 'memo' => $memo, 'foreign_amount' => $foreign];
    }

    if (bccomp($debit_total, $credit_total, 2) !== 0) {
        throw new BusinessRuleException("Total debit ($debit_total) tidak sama dengan total credit ($credit_total)", 400);
    }

    return $normalized;
}

function manualJournalAmountFor(string $account_type, string $debit, string $credit): string {
    return in_array($account_type, MANUAL_JOURNAL_DEBIT_NORMAL_TYPES, true)
        ? bcsub($debit, $credit, 2)
        : bcsub($credit, $debit, 2);
}

/**
 * Mengubah baris yang sudah dinormalisasi menjadi bentuk yang diterima postGeneralJournalEntry().
 * $account_types: map account_code_id => account_type. Akun yang tidak ada di map ditolak.
 */
function buildPostableManualJournalLines(array $normalized, array $account_types): array {
    $lines = [];
    foreach ($normalized as $line) {
        $type = $account_types[$line['account_code_id']] ?? null;
        if ($type === null) {
            throw new BusinessRuleException("Akun {$line['account_code_id']} tidak ditemukan", 400);
        }
        $amount = manualJournalAmountFor((string)$type, $line['debit'], $line['credit']);
        $postable = [
            'account_code_id' => $line['account_code_id'],
            'amount'          => $amount,
            'memo'            => $line['memo'],
        ];
        // BE-91: tanda jumlah valas sama dengan amount, supaya saldo valas dan saldo GL searah.
        if (($line['foreign_amount'] ?? null) !== null) {
            $postable['foreign_amount'] = bccomp($amount, '0', 2) < 0 ? bcmul($line['foreign_amount'], '-1', 2) : $line['foreign_amount'];
        }
        $lines[] = $postable;
    }
    return $lines;
}
