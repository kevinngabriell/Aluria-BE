<?php
/**
 * Regression test for BE-CORE-06 (email part): login, SSO and owner checkout must treat an account
 * as unverified while email_verified_at is NULL, and as verified once it holds a timestamp.
 *
 * Run: php tests/email_verification_test.php
 *
 * Covers the decision in emailVerificationPending(). The SQL in verify-email.php and the mail
 * delivery need a database and an SMTP server; they are covered by the checklist in
 * v2/docs/migrations/v63_email_verification.md.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// config.php refuses to load without these; set safe test values before it is required.
$_ENV['APP_ENV']     = 'development';
$_ENV['JWT_SECRET']  = 'test-secret-test-secret-test-secret-00';
$_ENV['JWT_SECRET_V2'] = 'test-secret-v2-test-secret-v2-test-00';
$_ENV['OTP_PEPPER']  = 'test-pepper';
$_ENV['CORE_SCHEMA'] = 'movira_core_test';
$_ENV['APP_SCHEMA']  = 'aluria_test';
$_ENV['APP_ID']      = 'aluria-test';
$_ENV['APP_ID']      = 'test-app';

require dirname(__DIR__) . '/v2/helpers/email_verification.php';

$cases = [
    'never verified (NULL)'          => [['email_verified_at' => null], true],
    'key missing from row'           => [[], true],
    'empty string treated as NULL'   => [['email_verified_at' => ''], true],
    'verified timestamp'             => [['email_verified_at' => '2026-12-23 10:00:00'], false],
];

$failed = 0;
foreach ($cases as $name => [$row, $expected]) {
    $actual = emailVerificationPending($row);
    if ($actual !== $expected) {
        $failed++;
        echo "FAIL: {$name}: got " . var_export($actual, true) . ", expected " . var_export($expected, true) . "\n";
    } else {
        echo "ok:   {$name}\n";
    }
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
