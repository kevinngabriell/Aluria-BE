<?php

/**
 * Scenario 10 (BE-CORE-24): tenant isolation for stored files. A company can only read or delete
 * object keys under its own "{company_id}/" prefix. Pure rule, no DB.
 */
class FileKeyTest extends PHPUnit\Framework\TestCase {

    public function testOwnCompanyKeyIsAccepted(): void {
        $this->assertTrue(validOwnedKey('comp-1/general/3f2a.pdf', 'comp-1'));
    }

    public function testAnotherCompanyKeyIsRejected(): void {
        $this->assertFalse(validOwnedKey('comp-2/general/3f2a.pdf', 'comp-1'));
    }

    public function testPrefixLookalikeCompanyIsRejected(): void {
        // "comp-10/..." starts with "comp-1" but belongs to a different company.
        $this->assertFalse(validOwnedKey('comp-10/general/3f2a.pdf', 'comp-1'));
    }

    public function testPathTraversalOutOfTheCompanyFolderIsRejected(): void {
        $this->assertFalse(validOwnedKey('comp-1/../comp-2/general/3f2a.pdf', 'comp-1'));
    }

    public function testCompanyIdWithoutTheSlashIsRejected(): void {
        $this->assertFalse(validOwnedKey('comp-1', 'comp-1'));
    }

    public function testOverlongKeyIsRejected(): void {
        // Same 512-byte limit the document-watermark endpoint used before it shared this rule (R2-BE-119).
        $this->assertTrue(validOwnedKey('comp-1/' . str_repeat('a', 500) . '.pdf', 'comp-1'));
        $this->assertFalse(validOwnedKey('comp-1/' . str_repeat('a', 520) . '.pdf', 'comp-1'));
    }

    public function testEmptyKeyOrCompanyIsRejected(): void {
        $this->assertFalse(validOwnedKey('', 'comp-1'));
        $this->assertFalse(validOwnedKey('/general/3f2a.pdf', ''));
    }
}
