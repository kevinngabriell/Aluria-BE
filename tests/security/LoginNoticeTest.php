<?php

/**
 * Scenario 9 (BE-CORE-24): sign-in notices. A sign-in from an IP the user has not used in 30 days
 * triggers a notice, and so does a lockout. Both are rate-limited so they cannot be abused to
 * flood a phone. Delivery is not asserted here (no WhatsApp server in tests); the rules are.
 */
class LoginNoticeTest extends DbTestCase {

    private const USER  = 'user-1';
    private const EMAIL = 'owner@example.test';

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany('comp-1');
        $this->seedUser(self::USER, 'comp-1', ['app_role_id' => 'role_owner']);
        self::$db->query("UPDATE movira_core_test.app_user SET email = '" . self::EMAIL . "', phone_number = '081234567890' WHERE user_id = '" . self::USER . "'");
    }

    private function logSignIn(string $action, string $ip, string $occurredAt = 'NOW()', string $userId = self::USER): void {
        // description is NOT NULL in the dev schema (the activity feed sentence).
        self::$db->query("INSERT INTO movira_core_test.log
            (action, module, description, actor_type, actor_username, resource_id, ip_address, occurred_at, app_id)
            VALUES ('$action', 'auth', 'test sign-in', 'app', '" . self::EMAIL . "', '$userId', '$ip', " .
            ($occurredAt === 'NOW()' ? 'NOW()' : $occurredAt) . ", 'test-app')");
    }

    private function countLog(string $action): int {
        return (int)self::$db->query("SELECT COUNT(*) FROM movira_core_test.log WHERE action = '$action'")->fetch_row()[0];
    }

    public function testFirstEverSignInIsNotTreatedAsNewLocation(): void {
        $this->assertFalse(isNewLoginLocation(self::$db, self::USER, '10.0.0.1'));
    }

    public function testSignInFromAKnownRecentIpIsNotNew(): void {
        $this->logSignIn('login_success', '10.0.0.1');

        $this->assertFalse(isNewLoginLocation(self::$db, self::USER, '10.0.0.1'));
    }

    public function testSignInFromAnIpNeverSeenBeforeIsNew(): void {
        $this->logSignIn('login_success', '10.0.0.1');

        $this->assertTrue(isNewLoginLocation(self::$db, self::USER, '10.0.0.2'));
    }

    public function testIpUsedOnlyOutsideTheWindowCountsAsNew(): void {
        $this->logSignIn('login_success', '10.0.0.3', 'DATE_SUB(NOW(), INTERVAL 31 DAY)');
        $this->logSignIn('login_success', '10.0.0.1');

        $this->assertTrue(isNewLoginLocation(self::$db, self::USER, '10.0.0.3'));
    }

    public function testSsoSignInCountsAsHistory(): void {
        $this->logSignIn('sso_login_success', '10.0.0.4');
        $this->logSignIn('login_success', '10.0.0.1');

        $this->assertFalse(isNewLoginLocation(self::$db, self::USER, '10.0.0.4'));
    }

    public function testHistoryOfAnotherUserDoesNotCount(): void {
        $this->seedUser('user-2', 'comp-1');
        $this->logSignIn('login_success', '10.0.0.5', 'NOW()', 'user-2');
        $this->logSignIn('login_success', '10.0.0.1');

        $this->assertTrue(isNewLoginLocation(self::$db, self::USER, '10.0.0.5'));
    }

    public function testLockoutNoticeIsSentOncePerCooldown(): void {
        notifyAccountLockout(self::$db, self::EMAIL, '10.0.0.9');
        notifyAccountLockout(self::$db, self::EMAIL, '10.0.0.9');
        notifyAccountLockout(self::$db, self::EMAIL, '10.0.0.9');

        $this->assertSame(1, $this->countLog('account_lockout_notice'));
    }

    public function testLockoutNoticeIsSentAgainAfterTheCooldown(): void {
        $this->logSignIn('account_lockout_notice', '10.0.0.9', 'DATE_SUB(NOW(), INTERVAL 16 MINUTE)');

        notifyAccountLockout(self::$db, self::EMAIL, '10.0.0.9');

        $this->assertSame(2, $this->countLog('account_lockout_notice'));
    }

    public function testUnknownEmailGetsNoNoticeAndNoRecord(): void {
        notifyAccountLockout(self::$db, 'nobody@example.test', '10.0.0.9');

        $this->assertSame(0, $this->countLog('account_lockout_notice'));
    }
}
