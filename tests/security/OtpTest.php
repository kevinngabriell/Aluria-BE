<?php

/**
 * Scenario 4 (BE-CORE-24): OTP for password reset / registration. Codes are single-use,
 * expire, lock out after 5 wrong guesses, and are stored only as an HMAC.
 */
class OtpTest extends DbTestCase {

    private const PHONE   = '081234567890';
    private const PURPOSE = 'reset_password';

    public function testCorrectCodeWorksOnceOnly(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');

        $result = verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $code);
        $this->assertSame(OtpResult::OK, $result->status);
        self::assertTrue(markOtpUsed(self::$db, $result->otp_id, date("Y-m-d H:i:s")));

        $this->assertSame(OtpResult::INVALID, verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $code)->status,
            'A code must not verify again after it was used');
    }

    public function testFifthWrongGuessLocksOutEvenTheCorrectCode(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(OtpResult::INVALID, verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $wrong)->status);
        }

        $this->assertSame(OtpResult::RATE_LIMITED, verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $code)->status,
            'After 5 wrong attempts the correct code must no longer work');
    }

    public function testReissuingInvalidatesThePreviousCode(): void {
        $first = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        // Codes are random 6-digit values. The loop is bounded: with a fixed code (OTP_DEFAULT_CODE) it
        // used to spin forever and write hundreds of thousands of rows (R2-BE-21).
        $second = $first;
        for ($i = 0; $i < 20 && $second === $first; $i++) {
            $second = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        }
        $this->assertNotSame($first, $second, 'Two issued codes must differ (test setup)');

        $this->assertSame(OtpResult::INVALID, verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $first)->status,
            'Only the newest code may be valid');
        $this->assertSame(OtpResult::OK, verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $second)->status);
    }

    public function testExpiredCodeIsRejected(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        self::$db->query("UPDATE movira_core_test.otp_codes SET expire_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)");

        $this->assertSame(OtpResult::INVALID, verifyAndConsumeOtp(self::$db, self::PHONE, self::PURPOSE, $code)->status);
    }

    public function testCodeIsStoredAsHmacNotPlaintext(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');

        $row = self::$db->query("SELECT otp_hash FROM movira_core_test.otp_codes")->fetch_assoc();

        $this->assertNotSame($code, $row['otp_hash']);
        $this->assertSame(hash_hmac('sha256', $code, OTP_PEPPER), $row['otp_hash']);
    }
}
