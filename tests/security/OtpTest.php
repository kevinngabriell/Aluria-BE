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

        $otpId = verifyOtp(self::$db, self::PHONE, self::PURPOSE, $code);
        $this->assertNotNull($otpId);
        self::assertTrue(markOtpUsed(self::$db, $otpId, date("Y-m-d H:i:s")));

        $this->assertNull(verifyOtp(self::$db, self::PHONE, self::PURPOSE, $code),
            'A code must not verify again after it was used');
    }

    public function testFifthWrongGuessLocksOutEvenTheCorrectCode(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertNull(verifyOtp(self::$db, self::PHONE, self::PURPOSE, $wrong));
        }

        $this->assertNull(verifyOtp(self::$db, self::PHONE, self::PURPOSE, $code),
            'After 5 wrong attempts the correct code must no longer work');
    }

    public function testReissuingInvalidatesThePreviousCode(): void {
        $first = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        $second = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        while ($second === $first) {
            // 1 in 10^6 chance per attempt; retry so the assertion stays meaningful.
            $second = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        }

        $this->assertNull(verifyOtp(self::$db, self::PHONE, self::PURPOSE, $first),
            'Only the newest code may be valid');
        $this->assertNotNull(verifyOtp(self::$db, self::PHONE, self::PURPOSE, $second));
    }

    public function testExpiredCodeIsRejected(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');
        self::$db->query("UPDATE movira_core_test.otp_codes SET expire_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE)");

        $this->assertNull(verifyOtp(self::$db, self::PHONE, self::PURPOSE, $code));
    }

    public function testCodeIsStoredAsHmacNotPlaintext(): void {
        $code = issueOtp(self::$db, self::PHONE, self::PURPOSE, '127.0.0.1');

        $row = self::$db->query("SELECT otp_hash FROM movira_core_test.otp_codes")->fetch_assoc();

        $this->assertNotSame($code, $row['otp_hash']);
        $this->assertSame(hash_hmac('sha256', $code, OTP_PEPPER), $row['otp_hash']);
    }
}
