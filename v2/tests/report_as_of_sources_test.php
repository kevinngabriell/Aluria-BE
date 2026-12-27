<?php
// Tes sumber angka per tanggal: saldo piutang/hutang (ar_ap_as_of.php), omset (sales_revenue.php), dan mutasi
// rekonsiliasi bank (bank_reconciliation.php + cash_book.php).
// Run: php tests/report_as_of_sources_test.php   (exit 0 = lulus atau dilewati)
// SQL yang sama dengan laporan dijalankan di SQLite dalam memori, dengan fungsi MySQL yang dipakai didaftarkan
// di bawah. Tidak menyentuh database lain.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!class_exists('SQLite3')) { echo "SKIP: ekstensi sqlite3 tidak ada\n"; exit(0); }

define('APP_SCHEMA', 'app');
require_once __DIR__ . '/../helpers/ar_ap_as_of.php';
require_once __DIR__ . '/../helpers/sales_revenue.php';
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

$db = new SQLite3(':memory:');
$db->enableExceptions(true);
$db->exec("ATTACH ':memory:' AS app");
$db->createCollation('utf8mb4_general_ci', 'strcasecmp');
$db->createFunction('IF', fn($c, $a, $b) => $c ? $a : $b, 3);
$db->createFunction('CONCAT', fn(...$p) => in_array(null, $p, true) ? null : implode('', $p));
$db->createFunction('SIGN', fn($n) => $n === null ? null : $n <=> 0, 1);
$db->createFunction('DATEDIFF', fn($a, $b) => $a === null || $b === null ? null : intdiv(strtotime("$a UTC") - strtotime("$b UTC"), 86400), 2);
$db->createFunction('DATE_ADD', fn($d, $n) => $d === null ? null : gmdate('Y-m-d', strtotime("$d UTC") + $n * 86400), 2);
$db->createFunction('SUBSTRING_INDEX', fn($s, $sep, $n) => $s === null ? null : implode($sep, array_slice(explode($sep, $s), 0, $n)), 3);

function rows(string $sql): array {
    global $db;
    $res = $db->query(preg_replace('/INTERVAL (COALESCE\([^)]*\)) DAY/', '$1', $sql)); // sintaks INTERVAL hanya ada di MySQL
    $out = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $out[] = $r;
    return $out;
}

// Membuat tabel dari kolom yang dipakai SQL. Kolom yang tidak diisi fixture bernilai NULL.
foreach ([
    'finance_payment'     => 'id, company_id, customer_id, supplier_id, invoice_number, invoice_id, payment_date, due_amount, paid_amount, discount_amount, withholding_tax_amount, bank_fee_amount, exchange_rate, bank_account_id, transaction_status, voided_at, deleted_at, created_at, cheque_number, memo',
    'finance_transaction' => 'id, company_id, voucher_number, transaction_date, bank_account_id, transfer_to_bank_account_id, finance_category_id, amount, exchange_rate, transaction_status, deleted_at, created_at, cheque_number, payee, memo',
    'finance_category'    => 'id, category_type',
    'sales_invoice'       => 'id, company_id, customer_id, invoice_display_number, invoice_date, due_date, kurs, currency_id, status_id, voided_at, deleted_at',
    'sales_invoice_item'  => 'id, sales_invoice_id, product_id, product_name, quantity, unit_price, deleted_at',
    'purchase_invoice'    => 'id, company_id, supplier_id, invoice_display_number, invoice_date, due_date, kurs, purchase_order_id, status_id, voided_at, deleted_at',
    'purchase_order'      => 'id, currency_id',
    'sales_return'        => 'id, company_id, sales_invoice_id, return_date, refund_method, total_amount, bank_account_id, status_id, deleted_at',
    'sales_return_item'   => 'id, sales_return_id, invoice_item_id, product_id, product_name, quantity, unit_price, deleted_at',
    'purchase_return'     => 'id, company_id, purchase_invoice_id, return_date, refund_method, total_amount, bank_account_id, status_id, deleted_at',
    'sales_status'        => 'id, status_code',
    'purchase_status'     => 'id, status_code',
    'customer'            => 'id, customer_name, customer_top_days',
    'supplier'            => 'id, supplier_name, supplier_term_id',
    'payment_term'        => 'id, days',
    'currency'            => 'id, currency_name',
    'bank_account'        => 'id, company_id, account_code_id, currency_id, created_at, deleted_at',
    'account_code'        => 'id, account_type',
    'fx_revaluation'      => 'id, bank_account_id',
    'general_journal'        => 'id, company_id, source_module, source_document_id, transaction_date, transaction_status, journal_number, memo, created_at, deleted_at',
    'general_journal_detail' => 'id, general_journal_id, account_code_id, amount, foreign_amount, deleted_at',
] as $table => $columns) $db->exec("CREATE TABLE app.$table ($columns)");

function put(string $table, array ...$items): void {
    global $db;
    foreach ($items as $item) {
        $vals = array_map(fn($v) => $v === null ? 'NULL' : (is_string($v) ? "'" . SQLite3::escapeString($v) . "'" : (string)$v), $item);
        $db->exec("INSERT INTO app.$table (" . implode(',', array_keys($item)) . ") VALUES (" . implode(',', $vals) . ")");
    }
}

// Jurnal dengan baris [akun => jumlah] atau [akun => [jumlah, valas]].
function journal(string $id, string $module, string $doc, string $date, array $lines = []): void {
    put('general_journal', ['id' => $id, 'company_id' => 'C', 'source_module' => $module, 'source_document_id' => $doc,
        'transaction_date' => $date, 'transaction_status' => 'posted', 'journal_number' => "J-$id"]);
    foreach ($lines as $account => $amount) {
        [$amount, $foreign] = (array)$amount + [1 => null];
        put('general_journal_detail', ['id' => "$id-$account", 'general_journal_id' => $id, 'account_code_id' => $account, 'amount' => $amount, 'foreign_amount' => $foreign]);
    }
}

put('sales_status', ['id' => 'S-OK', 'status_code' => 'APPROVED'], ['id' => 'S-V', 'status_code' => 'VOIDED'], ['id' => 'S-D', 'status_code' => 'DRAFT']);
put('purchase_status', ['id' => 'P-OK', 'status_code' => 'APPROVED'], ['id' => 'P-V', 'status_code' => 'VOIDED']);
put('currency', ['id' => 'IDR', 'currency_name' => 'IDR'], ['id' => 'USD', 'currency_name' => 'US Dollar']);
put('customer', ['id' => 'CU', 'customer_name' => 'Pelanggan', 'customer_top_days' => 30]);
put('supplier', ['id' => 'SU', 'supplier_name' => 'Supplier']);
put('account_code', ['id' => 'AR', 'account_type' => 'asset'], ['id' => 'PPN', 'account_type' => 'liability']);

// ── Piutang & hutang per tanggal ─────────────────────────────────────────────
$inv = fn(string $id, string $date, string $status, array $more = []) => $more + ['id' => $id, 'company_id' => 'C', 'customer_id' => 'CU',
    'invoice_display_number' => $id, 'invoice_date' => $date, 'kurs' => 1, 'currency_id' => 'IDR', 'status_id' => $status];
$bill = fn(string $no, $due, array $more = []) => $more + ['id' => "B-$no", 'company_id' => 'C', 'customer_id' => 'CU', 'invoice_number' => $no,
    'due_amount' => $due, 'paid_amount' => 0, 'transaction_status' => 'posted'];

// I1: 1.000, dibayar 400 pada 10 Feb, pembayaran di-void 5 Mar.
put('sales_invoice', $inv('I1', '2026-01-10', 'S-OK'));
put('finance_payment', $bill('I1', 1000), ['id' => 'PAY1', 'company_id' => 'C', 'customer_id' => 'CU', 'invoice_number' => 'I1',
    'payment_date' => '2026-02-10', 'paid_amount' => 400, 'transaction_status' => 'voided', 'voided_at' => '2026-03-05 09:00:00']);
journal('v-pay1', 'finance_payment_void', 'PAY1', '2026-03-05');
// I2: 500 terbit Januari, di-void 15 Mar. Void menghapus lunak baris tagihan.
put('sales_invoice', $inv('I2', '2026-01-20', 'S-V', ['voided_at' => '2026-03-15 10:00:00']));
put('finance_payment', $bill('I2', 500, ['deleted_at' => '2026-03-15 10:00:00']));
journal('v-i2', 'sales_invoice_void', 'I2', '2026-03-15');
// I3: USD 100 kurs 15.000, retur nota kredit USD 20 pada 20 Feb (due_amount sudah turun jadi 80).
put('sales_invoice', $inv('I3', '2026-02-01', 'S-OK', ['kurs' => 15000, 'currency_id' => 'USD']));
put('finance_payment', $bill('I3', 80));
put('sales_return', ['id' => 'R3', 'company_id' => 'C', 'sales_invoice_id' => 'I3', 'return_date' => '2026-02-20', 'refund_method' => 'credit_note', 'total_amount' => 20, 'status_id' => 'S-OK']);
// Retur tunai dan retur draft tidak pernah mengurangi tagihan.
put('sales_return', ['id' => 'R1', 'company_id' => 'C', 'sales_invoice_id' => 'I1', 'return_date' => '2026-06-01', 'refund_method' => 'cash_refund', 'total_amount' => 50, 'status_id' => 'S-OK'],
    ['id' => 'R1D', 'company_id' => 'C', 'sales_invoice_id' => 'I1', 'return_date' => '2026-06-01', 'refund_method' => 'credit_note', 'total_amount' => 70, 'status_id' => 'S-D']);

function outstanding(string $side, string $as_of): array {
    $join = $side === 'ar'
        ? "LEFT JOIN app.sales_invoice si ON si.company_id = fp.company_id AND si.customer_id = fp.customer_id AND si.invoice_display_number = fp.invoice_number AND si.deleted_at IS NULL"
        : "LEFT JOIN app.purchase_invoice pi ON pi.company_id = fp.company_id AND pi.supplier_id = fp.supplier_id AND pi.invoice_display_number = fp.invoice_number AND pi.deleted_at IS NULL";
    $out = [];
    foreach (rows(arApAsOfSideSql($side, 'C', $as_of, $join)) as $r) $out[$r['invoice_number']] = number_format($r['outstanding'], 2, '.', '');
    ksort($out);
    return $out;
}

check_ok('ar: invoice voided later is still owed before the void', outstanding('ar', '2026-01-31'), ['I1' => '1000.00', 'I2' => '500.00']);
check_ok('ar: payment voided later still counts, credit note after the date is added back', outstanding('ar', '2026-02-15'), ['I1' => '600.00', 'I2' => '500.00', 'I3' => '1500000.00']);
check_ok('ar: credit note lowers the balance from its own date', outstanding('ar', '2026-02-20'), ['I1' => '600.00', 'I2' => '500.00', 'I3' => '1200000.00']);
check_ok('ar: payment void restores the balance on the void date', outstanding('ar', '2026-03-05')['I1'], '1000.00');
check_ok('ar: voided invoice is gone from the void date', isset(outstanding('ar', '2026-03-15')['I2']), false);
check_ok('ar: day before the void it is still there', outstanding('ar', '2026-03-14')['I2'], '500.00');
check_ok('ar: invoice dated after the report date is left out', outstanding('ar', '2026-01-15'), ['I1' => '1000.00']);

$r = rows(arApAsOfSideSql('ar', 'C', '2026-03-20', "LEFT JOIN app.sales_invoice si ON si.invoice_display_number = fp.invoice_number"));
$i3 = array_values(array_filter($r, fn($x) => $x['invoice_number'] === 'I3'))[0];
check_ok('ar: row carries the fields the FX revaluation needs',
    [$i3['type'], $i3['partner_id'], $i3['document_id'], $i3['currency_id'], $i3['currency_code'], (float)$i3['kurs'], (float)$i3['outstanding_valas'], $i3['due_date'], $i3['days_overdue']],
    ['ar', 'CU', 'I3', 'USD', 'US Dollar', 15000.0, 80.0, '2026-03-03', 17]);

// Koreksi PPN 11/12 juga menurunkan due_amount tanpa tanggal: 120 -> 110 pada 10 Apr.
put('sales_invoice', $inv('I4', '2026-02-01', 'S-OK'));
put('finance_payment', $bill('I4', 110));
journal('corr', 'sales_invoice_tax_correction', 'I4', '2026-04-10', ['PPN' => -10, 'AR' => -10]);
check_ok('ar: PPN correction counts from its journal date', [outstanding('ar', '2026-04-09')['I4'], outstanding('ar', '2026-04-10')['I4']], ['120.00', '110.00']);

// Hutang: aturan yang sama, mata uang ikut PO.
put('purchase_order', ['id' => 'PO1', 'currency_id' => 'USD']);
put('purchase_invoice', ['id' => 'A1', 'company_id' => 'C', 'supplier_id' => 'SU', 'invoice_display_number' => 'A1', 'invoice_date' => '2026-01-05', 'kurs' => 16000, 'purchase_order_id' => 'PO1', 'status_id' => 'P-V', 'voided_at' => '2026-02-10 08:00:00']);
put('finance_payment', ['id' => 'B-A1', 'company_id' => 'C', 'supplier_id' => 'SU', 'invoice_number' => 'A1', 'due_amount' => 10, 'paid_amount' => 0, 'transaction_status' => 'posted', 'deleted_at' => '2026-02-10 08:00:00']);
check_ok('ap: void without a journal falls back to voided_at', [outstanding('ap', '2026-02-09'), outstanding('ap', '2026-02-10')], [['A1' => '160000.00'], []]);

// ── Omset ─────────────────────────────────────────────────────────────────────
put('sales_invoice_item',
    ['id' => 'L1', 'sales_invoice_id' => 'I1', 'product_id' => 'PR', 'product_name' => 'Barang', 'quantity' => 10, 'unit_price' => 100],
    ['id' => 'L2', 'sales_invoice_id' => 'I2', 'product_id' => 'PR', 'product_name' => 'Barang', 'quantity' => 5, 'unit_price' => 100],
    ['id' => 'L3', 'sales_invoice_id' => 'I3', 'product_id' => 'PX', 'product_name' => 'Ekspor', 'quantity' => 10, 'unit_price' => 10]);
put('sales_return_item', ['id' => 'RL3', 'sales_return_id' => 'R3', 'invoice_item_id' => 'L3', 'product_id' => 'PX', 'product_name' => 'Ekspor', 'quantity' => 2, 'unit_price' => 10],
    ['id' => 'RL1D', 'sales_return_id' => 'R1D', 'invoice_item_id' => 'L1', 'product_id' => 'PR', 'product_name' => 'Barang', 'quantity' => 1, 'unit_price' => 70]);
put('sales_invoice', $inv('ID', '2026-01-25', 'S-D')); // draft
put('sales_invoice_item', ['id' => 'LD', 'sales_invoice_id' => 'ID', 'product_id' => 'PR', 'product_name' => 'Barang', 'quantity' => 9, 'unit_price' => 100]);

$revenue = fn(string $from, string $to): float => (float)rows("SELECT COALESCE(SUM(x.revenue), 0) AS r FROM " . salesRevenueLinesSql('C', $from, $to) . " x")[0]['r'];
check_ok('revenue: a later void does not change the invoice month', $revenue('2026-01-01', '2026-01-31'), 1500.0);
check_ok('revenue: return is a minus in its own month, at the invoice rate', $revenue('2026-02-01', '2026-02-28'), 1200000.0);
check_ok('revenue: void is a minus in the void month', $revenue('2026-03-01', '2026-03-31'), -500.0);
check_ok('revenue: full range nets to live invoices minus returns', $revenue('2026-01-01', '2026-12-31'), 1201000.0);
$lines = rows("SELECT x.* FROM " . salesRevenueLinesSql('C', '2026-03-01', '2026-03-31') . " x");
check_ok('revenue: void line has signed quantity and its keys', [count($lines), $lines[0]['kind'], $lines[0]['date'], $lines[0]['quantity'], $lines[0]['sales_invoice_id'], $lines[0]['sales_invoice_item_id'], $lines[0]['customer_id']],
    [1, 'void', '2026-03-15', -5, 'I2', 'L2', 'CU']);

// ── Rekonsiliasi bank = Buku Kas ──────────────────────────────────────────────
put('bank_account', ['id' => 'BIDR', 'company_id' => 'C', 'account_code_id' => 'GL-IDR', 'currency_id' => 'IDR'], ['id' => 'BUSD', 'company_id' => 'C', 'account_code_id' => 'GL-USD', 'currency_id' => 'USD']);
put('finance_category', ['id' => 'IN', 'category_type' => 'debit'], ['id' => 'OUT', 'category_type' => 'credit']);
$pay = fn(string $id, string $bank, $paid, $rate, $fee = 0, string $status = 'posted') => ['id' => $id, 'company_id' => 'C', 'customer_id' => 'CU', 'invoice_number' => "NO-$id",
    'payment_date' => '2026-05-02', 'paid_amount' => $paid, 'bank_fee_amount' => $fee, 'exchange_rate' => $rate, 'bank_account_id' => $bank, 'transaction_status' => $status];
$voucher = fn(string $id, string $bank, string $cat, $amount, $rate = 1, string $status = 'posted', ?string $to = null) => ['id' => $id, 'company_id' => 'C', 'voucher_number' => "V-$id",
    'transaction_date' => '2026-05-03', 'bank_account_id' => $bank, 'transfer_to_bank_account_id' => $to, 'finance_category_id' => $cat, 'amount' => $amount, 'exchange_rate' => $rate, 'transaction_status' => $status];
put('finance_payment', $pay('U1', 'BIDR', 100, 15500, 2), $pay('U2', 'BUSD', 100, 15500, 2), $pay('U3', 'BIDR', 700, 1, 0, 'voided'));
journal('v-u3', 'finance_payment_void', 'U3', '2026-06-01', ['GL-IDR' => -700]);
put('finance_transaction', $voucher('T1', 'BIDR', 'OUT', 250, 1, 'voided', 'BX'), $voucher('T2', 'BUSD', 'OUT', 30, 15600));
journal('v-t1', 'finance_transaction_void', 'T1', '2026-06-02', ['GL-IDR' => 250]);
// Voucher IDR yang dulu dijadwalkan dibalik otomatis.
put('finance_transaction', $voucher('T3', 'BIDR', 'OUT', 40));
journal('j-t3', 'finance_transaction', 'T3', '2026-05-03', ['GL-IDR' => -40]);
journal('rev', 'auto_reversal', 'j-t3', '2026-06-03', ['GL-IDR' => 40]);
// Jurnal manual dua baris di akun rekening yang sama, dan satu di rekening valas.
journal('man', 'manual_journal', 'man', '2026-05-04', ['GL-IDR' => 60]);
put('general_journal_detail', ['id' => 'man-2', 'general_journal_id' => 'man', 'account_code_id' => 'GL-IDR', 'amount' => 15]);
journal('manusd', 'manual_journal', 'manusd', '2026-05-04', ['GL-USD' => [155000, 10]]);
// Revaluasi kurs: jurnal baru menunjuk baris fx_revaluation, jurnal lama menunjuk rekening langsung.
put('fx_revaluation', ['id' => 'FXROW', 'bank_account_id' => 'BUSD']);
journal('fx-new', 'fx_revaluation', 'FXROW', '2026-05-31', ['GL-USD' => 9000]);
journal('fx-old', 'fx_revaluation', 'BUSD', '2026-04-30', ['GL-USD' => 4000]);

$book = fn(string $bank, string $from, string $to) => groupBankBookRows(rows(str_replace('u.bank_account_id = ?', "u.bank_account_id = '$bank'", bankBookRowsSql('C', $from, $to))));
$cash = fn(string $bank, string $from, string $to) => (float)rows("SELECT COALESCE(SUM(u.signed_amount), 0) AS s FROM (" . buildCashBookUnion('C', $from, $to) . ") u WHERE u.bank_account_id = '$bank'")[0]['s'];
$brief = function (array $rows): array {
    $out = array_map(fn($r) => "{$r['source']} {$r['document_type']}:{$r['id']} {$r['amount']}", $rows);
    sort($out);
    return $out;
};

$may = $book('BIDR', '2026-05-01', '2026-05-31');
check_ok('recon: IDR account shows rupiah, voided documents keep their original row', $brief($may), [
    'manual_journal general_journal:man 75.00',
    'payment finance_payment:U1 1519000.00',
    'payment finance_payment:U3 700.00',
    'voucher finance_transaction:T1 -250.00',
    'voucher finance_transaction:T3 -40.00',
]);
$june = $book('BIDR', '2026-06-01', '2026-06-30');
check_ok('recon: void and automatic reversal rows point to their own journal', $brief($june), [
    'auto_reversal general_journal:rev 40.00',
    'payment_void general_journal:v-u3 -700.00',
    'voucher_void general_journal:v-t1 250.00',
]);
$sum = fn(array $rows): float => array_sum(array_map(fn($r) => (float)$r['amount'], $rows));
check_ok('recon: totals equal the cash book', [$sum($may), $sum($june)], [$cash('BIDR', '2026-05-01', '2026-05-31'), $cash('BIDR', '2026-06-01', '2026-06-30')]);
check_ok('recon: foreign account stays in its own currency, revaluation is not a bank movement', $brief($book('BUSD', '2026-04-01', '2026-06-30')), [
    'manual_journal general_journal:manusd 10.00',
    'payment finance_payment:U2 98.00',
    'voucher finance_transaction:T2 -30.00',
]);
check_ok('cash book: old and new revaluation journals both map to the bank account',
    array_column(rows("SELECT u.signed_amount AS a FROM (" . buildCashBookUnion('C') . ") u WHERE u.bank_account_id = 'BUSD' AND u.flow = 'fx_revaluation' ORDER BY u.transaction_date"), 'a'), [4000, 9000]);

// Baris pembalik bisa dicocokkan sebagai general_journal; asli dan pembaliknya tidak saling tertukar.
$void_row = array_values(array_filter($june, fn($r) => $r['source'] === 'payment_void'))[0];
check_ok('recon: void row can be matched to a statement line', bankMatchProblem('2026-06-01', '-700.00', 0, [['document_type' => $void_row['document_type'], 'document_id' => $void_row['id'], 'date' => $void_row['date'], 'amount' => $void_row['amount']]]), null);

echo "\n" . ($total - $failures) . "/$total passed\n";
exit($failures === 0 ? 0 : 1);
