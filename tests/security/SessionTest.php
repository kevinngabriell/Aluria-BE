<?php

/**
 * Scenario 11 (BE-CORE-24): active sessions. One device can be signed out without touching the
 * others, a user cannot revoke another user's session, and a password reset or logout-all ends every
 * session at once.
 */
class SessionTest extends DbTestCase {

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany('comp-1');
        $this->seedUser('user-1', 'comp-1');
        $this->seedUser('user-2', 'comp-1');
    }

    private function openSession(string $sid, string $userId = 'user-1', int $tokenVersion = 0): void {
        createAuthSession(self::$db, $sid, $userId, $tokenVersion, '10.0.0.1', 'Test Browser');
    }

    private function allowed(string $sid, string $userId = 'user-1', int $currentTokenVersion = 0): bool {
        return sessionAllowsRequest(self::$db, ['sid' => $sid, 'user_id' => $userId], $currentTokenVersion);
    }

    public function testNewSessionIsAllowed(): void {
        $this->openSession('sid-a');

        $this->assertTrue($this->allowed('sid-a'));
    }

    public function testTokenWithoutSidIsNotCheckedAgainstTheTable(): void {
        // Tokens issued before the table existed: still bound by token_version and exp, not by sid.
        $this->assertTrue(sessionAllowsRequest(self::$db, ['user_id' => 'user-1'], 0));
    }

    public function testRevokingOneDeviceLeavesTheOthersRunning(): void {
        $this->openSession('sid-a');
        $this->openSession('sid-b');

        $this->assertTrue(revokeOwnSession(self::$db, 'user-1', 'sid-a'));

        $this->assertFalse($this->allowed('sid-a'), 'The revoked device must be rejected');
        $this->assertTrue($this->allowed('sid-b'), 'Other devices of the same user keep working');
    }

    public function testUserCannotRevokeAnotherUsersSession(): void {
        $this->openSession('sid-b', 'user-2');

        $this->assertFalse(revokeOwnSession(self::$db, 'user-1', 'sid-b'));
        $this->assertTrue($this->allowed('sid-b', 'user-2'));
    }

    public function testRevokingTwiceReportsNotFoundTheSecondTime(): void {
        $this->openSession('sid-a');
        $this->assertTrue(revokeOwnSession(self::$db, 'user-1', 'sid-a'));

        $this->assertFalse(revokeOwnSession(self::$db, 'user-1', 'sid-a'));
    }

    public function testPasswordResetEndsEverySessionWithoutAnyWriteToTheTable(): void {
        $this->openSession('sid-a');
        $this->openSession('sid-b');
        $this->assertTrue($this->allowed('sid-a'));

        revokeUserSessions(self::$db, 'user-1');
        $tv = (int)self::$db->query("SELECT token_version FROM movira_core_test.app_user WHERE user_id = 'user-1'")->fetch_row()[0];

        $this->assertFalse($this->allowed('sid-a', 'user-1', $tv));
        $this->assertFalse($this->allowed('sid-b', 'user-1', $tv));
    }

    public function testExpiredSessionIsRejected(): void {
        $this->openSession('sid-a');
        self::$db->query("UPDATE movira_core_test.app_session SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE session_id = 'sid-a'");

        $this->assertFalse($this->allowed('sid-a'));
    }

    public function testListShowsOnlyActiveSessionsOfTheCurrentTokenVersion(): void {
        $this->openSession('sid-a');
        $this->openSession('sid-b');
        $this->openSession('sid-c');
        revokeOwnSession(self::$db, 'user-1', 'sid-c');
        $this->openSession('sid-stale', 'user-1', 7); // token_version no longer matches the user's (0)

        $sessions = listActiveSessions(self::$db, 'user-1', 0, 'sid-b');
        $ids = array_column($sessions, 'session_id');
        sort($ids);

        $this->assertSame(['sid-a', 'sid-b'], $ids, 'Revoked and stale-version sessions are not listed');
        $current = array_values(array_filter($sessions, fn($s) => $s['is_current']));
        $this->assertCount(1, $current);
        $this->assertSame('sid-b', $current[0]['session_id']);
    }

    public function testListIsEmptyAfterAPasswordReset(): void {
        $this->openSession('sid-a');

        revokeUserSessions(self::$db, 'user-1');
        $tv = (int)self::$db->query("SELECT token_version FROM movira_core_test.app_user WHERE user_id = 'user-1'")->fetch_row()[0];

        $this->assertSame([], listActiveSessions(self::$db, 'user-1', $tv, null));
    }

    public function testListDoesNotShowAnotherUsersSessions(): void {
        $this->openSession('sid-b', 'user-2');

        $this->assertSame([], listActiveSessions(self::$db, 'user-1', 0, null));
    }
}
