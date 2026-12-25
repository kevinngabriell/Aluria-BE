<?php
require_once dirname(__DIR__, 2) . '/v2/helpers/document_links.php';

/**
 * R2-BE-77: qty bersih retur pada validasi Surat Jalan, dan qty terkirim/difakturkan per baris SO.
 * Data dibuat di aluria_test (fixture), tidak pernah di schema aplikasi.
 */
final class SalesDocumentQtyTest extends DbTestCase {
    private const COMPANY  = 'co-1';
    private const CUSTOMER = 'cust-1';
    private const SO       = 'so-1';
    private const INVOICE  = 'inv-1';

    protected function setUp(): void {
        parent::setUp();
        // Data uji tidak lengkap untuk semua FK tabel dokumen; yang diuji hanya kolom yang dibaca query.
        self::$db->query('SET FOREIGN_KEY_CHECKS=0');

        $this->insert('sales_status', ['id' => 'st-draft', 'status_code' => 'DRAFT', 'status_name' => 'Draft', 'created_by' => 't']);
        $this->insert('sales_status', ['id' => 'st-approved', 'status_code' => 'APPROVED', 'status_name' => 'Approved', 'created_by' => 't']);

        // SO 10 Produk A
        $this->insert('sales_order', ['id' => self::SO, 'company_id' => self::COMPANY, 'so_display_number' => 'SO-1',
            'so_date' => '2026-12-01', 'ppn_type_id' => 'ppn-1', 'customer_id' => self::CUSTOMER, 'send_date' => '2026-12-05',
            'status_id' => 'st-approved', 'created_by' => 't', 'created_at' => '2026-12-01 08:00:00']);
        $this->insert('sales_order_item', ['id' => 'soi-1', 'sales_order_id' => self::SO, 'product_name' => 'Produk A',
            'quantity' => '10', 'uom_id' => 'uom-1', 'currency_id' => 'cur-1', 'unit_price' => '100', 'kurs' => '1',
            'created_by' => 't', 'created_at' => '2026-12-01 08:00:00']);

        // Faktur 10 Produk A (aktif)
        $this->insert('sales_invoice', ['id' => self::INVOICE, 'company_id' => self::COMPANY, 'invoice_display_number' => 'INV-1',
            'customer_id' => self::CUSTOMER, 'sales_order_id' => self::SO, 'invoice_date' => '2026-12-02',
            'ship_to_address' => 'x', 'bill_to_address' => 'x', 'status_id' => 'st-approved', 'created_by' => 't']);
        $this->insert('sales_invoice_item', ['id' => 'ii-1', 'sales_invoice_id' => self::INVOICE, 'product_name' => 'Produk A',
            'quantity' => '10', 'unit_price' => '100', 'created_by' => 't']);

        // Surat Jalan Approved 10 Produk A
        $this->insertDelivery('sd-1', 'DO-1', 'st-approved', 'sdi-1', '10');
    }

    public function testApprovedReturnFreesQuantityForReplacementDelivery(): void {
        // Retur 3 Produk A yang sudah disetujui: barang kembali ke gudang.
        $this->insertReturn('sr-1', 'st-approved', 'sri-1', '3');
        // Barang pengganti 3 sebagai Surat Jalan Draft. Tanpa retur: 10 + 3 = 13 melebihi SO 10.
        $this->insertDelivery('sd-2', 'DO-2', 'st-draft', 'sdi-2', '3');

        assertChildWithinParent(self::$db, self::COMPANY, documentLinkConfig('sales_delivery'), self::SO);
        $this->addToAssertionCount(1);
    }

    public function testDraftReturnDoesNotFreeQuantity(): void {
        $this->insertReturn('sr-1', 'st-draft', 'sri-1', '3');
        $this->insertDelivery('sd-2', 'DO-2', 'st-draft', 'sdi-2', '3');

        $this->expectException(BusinessRuleException::class);
        assertChildWithinParent(self::$db, self::COMPANY, documentLinkConfig('sales_delivery'), self::SO);
    }

    public function testReplacementBeyondSoStillRejectedAfterReturn(): void {
        $this->insertReturn('sr-1', 'st-approved', 'sri-1', '3');
        // Bersih: 10 - 3 + 4 = 11, melebihi SO 10.
        $this->insertDelivery('sd-2', 'DO-2', 'st-draft', 'sdi-2', '4');

        try {
            assertChildWithinParent(self::$db, self::COMPANY, documentLinkConfig('sales_delivery'), self::SO);
            $this->fail('Qty bersih 11 seharusnya ditolak untuk SO 10');
        } catch (BusinessRuleException $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertStringContainsString('bersih retur', $e->getMessage());
        }
    }

    public function testReturnedTotalsOnlyCountApprovedReturns(): void {
        $this->insertReturn('sr-1', 'st-approved', 'sri-1', '3');
        $this->insertReturn('sr-2', 'st-draft', 'sri-2', '2');

        $totals = salesReturnedTotalsForOrder(self::$db, self::COMPANY, self::SO);
        $this->assertCount(1, $totals);
        $this->assertSame('3.000', (string)array_values($totals)[0]['qty']);
    }

    public function testLineQuantitiesShareDeliveredAndInvoicedQtyAcrossLines(): void {
        $this->insertReturn('sr-1', 'st-approved', 'sri-1', '3');
        // Baris kedua SO untuk produk yang sama. Kuota terkirim dan terfaktur sudah habis di baris pertama.
        $this->insert('sales_order_item', ['id' => 'soi-2', 'sales_order_id' => self::SO, 'product_name' => 'produk a',
            'quantity' => '4', 'uom_id' => 'uom-1', 'currency_id' => 'cur-1', 'unit_price' => '100', 'kurs' => '1',
            'created_by' => 't', 'created_at' => '2026-12-01 08:05:00']);

        $lines = self::$db->query("SELECT soi.id, soi.quantity, " . documentLineKeySql(self::$db, self::COMPANY, 'soi') . " AS line_key
            FROM " . TEST_APP_SCHEMA . ".sales_order_item soi WHERE soi.sales_order_id = '" . self::SO . "' AND soi.deleted_at IS NULL
            ORDER BY soi.created_at ASC")->fetch_all(MYSQLI_ASSOC);
        $qty = salesOrderLineQuantities(self::$db, self::COMPANY, self::SO, $lines);

        // Terkirim bersih = 10 - 3 = 7. Terfaktur = 10. Dibagi berurutan ke baris pertama.
        $this->assertSame(['delivered_quantity' => '7.000', 'invoiced_quantity' => '10.000'], $qty['soi-1']);
        $this->assertSame(['delivered_quantity' => '0.000', 'invoiced_quantity' => '0.000'], $qty['soi-2']);
    }

    private function insertDelivery(string $id, string $number, string $status, string $item_id, string $qty): void {
        $this->insert('sales_delivery', ['id' => $id, 'company_id' => self::COMPANY, 'do_display_number' => $number,
            'customer_id' => self::CUSTOMER, 'sales_order_id' => self::SO, 'delivery_date' => '2026-12-03',
            'bill_to_address' => 'x', 'ship_to_address' => 'x', 'status_id' => $status, 'created_by' => 't']);
        $this->insert('sales_delivery_item', ['id' => $item_id, 'sales_delivery_id' => $id, 'product_name' => 'Produk A',
            'quantity' => $qty, 'created_by' => 't']);
    }

    private function insertReturn(string $id, string $status, string $item_id, string $qty): void {
        $this->insert('sales_return', ['id' => $id, 'company_id' => self::COMPANY, 'return_display_number' => 'RJ-' . $id,
            'sales_invoice_id' => self::INVOICE, 'customer_id' => self::CUSTOMER, 'return_date' => '2026-12-04',
            'refund_method' => 'credit_note', 'location_id' => 'loc-1', 'status_id' => $status]);
        $this->insert('sales_return_item', ['id' => $item_id, 'sales_return_id' => $id, 'invoice_item_id' => 'ii-1',
            'product_name' => 'Produk A', 'quantity' => $qty, 'unit_price' => '100', 'amount' => '0']);
    }

    private function insert(string $table, array $row): void {
        $cols = implode(',', array_keys($row));
        $vals = implode(',', array_map(
            fn($v) => $v === null ? 'NULL' : "'" . self::$db->real_escape_string((string)$v) . "'",
            array_values($row)
        ));
        if (!self::$db->query("INSERT INTO " . TEST_APP_SCHEMA . ".$table ($cols) VALUES ($vals)")) {
            throw new RuntimeException("insert $table: " . self::$db->error);
        }
    }
}
