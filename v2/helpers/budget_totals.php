<?php

// Total Anggaran vs Realisasi. Hanya fungsi murni (tanpa koneksi DB), diuji lewat tests/report_formula_test.php.

/**
 * Total pendapatan, total beban, dan laba (pendapatan - beban), masing-masing anggaran, realisasi, dan selisih.
 * Pendapatan dan beban tidak boleh dijumlahkan jadi satu angka: keduanya berlawanan arah terhadap laba.
 * Selisih selalu realisasi - anggaran. Baris: account_type ('revenue' | 'expense'), budget, actual.
 */
function budgetProfitTotals(array $rows): array {
    $sum = [
        'revenue' => ['budget' => '0.00', 'actual' => '0.00'],
        'expense' => ['budget' => '0.00', 'actual' => '0.00'],
    ];
    foreach ($rows as $row) {
        $type = $row['account_type'];
        foreach (['budget', 'actual'] as $col) {
            $sum[$type][$col] = bcadd($sum[$type][$col], (string)$row[$col], 2);
        }
    }
    $sum['profit'] = [
        'budget' => bcsub($sum['revenue']['budget'], $sum['expense']['budget'], 2),
        'actual' => bcsub($sum['revenue']['actual'], $sum['expense']['actual'], 2),
    ];
    foreach ($sum as $key => $t) {
        $sum[$key]['variance'] = bcsub($t['actual'], $t['budget'], 2);
    }
    return $sum;
}
