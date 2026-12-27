<?php
// Unit check for the session validity rules in helpers/auth_state.php (BE-CORE-05).
// Run: php tests/auth_state_test.php   (exit 0 = all passed)
// Only the pure function isAuthStateValid() is covered here; the SQL paths are in the
// verification checklist of docs/migrations/v61_auth_token_version.md.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/auth_state.php';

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

function state(array $overrides = []): array {
    return array_merge([
        'user_id'        => 'u1',
        'account_status' => 'verified',
        'company_status' => 'active',
        'token_version'  => 0,
        'app_role_id'    => 'r1',
        'company_id'     => 'c1',
        'position_id'    => null,
    ], $overrides);
}

check('valid verified user with matching tv', isAuthStateValid(state(), ['tv' => 0]), true, $failures, $total);
check('token without tv claim is treated as 0', isAuthStateValid(state(), []), true, $failures, $total);
check('missing DB row is rejected', isAuthStateValid(null, ['tv' => 0]), false, $failures, $total);
check('suspended user is rejected', isAuthStateValid(state(['account_status' => 'suspended']), ['tv' => 0]), false, $failures, $total);
check('disabled user is rejected', isAuthStateValid(state(['account_status' => 'disabled']), ['tv' => 0]), false, $failures, $total);
check('waiting_payment user is rejected', isAuthStateValid(state(['account_status' => 'waiting_payment']), ['tv' => 0]), false, $failures, $total);
check('inactive company locks out its users', isAuthStateValid(state(['company_status' => 'inactive']), ['tv' => 0]), false, $failures, $total);
check('token_version bumped after reset/logout-all is rejected', isAuthStateValid(state(['token_version' => 1]), ['tv' => 0]), false, $failures, $total);
check('token issued after bump is accepted', isAuthStateValid(state(['token_version' => 1]), ['tv' => 1]), true, $failures, $total);

echo PHP_EOL . "$total checks, $failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
