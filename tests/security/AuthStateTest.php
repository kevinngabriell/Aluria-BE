<?php

/**
 * Scenarios 2 and 3 (BE-CORE-24, BE-CORE-05): a signed token stops working when the DB says so,
 * on the next request, without waiting for `exp`. The pure rules are covered by
 * tests/auth_state_test.php; these tests cover the SQL in fetchAuthState() and revokeUserSessions().
 */
class AuthStateTest extends DbTestCase {

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany('comp-1');
        $this->seedUser('user-1', 'comp-1', ['app_role_id' => 'role_owner']);
    }

    public function testPasswordResetRevokesTokensIssuedBeforeIt(): void {
        $oldClaims = JWT::decode(JWT::encode(['sub' => 'user-1', 'tv' => 0]));
        $this->assertTrue(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $oldClaims));

        revokeUserSessions(self::$db, 'user-1');

        $this->assertFalse(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $oldClaims),
            'Token issued before revoke must be rejected');

        $newClaims = JWT::decode(JWT::encode(['sub' => 'user-1', 'tv' => 1]));
        $this->assertTrue(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $newClaims),
            'Token issued after revoke must be accepted');
    }

    public function testSuspensionTakesEffectWithoutANewToken(): void {
        $claims = JWT::decode(JWT::encode(['sub' => 'user-1', 'tv' => 0]));
        $this->assertTrue(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $claims));

        self::$db->query("UPDATE movira_core_test.app_user SET account_status = 'suspended' WHERE user_id = 'user-1'");

        $this->assertFalse(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $claims),
            'A suspended user must lose access on the next request, even with an unexpired token');
    }

    public function testInactiveCompanyLocksOutAllItsUsers(): void {
        $claims = JWT::decode(JWT::encode(['sub' => 'user-1', 'tv' => 0]));

        self::$db->query("UPDATE movira_core_test.app_company SET status = 'inactive' WHERE company_id = 'comp-1'");

        $this->assertFalse(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $claims));
    }

    public function testOnlyAnActiveCompanyAdmitsItsUsers(): void {
        $claims = JWT::decode(JWT::encode(['sub' => 'user-1', 'tv' => 0]));

        foreach (['inactive', 'suspended', 'pending', ''] as $status) {
            self::$db->query("UPDATE movira_core_test.app_company SET status = '$status' WHERE company_id = 'comp-1'");
            $this->assertFalse(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $claims),
                "Company status '$status' must lock its users out");
        }

        self::$db->query("UPDATE movira_core_test.app_company SET status = 'active' WHERE company_id = 'comp-1'");
        $this->assertTrue(isAuthStateValid(fetchAuthState(self::$db, 'user-1'), $claims));
    }

    public function testUserRegisteredToAnotherAppIsNotFound(): void {
        $this->seedUser('user-2', 'comp-1', ['app_id' => 'other-app']);

        $this->assertNull(fetchAuthState(self::$db, 'user-2'),
            'A user row for a different app_id must not authenticate against this app');
    }
}
