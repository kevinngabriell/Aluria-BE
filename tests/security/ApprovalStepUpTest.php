<?php

/**
 * Scenario 10 (BE-CORE-24): MFA step-up for financial approvals. Approving needs a one-time code
 * sent to the approver's own phone (WhatsApp), with email as fallback. The code is bound to one
 * approver and one record, single-use, and rate-limited. Senders are injected, so no real message
 * is sent.
 */
class ApprovalStepUpTest extends DbTestCase {

    private const TABLE = 'aluria_test.finance_transaction';
    private const ALICE = 'alice';
    private const BOB   = 'bob';

    /** @var array<int, array{0: string, 1: string, 2: string}> channel, recipient, text */
    private array $sent = [];

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany('comp-1');
        $this->seedPermissionGrant('role_owner', 'keuangan.approve_owner');
        $this->seedPermissionGrant('role_staff', 'keuangan.view');
        $this->seedUser(self::ALICE, 'comp-1', ['app_role_id' => 'role_owner']);
        $this->seedUser(self::BOB, 'comp-1', ['app_role_id' => 'role_owner']);
        $this->seedUser('carl', 'comp-1', ['app_role_id' => 'role_staff']);
        self::$db->query("UPDATE movira_core_test.app_user SET phone_number = '081234567890', email = 'alice@example.test' WHERE user_id = 'alice'");
        self::$db->query("UPDATE movira_core_test.app_user SET phone_number = '081200000000', email = 'bob@example.test' WHERE user_id = 'bob'");
    }

    private function senders(bool $whatsappOk, bool $emailOk): array {
        return [
            'whatsapp' => function (string $chatId, string $text) use ($whatsappOk): bool {
                $this->sent[] = ['whatsapp', $chatId, $text];
                return $whatsappOk;
            },
            'email' => function (string $to, string $subject, string $body) use ($emailOk): bool {
                $this->sent[] = ['email', $to, $body];
                return $emailOk;
            },
        ];
    }

    private function request(string $userId, string $roleId, string $recordId, array $input = [], bool $wa = true, bool $email = true): ?array {
        return requireApprovalStepUp(self::$db, $userId, $roleId, self::TABLE, $recordId, $input, '127.0.0.1',
            null, $this->senders($wa, $email));
    }

    private function lastCode(): string {
        preg_match('/\b(\d{6})\b/', end($this->sent)[2], $m);
        return $m[1];
    }

    public function testFirstAttemptSendsACodeAndDoesNotApprove(): void {
        $gate = $this->request(self::ALICE, 'role_owner', 'ft-1');

        $this->assertSame(428, $gate['code']);
        $this->assertSame('APPROVAL_OTP_REQUIRED', $gate['error']);
        $this->assertSame('whatsapp', $gate['channel']);
        $this->assertCount(1, $this->sent);
        $this->assertSame('whatsapp', $this->sent[0][0]);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->lastCode());
    }

    public function testCorrectCodeAllowsTheApprovalExactlyOnce(): void {
        $this->request(self::ALICE, 'role_owner', 'ft-1');
        $code = $this->lastCode();

        $this->assertNull($this->request(self::ALICE, 'role_owner', 'ft-1', ['approval_otp' => $code]));

        $again = $this->request(self::ALICE, 'role_owner', 'ft-1', ['approval_otp' => $code]);
        $this->assertSame(403, $again['code'], 'A code must not be usable twice');
        $this->assertSame('APPROVAL_OTP_INVALID', $again['error']);
    }

    public function testConsumeIsAtomicSoParallelApprovalsCannotBothPass(): void {
        // verifyOtp() already hides used codes, so two requests that both verified before either
        // consumed the code are the race this guard exists for. Model it: consume the same code twice.
        issueOtp(self::$db, 'race-identifier', APPROVAL_OTP_PURPOSE, '127.0.0.1');
        $otpId = self::$db->query("SELECT otp_id FROM movira_core_test.otp_codes LIMIT 1")->fetch_row()[0];

        $this->assertTrue(consumeApprovalOtp(self::$db, $otpId));

        // A code already marked used (earlier timestamp) must not be consumable again. Use a fixed old
        // timestamp so a non-atomic UPDATE would visibly change the row, rather than matching by chance.
        self::$db->query("UPDATE movira_core_test.otp_codes SET used_at = '2000-01-01 00:00:00' WHERE otp_id = '$otpId'");
        $this->assertFalse(consumeApprovalOtp(self::$db, $otpId), 'An already-used code must not be consumed again');
    }

    public function testWrongCodeIsRejected(): void {
        $this->request(self::ALICE, 'role_owner', 'ft-1');
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $gate = $this->request(self::ALICE, 'role_owner', 'ft-1', ['approval_otp' => $wrong]);

        $this->assertSame(403, $gate['code']);
    }

    public function testResendWithinCooldownDoesNotSendAnotherCode(): void {
        $this->request(self::ALICE, 'role_owner', 'ft-1');
        $second = $this->request(self::ALICE, 'role_owner', 'ft-1');

        $this->assertSame(428, $second['code']);
        $this->assertCount(1, $this->sent, 'Only one message within the cooldown');
    }

    public function testFallsBackToEmailWhenWhatsAppFails(): void {
        $gate = $this->request(self::ALICE, 'role_owner', 'ft-1', [], false, true);

        $this->assertSame('email', $gate['channel']);
        $this->assertSame('whatsapp', $this->sent[0][0]);
        $this->assertSame('email', $this->sent[1][0]);
        $this->assertSame('alice@example.test', $this->sent[1][1], 'The fallback goes to the approver, not to anyone else');
    }

    public function testFailsClosedWhenNoChannelDelivers(): void {
        $gate = $this->request(self::ALICE, 'role_owner', 'ft-1', [], false, false);

        $this->assertSame(503, $gate['code']);
        $this->assertSame('APPROVAL_OTP_UNAVAILABLE', $gate['error']);
    }

    public function testCodeIsBoundToTheApproverWhoRequestedIt(): void {
        $this->request(self::ALICE, 'role_owner', 'ft-1');
        $code = $this->lastCode();

        $gate = $this->request(self::BOB, 'role_owner', 'ft-1', ['approval_otp' => $code]);

        $this->assertSame(403, $gate['code'], 'Bob must not approve with Alice\'s code');
    }

    public function testCodeIsBoundToTheRecordItWasIssuedFor(): void {
        $this->request(self::ALICE, 'role_owner', 'ft-1');
        $code = $this->lastCode();

        $gate = $this->request(self::ALICE, 'role_owner', 'ft-2', ['approval_otp' => $code]);

        $this->assertSame(403, $gate['code'], 'A code for one record must not approve another');
    }

    public function testUserWithoutApprovalPermissionGetsNoCode(): void {
        $gate = $this->request('carl', 'role_staff', 'ft-1');

        $this->assertSame(403, $gate['code']);
        $this->assertSame('APPROVAL_FORBIDDEN', $gate['error']);
        $this->assertCount(0, $this->sent, 'No code may be sent to a user who cannot approve');
    }
}
