<?php
// Unit check for the route classification used by the per-user throttle (BE-CORE-16).
// Run: php tests/api_guard_test.php   (exit 0 = all passed)
// The counter and the Idempotency-Key paths need MySQL and are covered in
// docs/migrations/v65_idempotency_key.md (Verification).

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// config.php refuses to load without these; set safe test values before it is required.
$_ENV['APP_ENV']       = 'development';
$_ENV['JWT_SECRET']    = 'test-secret-test-secret-test-secret-00';
$_ENV['JWT_SECRET_V2'] = 'test-secret-v2-test-secret-v2-test-0001';
$_ENV['OTP_PEPPER']    = 'test-pepper';
$_ENV['CORE_SCHEMA']   = 'movira_core_test';
$_ENV['APP_SCHEMA']    = 'aluria_test';
$_ENV['APP_ID']        = 'test-app';

require_once __DIR__ . '/../v2/helpers/rate_limit.php';

$failures = 0;
$total    = 0;

function check(string $name, bool $actual, bool $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

check('dashboard is heavy', isHeavyApiRoute('dashboard', ['api', 'v2', 'dashboard']), true, $failures, $total);
check('search is heavy', isHeavyApiRoute('search', ['api', 'v2', 'search']), true, $failures, $total);
check('profit-loss report is heavy', isHeavyApiRoute('profit-loss', ['api', 'v2', 'profit-loss']), true, $failures, $total);
check('export segment is heavy', isHeavyApiRoute('sales-invoice', ['api', 'v2', 'sales-invoice', 'export']), true, $failures, $total);
check('plain list endpoint is not heavy', isHeavyApiRoute('customer', ['api', 'v2', 'customer']), false, $failures, $total);
check('profile is not heavy', isHeavyApiRoute('profile', ['api', 'v2', 'profile']), false, $failures, $total);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
