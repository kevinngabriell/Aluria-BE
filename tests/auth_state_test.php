<?php
/**
 * Regression test for BE-CORE-05: a signed token must be rejected when the DB state
 * says the session is no longer valid (suspended/disabled user, inactive company,
 * or token_version bumped by password reset / logout-all).
 *
 * Run: php tests/auth_state_test.php
 *
 * Covers the pure decision logic in isAuthStateValid(). The SQL in fetchAuthState()
 * and revokeUserSessions() needs a database and is covered by the manual checklist
 * in v2/docs/migrations/v61_auth_token_version.md.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CORE_SCHEMA', 'movira_core_test');
define('APP_ID', 'test-app');

require dirname(__DIR__) . '/v2/helpers/auth_state.php';

$cases = [
    'verified, token_version matches'          => [['account_status' => 'verified', 'company_status' => 'active', 'token_version' => 0], ['tv' => 0], true],
    'legacy token without tv, version 0'       => [['account_status' => 'verified', 'company_status' => 'active', 'token_version' => 0], [], true],
    'token_version bumped after reset'         => [['account_status' => 'verified', 'company_status' => 'active', 'token_version' => 1], ['tv' => 0], false],
    'legacy token rejected after bump'         => [['account_status' => 'verified', 'company_status' => 'active', 'token_version' => 2], [], false],
    'token_version as string from mysqli'      => [['account_status' => 'verified', 'company_status' => 'active', 'token_version' => '1'], ['tv' => 1], true],
    'account suspended'                        => [['account_status' => 'suspended', 'company_status' => 'active', 'token_version' => 0], ['tv' => 0], false],
    'account disabled'                         => [['account_status' => 'disabled', 'company_status' => 'active', 'token_version' => 0], ['tv' => 0], false],
    'account waiting_payment'                  => [['account_status' => 'waiting_payment', 'company_status' => 'active', 'token_version' => 0], ['tv' => 0], false],
    'account pending'                          => [['account_status' => 'pending', 'company_status' => 'active', 'token_version' => 0], ['tv' => 0], false],
    'company inactive'                         => [['account_status' => 'verified', 'company_status' => 'inactive', 'token_version' => 0], ['tv' => 0], false],
    'user or company not found'                => [null, ['tv' => 0], false],
];

$failed = 0;
foreach ($cases as $name => [$state, $claims, $expected]) {
    $actual = isAuthStateValid($state, $claims);
    if ($actual !== $expected) {
        $failed++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    } else {
        echo "ok:   $name\n";
    }
}

echo "\n" . (count($cases) - $failed) . '/' . count($cases) . " passed\n";
exit($failed === 0 ? 0 : 1);
