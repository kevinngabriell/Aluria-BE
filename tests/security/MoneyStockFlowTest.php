<?php
require_once dirname(__DIR__, 2) . '/v2/helpers/landed_cost.php';

/**
 * R2-BE-83: alur uang dan stok dari pembelian sampai penjualan, di MySQL sungguhan (schema aluria_test).
 *
 * Urutan sama dengan endpoint purchase-receive, purchase-invoice, sales-delivery, sales-invoice dan
 * finance (penerimaan), tetapi dipanggil lewat helper yang sama, tanpa HTTP dan tanpa login:
 *   0. saldo awal kas 10.000 dari modal
 *   1. penerimaan 10 x 1.000 (FIFO): stok masuk, Dr Persediaan / Cr GRNI 10.000
 *   2. faktur pembelian 10.000: Dr GRNI / Cr Hutang usaha
 *   3. pelunasan 10.000: Dr Hutang / Cr Kas
 *   4. surat jalan 4: stok keluar FIFO 4.000, Dr HPP / Cr Persediaan
 *   5. faktur penjualan 4 x 1.500 = 6.000: Dr Piutang / Cr Penjualan
 *   6. penerimaan 6.000 dari pelanggan: Dr Kas / Cr Piutang
 *
 * Yang diperiksa:
 *   - setiap jurnal seimbang (dihitung ulang dengan SQL, tidak lewat postGeneralJournalEntry)
 *   - persamaan akuntansi: aset = kewajiban + modal + laba (pendapatan - beban)
 *   - saldo Persediaan di buku besar sama dengan nilai stok (warehouse_stock_valuation)
 *   - saldo lot dan qty stok sama dengan sisa setelah keluar
 *   - AP dan AR sesuai di tiap tahap, dan nol setelah pelunasan
 *
 * Belum tercakup: retur pembelian dan penjualan, void, pembayaran lewat finance-payment (hanya
 * jurnal pelunasannya), laporan, dan kurs valas. Lihat v2/tests/doc_flow_db_test.php untuk cek skema.
 */
final class MoneyStockFlowTest extends DbTestCase {
    private const COMPANY  = 'co-saldo';
    private const USER     = 'uji-saldo';
    private const DATE     = '2026-12-10';
    private const PRODUCT  = 'prod-a';
    private const LOCATION = 'loc-gudang';

    /** @var array<string, string> peran akun yang dibuat di setUp => account_code.id */
    private array $acc = [];

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany(self::COMPANY, 'active', ['company_code' => 'SLD', 'company_name' => 'PT Uji Saldo']);
        // Metode FIFO: persediaan dan HPP dijurnal (model persediaan aktif).
        $this->insertRow('sales_company_setting', ['company_id' => self::COMPANY, 'landed_cost_method' => 'fifo', 'created_by' => self::USER]);
        $this->insertRow('warehouse_location', ['id' => self::LOCATION, 'company_id' => self::COMPANY, 'location_name' => 'Gudang Utama', 'created_by' => self::USER]);
        $this->insertRow('product', ['id' => self::PRODUCT, 'company_id' => self::COMPANY, 'product_name' => 'Produk A', 'created_by' => self::USER]);

        $this->seedAccount('kas', '101-001-000', 'Kas', 'asset');
        $this->seedAccount('piutang', '103-001-000', 'Piutang usaha', 'asset', 'is_default_receivable');
        $this->seedAccount('hutang', '201-001-000', 'Hutang usaha', 'liability', 'is_default_payable');
        $this->seedAccount('modal', '301-001-000', 'Modal', 'equity');
        $this->seedAccount('penjualan', '401-001-000', 'Penjualan', 'revenue', 'is_default_sales_revenue');
    }

    public function testPurchaseToSaleKeepsLedgerStockAndSubledgersInStep(): void {
        $conn = self::$db;

        // 0. Saldo awal kas.
        $this->post('Saldo awal kas', 'opening_balance', 'opening-1', [
            $this->dr('kas', '10000.00'), $this->cr('modal', '10000.00'),
        ]);

        // 1. Penerimaan 10 x 1.000. Urutan sama dengan purchase-receive: lot dibuat, harga lot diisi dari harga PO,
        //    stok masuk dicatat, lalu jurnal penerimaan (nilai = qty x harga).
        $receive_id = 'pr-1';
        $lot_id = createWarehouseLotRecord($conn, self::COMPANY, self::USER, self::PRODUCT, self::LOCATION,
            self::DATE, 'passed', 'purchase_receive', $receive_id, 'LOT-1');
        setWarehouseLotUnitCost($conn, $lot_id, self::COMPANY, '1000');
        createWarehouseStockMovement($conn, self::COMPANY, self::USER, self::DATE, 'stock_in',
            [['warehouse_lot_id' => $lot_id, 'product_id' => self::PRODUCT, 'quantity' => '10']],
            'purchase_receive', $receive_id, 'Purchase Receive PO-1');
        postGoodsReceiptJournal($conn, self::COMPANY, $receive_id, self::DATE, 'PO-1', '10000.00', self::USER);

        $this->assertMoney('10000.00', $this->balanceOfRole('inventory'), 'Persediaan setelah penerimaan');
        $this->assertMoney('10000.00', $this->balanceOfRole('grni'), 'GRNI setelah penerimaan');

        // 2. Faktur pembelian: GRNI berpindah ke hutang usaha.
        $grni = $this->accountIdOf('grni');
        $this->post('Pengakuan hutang - PI-1', 'purchase_invoice', 'pi-1', [
            journalDebitLine($conn, self::COMPANY, $grni, '10000.00'),
            $this->cr('hutang', '10000.00'),
        ]);
        $this->assertMoney('0.00', $this->balanceOfRole('grni'), 'GRNI setelah faktur');
        $this->assertMoney('10000.00', $this->balanceOfRole('hutang'), 'AP setelah faktur pembelian');

        // 3. Pelunasan hutang.
        $this->post('Pelunasan PI-1', 'finance_payment', 'fp-1', [
            $this->dr('hutang', '10000.00'), $this->cr('kas', '10000.00'),
        ]);
        $this->assertMoney('0.00', $this->balanceOfRole('hutang'), 'AP setelah pelunasan');
        $this->assertMoney('0.00', $this->balanceOfRole('kas'), 'Kas setelah bayar supplier');

        // 4. Surat jalan 4. Stok keluar FIFO, lalu HPP dijurnal dari biaya yang benar-benar keluar (sales-delivery).
        $sd_id = 'sd-1';
        $alloc = allocateWarehouseStockOutFifo($conn, self::COMPANY, [['product_id' => self::PRODUCT, 'quantity' => '4']], self::LOCATION);
        $this->assertSame('0.000', $alloc['shortfalls'][0], 'Stok harus cukup untuk surat jalan');
        $stock_out_tx = createWarehouseStockMovement($conn, self::COMPANY, self::USER, self::DATE, 'stock_out',
            $alloc['items'], 'sales_delivery', $sd_id, 'Sales Delivery SJ-1');
        $outflow = warehouseOutflowCostByProduct($conn, (string)$stock_out_tx);
        $this->assertNotNull($outflow['total']['fifo'], 'Biaya FIFO keluar harus diketahui');
        postInventoryMovementJournal($conn, self::COMPANY, self::DATE, 'HPP - Sales Delivery SJ-1',
            'sales_delivery', $sd_id, roundMoneyHalfUp($outflow['total']['fifo'], MONEY_SCALE), 'cogs', 'inventory', self::USER);

        $this->assertMoney('6000.00', $this->balanceOfRole('inventory'), 'Persediaan setelah surat jalan');
        $this->assertMoney('4000.00', $this->balanceOfRole('cogs'), 'HPP setelah surat jalan');

        // 5. Faktur penjualan 4 x 1.500.
        $this->post('Pengakuan piutang - SI-1', 'sales_invoice', 'si-1', [
            $this->dr('piutang', '6000.00'), $this->cr('penjualan', '6000.00'),
        ]);
        $this->assertMoney('6000.00', $this->balanceOfRole('piutang'), 'AR setelah faktur penjualan');

        // 6. Pelanggan membayar.
        $this->post('Penerimaan piutang SI-1', 'finance_transaction', 'ft-1', [
            $this->dr('kas', '6000.00'), $this->cr('piutang', '6000.00'),
        ]);
        $this->assertMoney('0.00', $this->balanceOfRole('piutang'), 'AR setelah pelunasan');
        $this->assertMoney('6000.00', $this->balanceOfRole('kas'), 'Kas akhir');

        // Pemeriksaan menyeluruh.
        $this->assertEveryJournalBalances();
        $this->assertAccountingEquation();
        $this->assertStockMatchesLedger(6);
        $this->assertSame(7, $this->countJournals(), 'Jumlah jurnal: saldo awal, penerimaan, AP, bayar, HPP, AR, terima');
        $this->assertSame(2, (int)dbOne($conn, 'SELECT COUNT(*) AS n FROM ' . APP_SCHEMA . '.warehouse_transaction
            WHERE company_id = ?', [self::COMPANY])['n'], 'Stok masuk dan keluar masing-masing satu transaksi');
    }

    // ── Pemeriksaan ──────────────────────────────────────────────────────────────────────

    /** Setiap jurnal: sisi debit = sisi kredit (aset dan beban normalnya debit). Dihitung ulang dengan SQL. */
    private function assertEveryJournalBalances(): void {
        $rows = dbAll(self::$db, 'SELECT d.general_journal_id, SUM(CASE WHEN a.account_type IN (\'asset\',\'expense\')
                THEN d.amount ELSE -d.amount END) AS net
            FROM ' . APP_SCHEMA . '.general_journal_detail d
            JOIN ' . APP_SCHEMA . '.general_journal j ON j.id = d.general_journal_id
            JOIN ' . APP_SCHEMA . '.account_code a ON a.id = d.account_code_id
            WHERE j.company_id = ?
            GROUP BY d.general_journal_id
            HAVING net <> 0', [self::COMPANY]);
        $this->assertSame([], $rows, 'Jurnal yang tidak seimbang: ' . json_encode($rows));
    }

    /** Aset = kewajiban + modal + (pendapatan - beban), dengan saldo per tipe akun dari buku besar. */
    private function assertAccountingEquation(): void {
        $sums = [];
        foreach (dbAll(self::$db, 'SELECT a.account_type, SUM(d.amount) AS total
            FROM ' . APP_SCHEMA . '.general_journal_detail d
            JOIN ' . APP_SCHEMA . '.general_journal j ON j.id = d.general_journal_id
            JOIN ' . APP_SCHEMA . '.account_code a ON a.id = d.account_code_id
            WHERE j.company_id = ?
            GROUP BY a.account_type', [self::COMPANY]) as $row) {
            $sums[$row['account_type']] = $row['total'];
        }
        $get = fn(string $type) => $sums[$type] ?? '0';

        $left  = bcadd($get('asset'), '0', 2);
        $right = bcsub(bcadd(bcadd($get('liability'), $get('equity'), 2), $get('revenue'), 2), $get('expense'), 2);
        $this->assertSame(0, bccomp($left, $right, 2), "Persamaan akuntansi tidak seimbang: aset $left, kewajiban+modal+laba $right");
        $this->assertMoney('12000.00', $left, 'Total aset');
    }

    /** Saldo Persediaan sama dengan nilai stok; qty dan saldo lot sama dengan sisa setelah keluar. */
    private function assertStockMatchesLedger(int $expected_qty): void {
        $val = dbOne(self::$db, 'SELECT COALESCE(SUM(qty), 0) AS qty, COALESCE(SUM(value), 0) AS value
            FROM ' . APP_SCHEMA . '.warehouse_stock_valuation WHERE company_id = ? AND product_id = ?',
            [self::COMPANY, self::PRODUCT]);
        $this->assertSame(0, bccomp((string)$val['qty'], (string)$expected_qty, 3), 'Qty stok: ' . $val['qty']);
        $this->assertMoney($this->balanceOfRole('inventory'), (string)$val['value'], 'Nilai stok harus sama dengan Persediaan di buku besar');

        $lot = dbOne(self::$db, 'SELECT SUM(end_balance) AS qty FROM ' . APP_SCHEMA . '.warehouse_lot
            WHERE company_id = ? AND product_id = ? AND deleted_at IS NULL', [self::COMPANY, self::PRODUCT]);
        $this->assertSame(0, bccomp((string)$lot['qty'], (string)$expected_qty, 3), 'Saldo lot: ' . $lot['qty']);
    }

    private function countJournals(): int {
        return (int)dbOne(self::$db, 'SELECT COUNT(*) AS n FROM ' . APP_SCHEMA . '.general_journal WHERE company_id = ?', [self::COMPANY])['n'];
    }

    // ── Pembantu ────────────────────────────────────────────────────────────────────────

    private function seedAccount(string $role, string $code, string $name, string $type, ?string $flag = null): void {
        $id = 'acc-' . $role;
        $row = ['id' => $id, 'company_id' => self::COMPANY, 'account_code' => $code, 'account_code_name' => $name,
                'account_type' => $type, 'is_active' => 1, 'created_by' => self::USER];
        if ($flag !== null) {
            $row[$flag] = 1;
        }
        $this->insertRow('account_code', $row);
        $this->acc[$role] = $id;
    }

    private function accountIdOf(string $role): string {
        if (isset($this->acc[$role])) {
            return $this->acc[$role];
        }
        // Akun yang dibuat otomatis oleh helper (persediaan, GRNI, HPP) dicari lewat perannya.
        $found = findAccountByRole(self::$db, self::COMPANY, $role);
        $this->assertNotNull($found, "Akun peran $role belum dibuat");
        return (string)$found['id'];
    }

    private function dr(string $role, string $amount): array {
        return journalDebitLine(self::$db, self::COMPANY, $this->accountIdOf($role), $amount);
    }

    private function cr(string $role, string $amount): array {
        return journalDebitLine(self::$db, self::COMPANY, $this->accountIdOf($role), bcmul($amount, '-1', MONEY_SCALE));
    }

    private function post(string $memo, string $source, string $source_id, array $lines): string {
        return postGeneralJournalEntry(self::$db, self::COMPANY, self::DATE, $memo, $source, $source_id, $lines, self::USER);
    }

    /** Saldo satu akun dalam arah normalnya: aset dan beban positif bila debit, kewajiban dan pendapatan positif bila kredit. */
    private function balanceOfRole(string $role): string {
        $row = dbOne(self::$db, 'SELECT COALESCE(SUM(d.amount), 0) AS total
            FROM ' . APP_SCHEMA . '.general_journal_detail d
            JOIN ' . APP_SCHEMA . '.general_journal j ON j.id = d.general_journal_id
            WHERE j.company_id = ? AND d.account_code_id = ?', [self::COMPANY, $this->accountIdOf($role)]);
        return bcadd((string)$row['total'], '0', 2);
    }

    private function assertMoney(string $expected, string $actual, string $label): void {
        $this->assertSame(0, bccomp($actual, $expected, 2), "$label: harus $expected, dapat $actual");
    }

    private function insertRow(string $table, array $row): void {
        $cols         = array_keys($row);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        dbExec(self::$db, 'INSERT INTO ' . APP_SCHEMA . ".$table (" . implode(', ', $cols) . ") VALUES ($placeholders)",
            array_values($row));
    }
}
