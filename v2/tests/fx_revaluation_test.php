<?php
// Unit check for buildRevaluationLines() (butir 3 v77, revaluasi kas valas).
// Run: php tests/fx_revaluation_test.php   (exit 0 = all passed)

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/fx_revaluation.php';

$failures = 0;
$total    = 0;

function check_eq(string $name, $actual, $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

// Jumlah debit-equivalent harus nol. Tanda sisi lawan mengikuti saldo normal akun selisih kurs.
function debit_eq_sum(array $lines, string $fx_type): string {
    $sum = '0';
    foreach ($lines as $i => $l) {
        $is_fx = $i === 1;
        $dn    = $is_fx ? in_array($fx_type, ['asset', 'expense'], true) : true;
        $sum   = bcadd($sum, $dn ? $l['amount'] : bcmul($l['amount'], '-1', 2), 2);
    }
    return $sum;
}

// Gain pada kas: kas naik, selisih kurs revenue (kredit).
$l = buildRevaluationLines('BANK', '50000', 'FX', 'revenue');
check_eq('gain: bank +50000.00', $l[0]['amount'], '50000.00', $failures, $total);
check_eq('gain: fx revenue kredit +50000.00', $l[1]['amount'], '50000.00', $failures, $total);
check_eq('gain: seimbang', debit_eq_sum($l, 'revenue'), '0.00', $failures, $total);

// Loss pada kas dengan akun selisih kurs expense (debit-normal).
$l = buildRevaluationLines('BANK', '-30000', 'FX', 'expense');
check_eq('loss: bank -30000.00', $l[0]['amount'], '-30000.00', $failures, $total);
check_eq('loss: fx expense debit +30000.00', $l[1]['amount'], '30000.00', $failures, $total);
check_eq('loss: seimbang', debit_eq_sum($l, 'expense'), '0.00', $failures, $total);

// Gain dengan akun selisih kurs expense: beban dikurangi (kredit).
$l = buildRevaluationLines('BANK', '50000', 'FX', 'expense');
check_eq('gain expense: fx -50000.00', $l[1]['amount'], '-50000.00', $failures, $total);
check_eq('gain expense: seimbang', debit_eq_sum($l, 'expense'), '0.00', $failures, $total);

// Pembulatan setengah ke atas ke sen.
$l = buildRevaluationLines('BANK', '10.005', 'FX', 'revenue');
check_eq('pembulatan: 10.005 -> 10.01', $l[0]['amount'], '10.01', $failures, $total);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
