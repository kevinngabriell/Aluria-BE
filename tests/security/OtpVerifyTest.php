<?php

/**
 * BE-CORE-28: verifyAndConsumeOtp() is the one OTP check used by register, register-owner and
 * reset-password. These tests pin the behaviour those three flows depend on.
 */
class OtpVerifyTest extends DbTestCase {

    private const EMAIL   = 'user@example.com';
    private const PHONE   = '081234567890';
    private const PURPOSE = 'register';

    /** Inserts a live OTP row directly so the test controls created_at and channel_target. */
    private function insertOtp(string $code, string $created_at, ?string $channel_target = null, ?string $otp_id = null): string {
        // bind_param() takes variables by reference, so the constants are copied first.
        $otp_id = $otp_id ?? 'otp_' . bin2hex(random_bytes(8));
        $email   = self::EMAIL;
        $purpose = self::PURPOSE;
        $hash    = hash_hmac('sha256', $code, OTP_PEPPER);
        $expire  = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        $stmt = self::$db->prepare(
            "INSERT INTO movira_core_test.otp_codes
               (otp_id, identifier, channel_target, otp_hash, purpose, expire_at, attempt_count, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?)"
        );
        $stmt->bind_param('sssssss', $otp_id, $email, $channel_target, $hash, $purpose, $expire, $created_at);
        $stmt->execute();
        $stmt->close();
        return $otp_id;
    }

    public function testCorrectCodeReturnsOkWithOtpId(): void {
        $otp_id = $this->insertOtp('123456', date('Y-m-d H:i:s'), self::PHONE);

        $result = verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '123456', self::PHONE);

        $this->assertSame(OtpResult::OK, $result->status);
        $this->assertSame($otp_id, $result->otp_id);
    }

    public function testWrongCodeIsInvalid(): void {
        $this->insertOtp('123456', date('Y-m-d H:i:s'), self::PHONE);

        $result = verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '000000', self::PHONE);

        $this->assertSame(OtpResult::INVALID, $result->status);
        $this->assertNull($result->otp_id);
    }

    public function testNoLiveCodeIsInvalid(): void {
        $result = verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '123456', self::PHONE);

        $this->assertSame(OtpResult::INVALID, $result->status);
    }

    public function testSixthGuessIsRateLimitedEvenWithTheCorrectCode(): void {
        $this->insertOtp('123456', date('Y-m-d H:i:s'), self::PHONE);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(OtpResult::INVALID,
                verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '000000', self::PHONE)->status);
        }

        $this->assertSame(OtpResult::RATE_LIMITED,
            verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '123456', self::PHONE)->status,
            'After 5 attempts the correct code must be rejected too');
    }

    public function testChannelTargetMustMatch(): void {
        $this->insertOtp('123456', date('Y-m-d H:i:s'), self::PHONE);

        $this->assertSame(OtpResult::INVALID,
            verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '123456', '081999999999')->status,
            'A code sent to one phone must not verify for another');
    }

    public function testNewestCodeIsUsedWhenSeveralAreLive(): void {
        // Older and newer codes both unused. The DESC order must pick the newer one.
        $this->insertOtp('111111', '2026-12-23 10:00:00', self::PHONE);
        $this->insertOtp('222222', '2026-12-23 11:00:00', self::PHONE);

        $this->assertSame(OtpResult::INVALID,
            verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '111111', self::PHONE)->status,
            'The older code must not be the one checked');
        $this->assertSame(OtpResult::OK,
            verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '222222', self::PHONE)->status);
    }

    public function testCodeCannotBeReusedAfterMarkedUsed(): void {
        $otp_id = $this->insertOtp('123456', date('Y-m-d H:i:s'), self::PHONE);

        $first = verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '123456', self::PHONE);
        $this->assertSame(OtpResult::OK, $first->status);
        $this->assertTrue(markOtpUsed(self::$db, $otp_id, date('Y-m-d H:i:s')));

        $this->assertSame(OtpResult::INVALID,
            verifyAndConsumeOtp(self::$db, self::EMAIL, self::PURPOSE, '123456', self::PHONE)->status);
    }
}
