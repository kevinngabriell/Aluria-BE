<?php

/**
 * Scenarios 6 and 7 (BE-CORE-24): dual approval for finance transactions. A record posts only
 * after an owner and a treasury approver both sign, each person signs once, a finished record
 * cannot change again, and a company can only act on its own records.
 *
 * Permission mapping is fixed for the whole class (see seedRoles) because
 * userHasPermission() caches role permissions per PHP process.
 */
class DualApprovalTest extends DbTestCase {

    private const TABLE   = 'aluria_test.finance_transaction';
    private const COMPANY = 'comp-1';
    private const RECORD  = 'ft-1';

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany(self::COMPANY);
        $this->seedCompany('comp-2');

        $this->seedPermissionGrant('role_owner', 'keuangan.approve_owner');
        $this->seedPermissionGrant('role_treasury', 'keuangan.approve_treasury');
        $this->seedPermissionGrant('role_both', 'keuangan.approve_owner');
        $this->seedPermissionGrant('role_both', 'keuangan.approve_treasury');
        // role_staff has no approval permission.

        // The other NOT NULL columns of the dev schema are filled too (no parent rows: FKs are not in the fixture).
        self::$db->query("INSERT INTO aluria_test.finance_transaction
                            (id, company_id, bank_account_id, transaction_date, amount, finance_category_id,
                             transaction_status, created_by)
                          VALUES ('" . self::RECORD . "', '" . self::COMPANY . "', 'bank-1', CURDATE(), 1000000,
                                  'cat-1', 'submitted', 'maker-1')");
    }

    private function approve(string $username, string $roleId, string $companyId = self::COMPANY): array {
        return applyDualApproval(self::$db, self::TABLE, self::RECORD, $companyId, $username, $roleId);
    }

    private function recordStatus(): string {
        $row = self::$db->query("SELECT transaction_status FROM aluria_test.finance_transaction WHERE id = '" . self::RECORD . "'")->fetch_assoc();
        return $row['transaction_status'];
    }

    public function testRecordPostsOnlyAfterOwnerAndTreasurySignDifferently(): void {
        $first = $this->approve('alice', 'role_owner');
        $this->assertSame(200, $first['code']);
        $this->assertSame('partially_approved', $first['transaction_status']);
        $this->assertSame('partially_approved', $this->recordStatus());

        $second = $this->approve('bob', 'role_treasury');
        $this->assertSame(200, $second['code']);
        $this->assertSame('posted', $second['transaction_status']);
        $this->assertSame('posted', $this->recordStatus());
    }

    public function testSameUserCannotSignBothSlotsEvenWithBothPermissions(): void {
        $this->assertSame(200, $this->approve('carol', 'role_both')['code']);

        $again = $this->approve('carol', 'role_both');
        $this->assertSame(409, $again['code']);
        $this->assertSame('You have already signed this record', $again['message']);
        $this->assertSame('partially_approved', $this->recordStatus(),
            'One person must never be able to post a record alone');
    }

    public function testMakerCannotApproveOwnRecordEvenWithPermission(): void {
        self::$db->query("UPDATE aluria_test.finance_transaction SET created_by = 'alice' WHERE id = '" . self::RECORD . "'");

        $own = $this->approve('alice', 'role_owner');
        $this->assertSame(403, $own['code']);
        $this->assertSame('Maker cannot approve their own record', $own['message']);
        $this->assertSame('submitted', $this->recordStatus());

        // Another approver can still sign the record the maker created.
        $this->assertSame(200, $this->approve('bob', 'role_owner')['code']);
    }

    public function testUserWithoutApprovalPermissionIsDenied(): void {
        $result = $this->approve('dave', 'role_staff');

        $this->assertSame(403, $result['code']);
        $this->assertSame('submitted', $this->recordStatus());
    }

    public function testRecordOfAnotherCompanyIsNotFound(): void {
        $result = $this->approve('alice', 'role_owner', 'comp-2');

        $this->assertSame(404, $result['code']);
        $this->assertSame('submitted', $this->recordStatus());
    }

    public function testPostedRecordCannotBeApprovedOrRejectedAgain(): void {
        $this->approve('alice', 'role_owner');
        $this->approve('bob', 'role_treasury');

        $this->assertSame(409, $this->approve('erin', 'role_owner')['code']);
        $this->assertSame(409, rejectDualApproval(self::$db, self::TABLE, self::RECORD, self::COMPANY, 'erin', 'role_owner')['code']);
        $this->assertSame('posted', $this->recordStatus());
    }

    public function testRejectedRecordCannotBeApproved(): void {
        $this->assertSame(200, rejectDualApproval(self::$db, self::TABLE, self::RECORD, self::COMPANY, 'alice', 'role_owner')['code']);

        $result = $this->approve('bob', 'role_treasury');
        $this->assertSame(409, $result['code']);
        $this->assertSame('rejected', $this->recordStatus());
    }

    public function testOnlyAllowlistedTablesCanBeApprovedThrough(): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid table');

        applyDualApproval(self::$db, 'aluria_test.users', self::RECORD, self::COMPANY, 'alice', 'role_owner');
    }
}
