<?php
// Unit check untuk aturan transaksi yang tidak butuh database: BE-TRX-16 (dokumen turunan),
// BE-TRX-19 (kelas error bisnis), dan BE-TRX-20 (diff audit).
// Run: php tests/transaction_rules_test.php   (exit 0 = all passed)
// Yang butuh MySQL (lockApprovedParent, assertChildWithinParent, txAfterCommit, dan
// posting periode) belum tercakup di sini; lihat catatan di laporan perubahan.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/business_rule.php';
require_once __DIR__ . '/../helpers/audit_log.php';

$failures = 0;
$total    = 0;

function check(string $name, bool $actual, bool $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

// BusinessRuleException: kode HTTP dipakai sebagai kode exception, default 409.
$e = new BusinessRuleException('x', 400);
check('business rule keeps http code', $e->getCode() === 400, true, $failures, $total);
$e = new BusinessRuleException('x');
check('business rule defaults to 409', $e->getCode() === 409, true, $failures, $total);
check('business rule is RuntimeException', (new BusinessRuleException('x')) instanceof RuntimeException, true, $failures, $total);

// auditFieldDiff: tidak ada perubahan -> null.
check('diff: no change is null', auditFieldDiff(['kurs' => '1.000'], ['kurs' => '1.000']) === null, true, $failures, $total);

// auditFieldDiff: field yang berubah tercatat dengan from/to, field lain tidak.
$diff = json_decode(auditFieldDiff(['kurs' => '15000.000', 'term_id' => 'a'], ['kurs' => '16000.000', 'term_id' => 'a']), true);
check('diff: only changed field present', array_keys($diff) === ['kurs'], true, $failures, $total);
check('diff: from/to recorded', $diff['kurs'] === ['from' => '15000.000', 'to' => '16000.000'], true, $failures, $total);

// auditFieldDiff: nilai null dibandingkan dengan string kosong sebagai berbeda dari nilai terisi.
$diff = json_decode(auditFieldDiff(['term_id' => null], ['term_id' => 'net30']), true);
check('diff: null to value recorded', $diff['term_id'] === ['from' => null, 'to' => 'net30'], true, $failures, $total);

// auditFieldDiff: UTF-8 tidak di-escape (JSON_UNESCAPED_UNICODE), supaya log mudah dibaca.
$json = auditFieldDiff(['remarks' => 'a'], ['remarks' => 'ö']);
check('diff: unicode kept readable', str_contains((string)$json, 'ö'), true, $failures, $total);

// BE-TRX-21: usulan jurnal manual (maker-checker). Aturan murni, tanpa DB.
require_once __DIR__ . '/../helpers/manual_journal_rules.php';

function ruleThrows(callable $fn, int $code): bool {
    try {
        $fn();
        return false;
    } catch (BusinessRuleException $e) {
        return $e->getCode() === $code;
    }
}

$balanced = [
    ['account_code_id' => 'cash', 'debit' => '100', 'credit' => '0'],
    ['account_code_id' => 'rev', 'debit' => '0', 'credit' => '100.5'],
    ['account_code_id' => 'cash', 'debit' => '0.50', 'credit' => '0'],
];
check('manual: unbalanced rejected 400', ruleThrows(fn() => normalizeManualJournalLines([
    ['account_code_id' => 'a', 'debit' => '100', 'credit' => '0'],
    ['account_code_id' => 'b', 'debit' => '0', 'credit' => '90'],
]), 400), true, $failures, $total);
check('manual: one line only rejected 400', ruleThrows(fn() => normalizeManualJournalLines([
    ['account_code_id' => 'a', 'debit' => '100', 'credit' => '0'],
]), 400), true, $failures, $total);
check('manual: both debit and credit rejected 400', ruleThrows(fn() => normalizeManualJournalLines([
    ['account_code_id' => 'a', 'debit' => '10', 'credit' => '10'],
    ['account_code_id' => 'b', 'debit' => '0', 'credit' => '0'],
]), 400), true, $failures, $total);
check('manual: negative amount rejected 400', ruleThrows(fn() => normalizeManualJournalLines([
    ['account_code_id' => 'a', 'debit' => '-10', 'credit' => '0'],
    ['account_code_id' => 'b', 'debit' => '0', 'credit' => '-10'],
]), 400), true, $failures, $total);
check('manual: three decimals rejected 400', ruleThrows(fn() => normalizeManualJournalLines([
    ['account_code_id' => 'a', 'debit' => '10.123', 'credit' => '0'],
    ['account_code_id' => 'b', 'debit' => '0', 'credit' => '10.123'],
]), 400), true, $failures, $total);

$normalized = normalizeManualJournalLines($balanced);
check('manual: balanced accepted', count($normalized) === 3, true, $failures, $total);

// Konversi ke konvensi postGeneralJournalEntry: asset/expense = debit-credit, lainnya = credit-debit.
$postable = buildPostableManualJournalLines($normalized, ['cash' => 'asset', 'rev' => 'revenue']);
check('manual: asset debit positive', $postable[0]['amount'] === '100.00', true, $failures, $total);
check('manual: revenue credit positive', $postable[1]['amount'] === '100.50', true, $failures, $total);
check('manual: asset small debit', $postable[2]['amount'] === '0.50', true, $failures, $total);

// Debit-equivalent (sama seperti postGeneralJournalEntry) harus nol: asset/expense +, lainnya -.
$debit_equivalent = '0.00';
$types = ['cash' => 'asset', 'rev' => 'revenue'];
foreach ($postable as $line) {
    $sign = in_array($types[$line['account_code_id']], MANUAL_JOURNAL_DEBIT_NORMAL_TYPES, true) ? '1' : '-1';
    $debit_equivalent = bcadd($debit_equivalent, bcmul($line['amount'], $sign, 2), 2);
}
check('manual: converted lines balance to zero', bccomp($debit_equivalent, '0.00', 2) === 0, true, $failures, $total);

check('manual: unknown account rejected 400', ruleThrows(fn() => buildPostableManualJournalLines($normalized, ['cash' => 'asset']), 400), true, $failures, $total);

// BE-TRX-21 (PPN & selisih harga): pemisahan retur. Murni, tanpa database.
require_once __DIR__ . '/../helpers/invoice_tax_math.php';

// Pembelian: 2 unit, net 2000 (1000/unit), PPN 200, total 2200. PO 900/unit, jadi beban PO 1800, selisih 200.
$pi_split = ['gross' => '2200.00', 'vat' => '200.00', 'net' => '2000.00', 'po_net' => '1800.00', 'variance' => '200.00'];
$full = invoiceReturnItemParts('purchase', $pi_split, '2', '2', true);
check('purchase full return: gross 2200', bccomp($full['gross'], '2200.00', 2) === 0, true, $failures, $total);
check('purchase full return: expense 1800', bccomp($full['expense'], '1800.00', 2) === 0, true, $failures, $total);
check('purchase full return: variance 200', bccomp($full['variance'], '200.00', 2) === 0, true, $failures, $total);
check('purchase full return: ppn 200', bccomp($full['ppn'], '200.00', 2) === 0, true, $failures, $total);

$half = invoiceReturnItemParts('purchase', $pi_split, '1', '2', true);
check('purchase half return: gross 1100', bccomp($half['gross'], '1100.00', 2) === 0, true, $failures, $total);
check('purchase half return: expense 900 + variance 100 + ppn 100 = gross', bccomp(bcadd(bcadd($half['expense'], $half['variance'], 2), $half['ppn'], 2), $half['gross'], 2) === 0 && bccomp($half['variance'], '100.00', 2) === 0, true, $failures, $total);

// Faktur lama (diposting kotor): seluruh gross masuk beban, tanpa PPN dan selisih.
$legacy = invoiceReturnItemParts('purchase', ['gross' => '2200.00', 'vat' => '0', 'net' => '2200.00', 'po_net' => '2200.00', 'variance' => '0'], '1', '2', false);
check('legacy purchase return: gross 1100 goes entirely to expense', bccomp($legacy['gross'], '1100.00', 2) === 0 && bccomp($legacy['expense'], '1100.00', 2) === 0 && bccomp($legacy['ppn'], '0.00', 2) === 0, true, $failures, $total);

// Penjualan: 2 unit, net 1000, PPN 100, total 1100. Retur 1 unit.
$si_split = ['gross' => '1100.00', 'net' => '1000.00', 'ppn' => '100.00'];
$sales = invoiceReturnItemParts('sales', $si_split, '1', '2', true);
check('sales half return: net 500, ppn 50, gross 550', bccomp($sales['net'], '500.00', 2) === 0 && bccomp($sales['ppn'], '50.00', 2) === 0 && bccomp($sales['gross'], '550.00', 2) === 0, true, $failures, $total);
check('sales return: expense (revenue) equals net', bccomp($sales['expense'], $sales['net'], 2) === 0 && bccomp($sales['variance'], '0.00', 2) === 0, true, $failures, $total);

// Pembulatan: 1 dari 3 unit tidak boleh membuat jurnal tidak seimbang.
$third = invoiceReturnItemParts('purchase', ['gross' => '1000.00', 'vat' => '100.00', 'net' => '900.00', 'po_net' => '900.00', 'variance' => '0'], '1', '3', true);
check('rounding purchase: expense + variance + ppn = gross', bccomp(bcadd(bcadd($third['expense'], $third['variance'], 2), $third['ppn'], 2), $third['gross'], 2) === 0, true, $failures, $total);

$zero_rejected = false;
try { invoiceReturnItemParts('sales', $si_split, '1', '0', true); } catch (InvalidArgumentException $e) { $zero_rejected = true; }
check('zero invoice qty rejected', $zero_rejected, true, $failures, $total);

$sum = sumInvoiceReturnParts([$full, $half], ['gross', 'ppn']);
check('sumInvoiceReturnParts adds gross and ppn', bccomp($sum['gross'], '3300.00', 2) === 0 && bccomp($sum['ppn'], '300.00', 2) === 0, true, $failures, $total);

// BE-TRX-21 (selisih harga): toleransi 2% dari harga PO.
$po_split = [
    'within' => ['product_name' => 'A', 'po_net' => '1000.00', 'variance' => '20.00'],   // 2.0% tepat: boleh
    'over'   => ['product_name' => 'B', 'po_net' => '1000.00', 'variance' => '-30.00'],  // 3% lebih murah: ditolak
    'nopo'   => ['product_name' => 'C', 'po_net' => '500.00', 'variance' => '0.00'],     // tanpa selisih
];
$viol = purchasePriceToleranceViolations($po_split);
check('price tolerance: 2% exactly is allowed', !in_array('A', $viol, true), true, $failures, $total);
check('price tolerance: 3% below PO is rejected (absolute value)', $viol === ['B'], true, $failures, $total);

// BE-91: jumlah valas pada jurnal manual mengikuti tanda baris (debit = +, credit = -).
require_once __DIR__ . '/../helpers/bank_reconciliation.php';
$fx_norm = normalizeManualJournalLines([
    ['account_code_id' => 'bank-usd', 'debit' => '1000.00', 'credit' => '0', 'foreign_amount' => '100.00'],
    ['account_code_id' => 'equity',   'debit' => '0', 'credit' => '1000.00'],
]);
check('manual valas: jumlah valas terbaca', $fx_norm[0]['foreign_amount'] === '100.00' && $fx_norm[1]['foreign_amount'] === null, true, $failures, $total);
$fx_post = buildPostableManualJournalLines($fx_norm, ['bank-usd' => 'asset', 'equity' => 'equity']);
check('manual valas: tanda ikut amount (debit pada aset = +)', $fx_post[0]['foreign_amount'] === '100.00', true, $failures, $total);
$fx_cr = normalizeManualJournalLines([
    ['account_code_id' => 'bank-usd', 'debit' => '0', 'credit' => '500.00', 'foreign_amount' => '50.00'],
    ['account_code_id' => 'expense',  'debit' => '500.00', 'credit' => '0'],
]);
$fx_cr_post = buildPostableManualJournalLines($fx_cr, ['bank-usd' => 'asset', 'expense' => 'expense']);
check('manual valas: kredit pada aset = foreign negatif', $fx_cr_post[0]['foreign_amount'] === '-50.00', true, $failures, $total);
$fx_bad = false;
try { normalizeManualJournalLines([['account_code_id' => 'a', 'debit' => '10', 'credit' => '0', 'foreign_amount' => '0']
    , ['account_code_id' => 'b', 'debit' => '0', 'credit' => '10']]); } catch (BusinessRuleException $e) { $fx_bad = $e->getCode() === 400; }
check('manual valas: jumlah valas nol ditolak', $fx_bad, true, $failures, $total);

// BE-96: pencocokan rekening koran sederhana (tanggal dan jumlah bertanda sama persis, satu kali pakai).
$rec = matchBankStatement(
    [
        ['date' => '2026-12-01', 'amount' => '-250000', 'description' => 'Biaya admin'],
        ['date' => '2026-12-02', 'amount' => '1000000', 'description' => 'Transfer masuk'],
        ['date' => '2026-12-03', 'amount' => '1000000', 'description' => 'Transfer masuk kedua'],
    ],
    [
        ['id' => 'v1', 'date' => '2026-12-01', 'amount' => '-250000.00', 'source' => 'voucher', 'reference' => 'V-1'],
        ['id' => 'p1', 'date' => '2026-12-02', 'amount' => '1000000.00', 'source' => 'payment', 'reference' => 'INV-1'],
        ['id' => 'x1', 'date' => '2026-12-09', 'amount' => '-75000.00', 'source' => 'voucher', 'reference' => 'V-2'],
    ]
);
check('rekonsiliasi: dua baris cocok', count($rec['matched']) === 2, true, $failures, $total);
check('rekonsiliasi: baris rekening koran tanpa pasangan', count($rec['unmatched_statement']) === 1 && $rec['unmatched_statement'][0]['description'] === 'Transfer masuk kedua', true, $failures, $total);
check('rekonsiliasi: mutasi buku tanpa pasangan', count($rec['unmatched_book']) === 1 && $rec['unmatched_book'][0]['id'] === 'x1', true, $failures, $total);
check('rekonsiliasi: selisih total', $rec['totals']['difference'] === '1075000.00', true, $failures, $total);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
