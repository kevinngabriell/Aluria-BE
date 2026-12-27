<?php
/**
 * Regression test for BE-CORE-06: the register OTP is bound to a normalized phone, so the
 * same number must produce the same key no matter how the user typed it.
 *
 * Run: php tests/otp_phone_binding_test.php
 *
 * Covers normalizePhoneNumber(). The SQL matching in send-otp, register and
 * register-owner needs a database and is covered by the checklist in
 * v2/docs/migrations/v62_otp_channel_target.md.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// otp.php loads config.php (via otp_guard.php), which refuses to start without these (BE-CORE-31).
$_ENV['APP_ENV']       = 'development';
$_ENV['JWT_SECRET']    = 'test-secret-test-secret-test-secret-00';
$_ENV['JWT_SECRET_V2'] = 'test-secret-v2-test-secret-v2-test-0001';
$_ENV['OTP_PEPPER']    = 'test-pepper';
$_ENV['CORE_SCHEMA']   = 'movira_core_test';
$_ENV['APP_SCHEMA']    = 'aluria_test';
$_ENV['APP_ID']        = 'test-app';

require dirname(__DIR__) . '/v2/helpers/otp.php';

$cases = [
    '08 national format stays as is'        => ['081234567890', '081234567890'],
    '+62 with leading plus'                 => ['+6281234567890', '081234567890'],
    '62 without plus'                       => ['6281234567890', '081234567890'],
    'spaces and dashes are removed'         => ['+62 812-3456-7890', '081234567890'],
    '08 with spaces normalizes to same key' => ['0812 3456 7890', '081234567890'],
    'international keeps the plus'          => ['+65 9876 5432', '+6598765432'],
    'international US'                      => ['+1 (212) 555-1234', '+12125551234'],
];

$failed = 0;
foreach ($cases as $name => [$input, $expected]) {
    $actual = normalizePhoneNumber($input);
    if ($actual !== $expected) {
        $failed++;
        echo "FAIL: {$name}: got {$actual}, expected {$expected}\n";
    } else {
        echo "ok:   {$name}\n";
    }
}

// Same number, typed two ways, must be the same binding key.
if (normalizePhoneNumber('+6281234567890') !== normalizePhoneNumber('081234567890')) {
    $failed++;
    echo "FAIL: +62 and 08 forms of one number do not match\n";
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
