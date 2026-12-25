<?php
// Unit check untuk bankMatchProblem() (R2-BE-96: pencocokan rekening koran satu-banyak dan toleransi tanggal).
// Run: php tests/bank_match_rules_test.php   (exit 0 = all passed)
// Hanya fungsi murni yang diuji. Aturan unik per dokumen dijaga database (uq_bsm_document).

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/bank_reconciliation.php';

$failures = 0;
$total    = 0;

function check_ok(string $name, $actual, $expected): void {
    global $failures, $total;
    $total++;
    if ($actual === $expected) {
        echo "ok   $name\n";
        return;
    }
    $failures++;
    echo "FAIL $name\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
}

function doc(string $id, string $date, string $amount, string $type = 'finance_payment'): array {
    return ['document_type' => $type, 'document_id' => $id, 'date' => $date, 'amount' => $amount];
}

// 1 dokumen, persis.
check_ok('single exact match is allowed',
    bankMatchProblem('2026-12-01', '1500000.00', 0, [doc('a', '2026-12-01', '1500000.00')]), null);

// Pecahan: tiga pelunasan jadi satu baris transfer.
check_ok('split: three documents sum to the line',
    bankMatchProblem('2026-12-05', '3000000.00', 0, [
        doc('a', '2026-12-05', '1000000.00'),
        doc('b', '2026-12-05', '1250000.50'),
        doc('c', '2026-12-05', '749999.50'),
    ]), null);

// Pecahan dengan nilai negatif (uang keluar), tanda harus cocok.
check_ok('split: negative amounts sum to negative line',
    bankMatchProblem('2026-12-06', '-500000.00', 0, [doc('a', '2026-12-06', '-200000.00', 'finance_transaction'), doc('b', '2026-12-06', '-300000.00', 'finance_transaction')]), null);

// Jumlah tidak sama.
$r = bankMatchProblem('2026-12-05', '3000000.00', 0, [doc('a', '2026-12-05', '1000000.00')]);
check_ok('sum mismatch is rejected with 422', $r['code'] ?? null, 422);

// Selisih satu sen tetap ditolak.
$r = bankMatchProblem('2026-12-05', '1000000.00', 0, [doc('a', '2026-12-05', '999999.99')]);
check_ok('one cent difference is rejected', $r['code'] ?? null, 422);

// Toleransi tanggal: 2 hari dengan toleransi 3 boleh.
check_ok('date within tolerance is allowed',
    bankMatchProblem('2026-12-03', '250000.00', 3, [doc('a', '2026-12-01', '250000.00')]), null);

// Toleransi tanggal: 2 hari dengan toleransi 0 ditolak.
$r = bankMatchProblem('2026-12-03', '250000.00', 0, [doc('a', '2026-12-01', '250000.00')]);
check_ok('date outside tolerance is rejected', $r['code'] ?? null, 422);

// Toleransi berlaku dua arah (dokumen setelah tanggal baris).
check_ok('tolerance works for a later document date',
    bankMatchProblem('2026-12-01', '250000.00', 1, [doc('a', '2026-12-02', '250000.00')]), null);

// Lewat batas toleransi maksimum.
$r = bankMatchProblem('2026-12-01', '1.00', 8, [doc('a', '2026-12-01', '1.00')]);
check_ok('tolerance above 7 days is rejected', $r['code'] ?? null, 400);

// Tanpa dokumen.
$r = bankMatchProblem('2026-12-01', '1.00', 0, []);
check_ok('empty document list is rejected', $r['code'] ?? null, 400);

// Dokumen duplikat.
$r = bankMatchProblem('2026-12-01', '2.00', 0, [doc('a', '2026-12-01', '1.00'), doc('a', '2026-12-01', '1.00')]);
check_ok('duplicate document in one request is rejected', $r['code'] ?? null, 400);

// Tipe berbeda dengan id sama dianggap dokumen berbeda.
check_ok('same id with different type is not a duplicate',
    bankMatchProblem('2026-12-01', '2.00', 0, [doc('a', '2026-12-01', '1.00', 'finance_payment'), doc('a', '2026-12-01', '1.00', 'finance_transaction')]), null);

// Terlalu banyak dokumen.
$many = [];
for ($i = 0; $i < BANK_MATCH_MAX_DOCUMENTS + 1; $i++) { $many[] = doc("d$i", '2026-12-01', '1.00'); }
$r = bankMatchProblem('2026-12-01', (string)(BANK_MATCH_MAX_DOCUMENTS + 1), 0, $many);
check_ok('more than the document limit is rejected', $r['code'] ?? null, 400);

echo "\n" . ($total - $failures) . "/$total passed\n";
exit($failures === 0 ? 0 : 1);
