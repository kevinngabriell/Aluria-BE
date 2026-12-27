<?php
require_once dirname(__DIR__, 2) . '/v2/helpers/month_end_checklist.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/gross_profit.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/accounting_period.php';

/**
 * Penyesuaian akhir bulan di MySQL sungguhan (schema aluria_test): persediaan untuk metode HPP manual,
 * revaluasi saldo valas, jurnal pembuka saat pindah ke FIFO, dan penolakan tutup periode.
 *
 * Cerita stok: 10 barang @1.000 diterima 5 Okt, 4 dikirim 20 Okt, faktur pembelian baru datang 3 Nov.
 */
final class PeriodAdjustmentTest extends DbTestCase {
    private const COMPANY  = 'co-tutup';
    private const USER     = 'uji-tutup';
    private const PRODUCT  = 'prod-a';
    private const LOCATION = 'loc-gudang';

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany(self::COMPANY, 'active', ['company_code' => 'TTP', 'company_name' => 'PT Uji Tutup']);
        $this->insertRow('warehouse_location', ['id' => self::LOCATION, 'company_id' => self::COMPANY, 'location_name' => 'Gudang', 'created_by' => self::USER]);
        $this->insertRow('product', ['id' => self::PRODUCT, 'company_id' => self::COMPANY, 'product_name' => 'Produk A', 'created_by' => self::USER]);
        $this->insertRow('currency', ['id' => 'cur-idr', 'currency_name' => 'IDR', 'currency_code' => 'IDR', 'currency_symbol' => 'Rp', 'created_by' => self::USER]);
        $this->insertRow('currency', ['id' => 'cur-usd', 'currency_name' => 'US DOLLAR', 'currency_code' => 'USD', 'currency_symbol' => '$', 'created_by' => self::USER]);
        foreach (['DRAFT' => 'Draft', 'APPROVED' => 'Approved', 'VOIDED' => 'Voided'] as $code => $name) {
            $this->insertRow('sales_status', ['id' => "ss-$code", 'status_name' => $name, 'status_code' => $code, 'created_by' => self::USER]);
            $this->insertRow('purchase_status', ['id' => "ps-$code", 'status_name' => $name, 'status_code' => $code, 'created_by' => self::USER]);
        }
        $this->seedAccount('kas-usd', '101-002-000', 'Bank USD', 'asset');
        $this->seedAccount('piutang', '103-001-000', 'Piutang usaha', 'asset', 'is_default_receivable');
        $this->seedAccount('hutang', '201-001-000', 'Hutang usaha', 'liability', 'is_default_payable');
        $this->seedAccount('modal', '301-001-000', 'Modal', 'equity');
        $this->seedAccount('penjualan', '401-001-000', 'Penjualan', 'revenue', 'is_default_sales_revenue');
        $this->seedAccount('hpp', '501-001-000', 'HPP', 'expense', 'is_default_purchase_expense', ['report_group' => 'hpp']);
        $this->seedAccount('selisih-kurs', '701-001-000', 'Selisih kurs', 'revenue', 'is_default_exchange_difference');
    }

    public function testInventoryAdjustmentTurnsPurchasesIntoCostOfGoodsSold(): void {
        $conn = self::$db;
        $this->seedStockStory('cur-idr', null);

        // Oktober: belum ada faktur, jadi HPP hanya dari penyesuaian = barang keluar 4 x 1.000.
        $oct = postInventoryAdjustmentsThrough($conn, self::COMPANY, '2026-10', self::USER);
        $this->assertCount(1, $oct['posted']);
        $this->assertBalance('6000.00', 'inventory', '2026-10-31');
        $this->assertBalance('10000.00', 'grni', '2026-10-31');
        $this->assertBalance('4000.00', 'hpp', '2026-10-31');

        // November: faktur didebit penuh ke HPP, lalu penyesuaian mengembalikan HPP ke barang yang benar-benar keluar.
        $this->postPurchaseInvoice('10000.00');
        $this->assertBalance('14000.00', 'hpp', '2026-11-30');
        postInventoryAdjustmentsThrough($conn, self::COMPANY, '2026-11', self::USER);
        $this->assertBalance('6000.00', 'inventory', '2026-11-30');
        $this->assertBalance('0.00', 'grni', '2026-11-30');
        $this->assertBalance('4000.00', 'hpp', '2026-11-30');
        $this->assertEveryJournalBalances();

        // Dijalankan ulang: tidak ada selisih, tidak ada jurnal baru.
        $before = $this->countJournals();
        $this->assertSame([], postInventoryAdjustmentsThrough($conn, self::COMPANY, '2026-11', self::USER)['posted']);
        $this->assertSame($before, $this->countJournals());

        // Laporan HPP per produk sama dengan HPP di Laba Rugi.
        $totals = grossProfitTotals(grossProfitByProduct($conn, self::COMPANY, '2026-10-01', '2026-11-30'));
        $this->assertMoney('4000.00', $totals['cogs'], 'HPP laporan');
        $this->assertMoney(ledgerCogsTotal($conn, self::COMPANY, '2026-10-01', '2026-11-30'), $totals['cogs'], 'HPP laporan = Laba Rugi');
        $this->assertFalse(cogsBasis($conn, self::COMPANY, '2026-11-30')['hpp_is_purchase_based']);
    }

    public function testClosedMonthIsSkippedAndCarriedForward(): void {
        $this->seedStockStory('cur-idr', null);
        $this->insertRow('accounting_period', ['id' => 'ap-1', 'company_id' => self::COMPANY, 'period' => '2026-10', 'status' => 'closed', 'created_by' => self::USER]);
        $res = postInventoryAdjustmentsThrough(self::$db, self::COMPANY, '2026-11', self::USER);
        $this->assertSame(['2026-10'], $res['closed_months']);
        $this->assertBalance('0.00', 'inventory', '2026-10-31');
        $this->assertBalance('6000.00', 'inventory', '2026-11-30');
    }

    public function testSwitchingToPerpetualOpensInventoryInRupiah(): void {
        // PO dolar diterima tanpa kurs: harga lot tersimpan 1.000 (USD). Kurs faktur PO-nya 16.000.
        $this->seedStockStory('cur-usd', null);
        $this->postPurchaseInvoice('160000000.00', '16000');
        $res = openPerpetualInventory(self::$db, self::COMPANY, self::USER);
        $this->assertSame(1, $res['converted_receipts']);
        $val = dbOne(self::$db, 'SELECT SUM(qty) AS qty, SUM(value) AS value FROM ' . APP_SCHEMA . '.warehouse_stock_valuation WHERE company_id = ?', [self::COMPANY]);
        $this->assertMoney('96000000.00', (string)$val['value'], 'Nilai stok 6 x 1.000 x 16.000');
        $this->assertBalance('96000000.00', 'inventory', date('Y-m-d'));
        $this->assertBalance('64000000.00', 'hpp', date('Y-m-d'));
        $this->assertEveryJournalBalances();
    }

    public function testReturnedGoodsGetTheCostOfTheShippedLot(): void {
        $this->seedStockStory('cur-idr', null);
        $this->assertSame('1000.0000', deliveredLotUnitCost(self::$db, self::COMPANY, 'sd-1', self::PRODUCT));
        $this->assertNull(deliveredLotUnitCost(self::$db, self::COMPANY, 'sd-lain', self::PRODUCT));
    }

    public function testForeignReceivableIsRevaluedEveryMonthAndReversed(): void {
        $conn = self::$db;
        $this->seedForeignInvoice();

        $this->assertSame('error', previewFxRevaluation($conn, self::COMPANY, '2026-10-31')['status'], 'Tanpa kurs penutupan');
        setClosingRate($conn, self::COMPANY, 'cur-usd', '2026-10-31', '16500', self::USER);
        $this->assertCount(1, postFxRevaluations($conn, self::COMPANY, '2026-10-31', self::USER)['posted']);
        $this->assertBalance('1650000.00', 'piutang', '2026-10-31');
        $this->assertBalance('50000.00', 'selisih-kurs', '2026-10-31');
        $this->assertBalance('1600000.00', 'piutang', '2026-11-01');

        // Bulan kedua: dulu gagal karena jurnal pembalik dan bulan berikutnya bentrok di uq_gj_source_active.
        setClosingRate($conn, self::COMPANY, 'cur-usd', '2026-11-30', '15800', self::USER);
        $this->assertCount(1, postFxRevaluations($conn, self::COMPANY, '2026-11-30', self::USER)['posted']);
        $this->assertBalance('1580000.00', 'piutang', '2026-11-30');
        $this->assertBalance('1600000.00', 'piutang', '2026-12-01');
        // Laporan Piutang & Hutang + selisih kurs yang masih berlaku = buku besar, di akhir bulan maupun setelah dibalik.
        foreach (['2026-10-31' => '50000.00', '2026-11-01' => '0.00', '2026-11-30' => '-20000.00', '2026-12-01' => '0.00'] as $date => $expected_fx) {
            $this->assertSame($expected_fx, arApFxRevaluation($conn, self::COMPANY, $date)['ar'], $date);
            $this->assertBalance(bcadd(arApAsOfTotals($conn, self::COMPANY, $date)['ar'], $expected_fx, 2), 'piutang', $date);
        }
        $this->assertSame('done', previewFxRevaluation($conn, self::COMPANY, '2026-11-30')['status']);
        $this->assertSame([], postFxRevaluations($conn, self::COMPANY, '2026-11-30', self::USER)['posted']);
        $this->assertEveryJournalBalances();

        $this->expectException(BusinessRuleException::class); // kurs yang sudah dipakai tidak bisa diganti
        setClosingRate($conn, self::COMPANY, 'cur-usd', '2026-11-30', '15900', self::USER);
    }

    public function testInvoiceVoidedLaterStillCountsAtMonthEnd(): void {
        $conn = self::$db;
        $this->seedForeignInvoice();
        // Void 10 November: baris tagihan dihapus lunak, faktur Voided, jurnal pembalik di hari void.
        dbExec($conn, 'UPDATE ' . APP_SCHEMA . ".sales_invoice SET status_id = 'ss-VOIDED', voided_at = '2026-11-10 09:00:00' WHERE id = 'si-usd'");
        dbExec($conn, 'UPDATE ' . APP_SCHEMA . ".finance_payment SET deleted_at = '2026-11-10 09:00:00' WHERE invoice_number = 'INV-USD'");
        $this->post('2026-11-10', 'sales_invoice_void', 'si-usd', [$this->line('piutang', '-1600000.00'), $this->line('penjualan', '1600000.00')]);

        setClosingRate($conn, self::COMPANY, 'cur-usd', '2026-10-31', '16500', self::USER);
        $this->assertCount(1, postFxRevaluations($conn, self::COMPANY, '2026-10-31', self::USER)['posted']);
        $this->assertBalance('1650000.00', 'piutang', '2026-10-31');
        $this->assertBalance('0.00', 'piutang', '2026-11-10');
        $this->assertSame('none', previewFxRevaluation($conn, self::COMPANY, '2026-11-30')['status']);
    }

    public function testForeignBankAccountIsRevaluedInConsecutiveMonths(): void {
        $conn = self::$db;
        $this->insertRow('bank_account', ['id' => 'ba-usd', 'company_id' => self::COMPANY, 'bank_number' => '123', 'bank_name' => 'Bank USD',
            'currency_id' => 'cur-usd', 'account_code_id' => 'acc-kas-usd', 'created_by' => self::USER]);
        $this->insertRow('finance_category', ['id' => 'fc-in', 'category_name' => 'Masuk', 'category_type' => 'debit', 'created_by' => self::USER]);
        $this->insertRow('finance_transaction', ['id' => 'ft-1', 'company_id' => self::COMPANY, 'bank_account_id' => 'ba-usd', 'transaction_date' => '2026-10-02',
            'amount' => '100.00', 'finance_category_id' => 'fc-in', 'transaction_status' => 'posted', 'created_by' => self::USER]);
        $this->post('2026-10-02', 'finance_transaction', 'ft-1', [$this->line('kas-usd', '1600000.00'), $this->line('modal', '-1600000.00')]);

        foreach (['2026-10-31' => ['16500', '1650000.00'], '2026-11-30' => ['15800', '1580000.00']] as $end => [$rate, $expected]) {
            setClosingRate($conn, self::COMPANY, 'cur-usd', $end, $rate, self::USER);
            $this->assertCount(1, postFxRevaluations($conn, self::COMPANY, $end, self::USER)['posted'], $end);
            $this->assertBalance($expected, 'kas-usd', $end);
        }
        $this->assertEveryJournalBalances();
    }

    public function testPeriodCannotCloseWhileSomethingIsUnfinished(): void {
        $conn = self::$db;
        $this->seedStockStory('cur-idr', null);
        $this->insertRow('sales_invoice', ['id' => 'si-draft', 'company_id' => self::COMPANY, 'invoice_display_number' => 'INV-D', 'customer_id' => 'c-1', 'sales_order_id' => 'so-1',
            'invoice_date' => '2026-10-15', 'ship_to_address' => '-', 'bill_to_address' => '-', 'status_id' => 'ss-DRAFT', 'created_by' => self::USER]);
        $status = fn(string $month) => array_column(buildMonthEndChecklist($conn, self::COMPANY, ['month' => $month])['checks'], 'status', 'key');

        $oct = $status('2026-10');
        $this->assertSame('fail', $oct['draft_sales_invoice']);
        $this->assertSame('fail', $oct['inventory_adjustment']);
        try {
            assertPeriodCanBeClosed($conn, self::COMPANY, '2026-10');
            $this->fail('Periode dengan faktur draft seharusnya ditolak');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Faktur penjualan', $e->getMessage());
        }

        dbExec($conn, 'DELETE FROM ' . APP_SCHEMA . ".sales_invoice WHERE id = 'si-draft'");
        postInventoryAdjustmentsThrough($conn, self::COMPANY, '2026-11', self::USER);
        assertPeriodCanBeClosed($conn, self::COMPANY, '2026-10');
        $this->assertSame('fail', $status('2026-11')['earlier_periods'], 'Oktober masih terbuka');
        $this->insertRow('accounting_period', ['id' => 'ap-1', 'company_id' => self::COMPANY, 'period' => '2026-10', 'status' => 'closed', 'created_by' => self::USER]);
        $this->assertSame('ok', $status('2026-11')['earlier_periods']);
    }

    // ── Data uji ────────────────────────────────────────────────────────────────────────

    private function seedStockStory(string $currency_id, ?string $receive_rate): void {
        $conn = self::$db;
        $this->insertRow('purchase_order', ['id' => 'po-1', 'company_id' => self::COMPANY, 'po_display_number' => 'PO-1', 'po_date' => '2026-10-01', 'currency_id' => $currency_id, 'created_by' => self::USER]);
        $this->insertRow('purchase_order_item', ['id' => 'poi-1', 'purchase_order_id' => 'po-1', 'product_id' => self::PRODUCT, 'product_name' => 'Produk A', 'quantity' => 10, 'packaging_size' => 1, 'unit_price' => 1000, 'created_by' => self::USER]);
        $this->insertRow('purchase_receive', ['id' => 'pr-1', 'company_id' => self::COMPANY, 'purchase_order_id' => 'po-1', 'supplier_id' => 's-1', 'receiving_date' => '2026-10-05',
            'ship_date' => '2026-10-05', 'ship_via_id' => 'sv-1', 'kurs' => $receive_rate, 'status_id' => 'ps-APPROVED', 'created_by' => self::USER]);
        $lot = createWarehouseLotRecord($conn, self::COMPANY, self::USER, self::PRODUCT, self::LOCATION, '2026-10-05', 'passed', 'purchase_receive', 'pr-1', 'LOT-1');
        setWarehouseLotUnitCost($conn, $lot, self::COMPANY, '1000');
        createWarehouseStockMovement($conn, self::COMPANY, self::USER, '2026-10-05', 'stock_in',
            [['warehouse_lot_id' => $lot, 'product_id' => self::PRODUCT, 'quantity' => '10']], 'purchase_receive', 'pr-1', 'Terima PO-1');
        $alloc = allocateWarehouseStockOutFifo($conn, self::COMPANY, [['product_id' => self::PRODUCT, 'quantity' => '4']], self::LOCATION);
        createWarehouseStockMovement($conn, self::COMPANY, self::USER, '2026-10-20', 'stock_out', $alloc['items'], 'sales_delivery', 'sd-1', 'Kirim SJ-1');
    }

    private function postPurchaseInvoice(string $amount_idr, ?string $rate = null): void {
        $this->insertRow('purchase_invoice', ['id' => 'pi-1', 'company_id' => self::COMPANY, 'invoice_display_number' => 'PI-1', 'purchase_order_id' => 'po-1', 'supplier_id' => 's-1',
            'invoice_date' => '2026-11-03', 'ship_date' => '2026-11-03', 'kurs' => $rate, 'status_id' => 'ps-APPROVED', 'created_by' => self::USER]);
        $this->insertRow('purchase_invoice_item', ['id' => 'pii-1', 'purchase_invoice_id' => 'pi-1', 'product_id' => self::PRODUCT, 'product_name' => 'Produk A', 'quantity' => 10,
            'packaging_size' => 1, 'unit_price' => 1000, 'created_by' => self::USER]);
        $this->post('2026-11-03', 'purchase_invoice', 'pi-1', [$this->line('hpp', $amount_idr), $this->line('hutang', bcmul($amount_idr, '-1', 2))]);
    }

    private function seedForeignInvoice(): void {
        $this->insertRow('sales_invoice', ['id' => 'si-usd', 'company_id' => self::COMPANY, 'invoice_display_number' => 'INV-USD', 'customer_id' => 'c-1', 'sales_order_id' => 'so-1',
            'invoice_date' => '2026-10-10', 'ship_to_address' => '-', 'bill_to_address' => '-', 'currency_id' => 'cur-usd', 'kurs' => 16000, 'status_id' => 'ss-APPROVED', 'created_by' => self::USER]);
        $this->insertRow('finance_payment', ['id' => 'fp-base', 'company_id' => self::COMPANY, 'customer_id' => 'c-1', 'invoice_number' => 'INV-USD', 'due_amount' => 100, 'paid_amount' => 0, 'created_by' => self::USER]);
        $this->post('2026-10-10', 'sales_invoice', 'si-usd', [$this->line('piutang', '1600000.00'), $this->line('penjualan', '-1600000.00')]);
    }

    // ── Pembantu ────────────────────────────────────────────────────────────────────────

    private function seedAccount(string $key, string $code, string $name, string $type, ?string $flag = null, array $extra = []): void {
        $this->insertRow('account_code', ['id' => "acc-$key", 'company_id' => self::COMPANY, 'account_code' => $code, 'account_code_name' => $name,
            'account_type' => $type, 'is_active' => 1, 'created_by' => self::USER] + ($flag ? [$flag => 1] : []) + $extra);
    }

    /** Baris jurnal dalam arah debit: positif = debit, negatif = kredit. */
    private function line(string $key, string $debit): array {
        return journalDebitLine(self::$db, self::COMPANY, "acc-$key", $debit);
    }

    private function post(string $date, string $source, string $source_id, array $lines): void {
        postGeneralJournalEntry(self::$db, self::COMPANY, $date, "$source $source_id", $source, $source_id, $lines, self::USER);
    }

    private function assertBalance(string $expected, string $key, string $as_of): void {
        $id = in_array($key, ['inventory', 'grni'], true) ? (findAccountByRole(self::$db, self::COMPANY, $key)['id'] ?? '') : "acc-$key";
        $this->assertMoney($expected, postedAccountBalance(self::$db, self::COMPANY, (string)$id, $as_of), "Saldo $key per $as_of");
    }

    private function assertMoney(string $expected, string $actual, string $label): void {
        $this->assertSame(0, bccomp($actual, $expected, 2), "$label: harus $expected, dapat $actual");
    }

    private function assertEveryJournalBalances(): void {
        $this->assertSame([], dbAll(self::$db, "SELECT d.general_journal_id, SUM(CASE WHEN a.account_type IN ('asset','expense') THEN d.amount ELSE -d.amount END) AS net
            FROM " . APP_SCHEMA . '.general_journal_detail d JOIN ' . APP_SCHEMA . '.account_code a ON a.id = d.account_code_id
            GROUP BY d.general_journal_id HAVING net <> 0'));
    }

    private function countJournals(): int {
        return (int)dbOne(self::$db, 'SELECT COUNT(*) AS n FROM ' . APP_SCHEMA . '.general_journal WHERE company_id = ?', [self::COMPANY])['n'];
    }

    private function insertRow(string $table, array $row): void {
        dbExec(self::$db, 'INSERT INTO ' . APP_SCHEMA . ".$table (" . implode(', ', array_keys($row)) . ') VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }
}
