<?php

/**
 * R2-BE-76: aturan void penerimaan barang / Surat Jalan dan tutup PO/SO (helpers/document_void.php).
 *
 * Yang diuji: pengecekan dokumen turunan sebelum tutup (assertNoPendingChildren), larangan void turunan
 * dari induk yang sudah Closed (assertParentNotClosed), dan penandaan Voided (markDocumentVoided).
 *
 * Belum diuji di sini: pembalikan stok dan jurnal (voidDocumentWarehouseStock, reverseJournalForDocument).
 * Keduanya memakai createWarehouseStockMovement dan postGeneralJournalEntry yang butuh data
 * persediaan dan periode akuntansi lengkap. Lihat catatan di CODE_REVIEW.
 */
class DocumentVoidTest extends DbTestCase {

    private const COMPANY = 'comp-void';
    private const PO      = 'po-void-1';
    private const PR      = 'pr-void-1';

    protected function setUp(): void {
        parent::setUp();
        require_once __DIR__ . '/../../v2/helpers/document_void.php';

        // Fixture schema dibangun dari dev. Kolom void dari migrasi 2026-12-25_void_delivery_receive_close_order.sql
        // ditambahkan di sini bila belum ada, sama seperti migrasi itu (idempoten).
        foreach (['sales_delivery', 'purchase_receive'] as $table) {
            $has = self::$db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'aluria_test'
                AND TABLE_NAME = '$table' AND COLUMN_NAME = 'voided_at'")->num_rows;
            if (!$has) {
                self::$db->query("ALTER TABLE aluria_test.$table
                    ADD COLUMN voided_at DATETIME NULL DEFAULT NULL,
                    ADD COLUMN voided_by VARCHAR(255) NULL DEFAULT NULL,
                    ADD COLUMN void_reason VARCHAR(500) NULL DEFAULT NULL");
            }
        }

        $this->seedCompany(self::COMPANY);
        foreach (['DRAFT', 'APPROVED', 'REJECTED', 'VOIDED', 'CLOSED'] as $code) {
            $this->exec(
                "INSERT INTO aluria_test.purchase_status (id, status_name, status_code, created_by) VALUES (?, ?, ?, 'test')",
                ["ps-$code", $code, $code]
            );
            $this->exec(
                "INSERT INTO aluria_test.sales_status (id, status_name, status_code, created_by) VALUES (?, ?, ?, 'test')",
                ["ss-$code", $code, $code]
            );
        }
        $this->exec(
            "INSERT INTO aluria_test.purchase_order (id, company_id, po_display_number, po_date, created_by, status_id)
             VALUES (?, ?, 'PO-1', '2026-12-01', 'test', 'ps-APPROVED')",
            [self::PO, self::COMPANY]
        );
    }

    private function exec(string $sql, array $params): void {
        $stmt = self::$db->prepare($sql);
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $stmt->close();
    }

    private function seedReceive(string $id, string $status_id): void {
        $this->exec(
            "INSERT INTO aluria_test.purchase_receive (id, company_id, purchase_order_id, supplier_id, receiving_date,
                ship_date, ship_via_id, created_by, status_id)
             VALUES (?, ?, ?, 'sup-1', '2026-12-02', '2026-12-02', 'via-1', 'test', ?)",
            [$id, self::COMPANY, self::PO, $status_id]
        );
    }

    public function testPendingReceiveBlocksClosingPurchaseOrder(): void {
        $this->seedReceive(self::PR, 'ps-DRAFT');
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionCode(409);
        assertNoPendingChildren(self::$db, self::COMPANY, self::PO, ['purchase_receive'], 'Purchase order');
    }

    public function testReceiveWithoutStatusCodeAlsoBlocksClosing(): void {
        // Status tanpa kode (mis. 'Pending Approval') dihitung belum final.
        self::$db->query("INSERT INTO aluria_test.purchase_status (id, status_name, status_code, created_by)
                          VALUES ('ps-pending', 'Pending Approval', NULL, 'test')");
        $this->seedReceive(self::PR, 'ps-pending');
        $this->expectException(BusinessRuleException::class);
        assertNoPendingChildren(self::$db, self::COMPANY, self::PO, ['purchase_receive'], 'Purchase order');
    }

    public function testApprovedVoidedAndRejectedReceivesDoNotBlockClosing(): void {
        $this->seedReceive('pr-a', 'ps-APPROVED');
        $this->seedReceive('pr-v', 'ps-VOIDED');
        $this->seedReceive('pr-r', 'ps-REJECTED');
        assertNoPendingChildren(self::$db, self::COMPANY, self::PO, ['purchase_receive'], 'Purchase order');
        $this->addToAssertionCount(1);
    }

    public function testVoidedReceiveOfClosedPurchaseOrderIsRefused(): void {
        $this->exec("UPDATE aluria_test.purchase_order SET status_id = 'ps-CLOSED' WHERE id = ?", [self::PO]);
        $this->seedReceive(self::PR, 'ps-APPROVED');
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionCode(409);
        assertParentNotClosed(self::$db, self::COMPANY, 'purchase_receive', self::PO);
    }

    public function testVoidAllowedWhileParentIsApproved(): void {
        $this->seedReceive(self::PR, 'ps-APPROVED');
        assertParentNotClosed(self::$db, self::COMPANY, 'purchase_receive', self::PO);
        $this->addToAssertionCount(1);
    }

    public function testMarkDocumentVoidedRecordsStatusAndReason(): void {
        $this->seedReceive(self::PR, 'ps-APPROVED');
        markDocumentVoided(self::$db, 'purchase_receive', self::PR, self::COMPANY, 'ps-VOIDED', 'tester', 'salah qty');

        $row = self::$db->query("SELECT status_id, voided_by, void_reason, voided_at FROM aluria_test.purchase_receive WHERE id = '" . self::PR . "'")->fetch_assoc();
        $this->assertSame('ps-VOIDED', $row['status_id']);
        $this->assertSame('tester', $row['voided_by']);
        $this->assertSame('salah qty', $row['void_reason']);
        $this->assertNotEmpty($row['voided_at']);
    }
}
