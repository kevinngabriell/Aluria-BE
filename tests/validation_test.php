<?php
/**
 * Regression test for BE-CORE-28: the auth field rules live in helpers/validation.php.
 * Run: php tests/validation_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/v2/helpers/validation.php';

$failures = 0;
$passes   = 0;
$expect = function (bool $actual, bool $expected, string $label) use (&$failures, &$passes): void {
    if ($actual === $expected) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL: $label (expected " . var_export($expected, true) . ")\n";
    }
};

// Names
// D14: Unicode letters, dots, apostrophes (straight or curly), commas and hyphens, 1-100 characters.
$expect(validatePersonName('Ani'), true, 'name: plain');
$expect(validatePersonName('Ani-Maria Putri'), true, 'name: hyphen and space');
$expect(validatePersonName('A'), true, 'name: one character is allowed (D14 = 1-100)');
$expect(validatePersonName("Ma'ruf"), true, 'name: straight apostrophe (R2-BE-53)');
$expect(validatePersonName("Ma\u{2019}ruf"), true, 'name: curly apostrophe (D14)');
$expect(validatePersonName('Muh. Rizki'), true, 'name: dot (R2-BE-53)');
$expect(validatePersonName('Yohanes, Jr'), true, 'name: comma (D14)');
$expect(validatePersonName('José Núñez'), true, 'name: Unicode letters (D14)');
$expect(validatePersonName('Ani1'), false, 'name: digit rejected');
$expect(validatePersonName('Ani@'), false, 'name: symbol rejected');
$expect(validatePersonName(''), false, 'name: empty rejected');
$expect(validatePersonName(str_repeat('a', 101)), false, 'name: too long');
$expect(validatePersonName(str_repeat('a', 100)), true, 'name: 100 characters allowed');
$expect(validateOptionalPersonName(''), true, 'last name: empty is allowed (D14)');
$expect(validateOptionalPersonName('   '), true, 'last name: blank is allowed (D14)');
$expect(validateOptionalPersonName('Putri'), true, 'last name: filled and valid');
$expect(validateOptionalPersonName('Putri 9'), false, 'last name: filled and invalid');

// Email
$expect(validateEmailAddress('user@example.com'), true, 'email: valid');
$expect(validateEmailAddress('not-an-email'), false, 'email: invalid format');
$expect(validateEmailAddress(str_repeat('a', 40) . '@example.com'), false, 'email: over 50 chars');

// Phone
$expect(validatePhoneNumber('081234567890'), true, 'phone: 08 prefix');
$expect(validatePhoneNumber('+6281234567890'), true, 'phone: +62 prefix');
$expect(validatePhoneNumber('0212345'), false, 'phone: too short');
$expect(validatePhoneNumber('6281234567890'), false, 'phone: missing + and 08');
$expect(validatePhoneNumber('+6598765432'), true, 'phone: international SG 8 digits');
$expect(validatePhoneNumber('+12125551234'), true, 'phone: international US');
$expect(validatePhoneNumber('+6598765'), false, 'phone: international too short');
$expect(validatePhoneNumber('+1234567890123456789'), false, 'phone: international too long');
$expect(validatePhoneNumber('+0812345678'), false, 'phone: plus then 0');
$expect(validatePhoneNumber('+62812345'), false, 'phone: +62 too short');
$expect(validatePhoneNumber('08123456789012345'), false, 'phone: 08 too long');

// OTP
$expect(validateOtpCode('123456'), true, 'otp: 6 digits');
$expect(validateOtpCode('12345'), false, 'otp: 5 digits');
$expect(validateOtpCode('12345a'), false, 'otp: letters');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
