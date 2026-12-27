<?php
// BE-55: tests for OTP auth, rate limit and DualApproval.
// Run: php v2/tests/auth_otp_rate_limit_dual_approval_test.php   (exit 0 = all passed)
//
// Checks that need no database run here. Checks that need MySQL (atomic rate-limit counter,
// OTP consume against otp_codes, dual approval row locks) are listed as SKIP with the reason, and
// are covered by the DB-backed PHPUnit suite in tests/security (fixtures/schema.sql, REQUIRE_DB_TESTS=1).

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/_env.php';
require_once __DIR__ . '/../helpers/otp.php';
require_once __DIR__ . '/../helpers/dual_approval.php';
require_once __DIR__ . '/../helpers/rate_limit.php';
require_once __DIR__ . '/../helpers/session.php';

$failures = 0;
$total    = 0;
$skipped  = 0;

function ok_check(string $name, bool $actual, bool $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

function skip_check(string $name, string $reason, int &$skipped): void {
    $skipped++;
    echo "SKIP: $name ($reason)" . PHP_EOL;
}

// ── OTP: phone normalization (one canonical form, so send and verify agree) ──
ok_check('phone 62 prefix becomes 0 prefix',   normalizePhoneNumber('+62 812-3456-7890') === '081234567890', true, $failures, $total);
ok_check('phone 62 without plus',              normalizePhoneNumber('6281234567890') === '081234567890', true, $failures, $total);
ok_check('phone 08 unchanged',                 normalizePhoneNumber('081234567890') === '081234567890', true, $failures, $total);

// ── OTP: generated code shape ──
$code = generateOtpCode();
ok_check('generated code is 6 digits',         (bool)preg_match('/^[0-9]{6}$/', $code), true, $failures, $total);

// ── OTP: channel binding starts with APP_ID, so other apps sharing otp_codes never match ──
ok_check('channel binding is scoped to APP_ID', str_starts_with(otpChannelBinding('081234567890'), APP_ID . '|'), true, $failures, $total);
ok_check('channel binding differs per number',  otpChannelBinding('081234567890') !== otpChannelBinding('081234567891'), true, $failures, $total);

// ── OTP: stored hash comparison (hash_equals, constant time) ──
$stored = hash_hmac('sha256', '123456', OTP_PEPPER);
ok_check('correct code matches stored hash',   otpCodeMatches($stored, '123456'), true, $failures, $total);
ok_check('wrong code does not match',          otpCodeMatches($stored, '123457'), false, $failures, $total);
ok_check('empty code does not match',          otpCodeMatches($stored, ''), false, $failures, $total);
ok_check('code with extra characters rejected', otpCodeMatches($stored, '123456 '), false, $failures, $total);

// ── DualApproval: only the allow-listed tables pass validation ──
$threw = false;
try { validateDualApprovalTable(APP_SCHEMA . '.finance_payment'); } catch (Exception $e) { $threw = true; }
ok_check('allow-listed table passes',          $threw, false, $failures, $total);
$threw = false;
try { validateDualApprovalTable(APP_SCHEMA . '.app_user'); } catch (Exception $e) { $threw = true; }
ok_check('table outside the allow-list throws', $threw, true, $failures, $total);

// ── Rate limit: window scope helpers that need no DB ──
ok_check('heavy limit constant is positive',   API_HEAVY_RATE_LIMIT_PER_MINUTE > 0 && API_HEAVY_RATE_LIMIT_PER_MINUTE < API_RATE_LIMIT_PER_MINUTE, true, $failures, $total);
ok_check('dashboard is a heavy route',         isHeavyApiRoute('dashboard', ['api', 'v2', 'dashboard']), true, $failures, $total);
ok_check('export segment is a heavy route',    isHeavyApiRoute('purchase', ['api', 'v2', 'purchase', 'export']), true, $failures, $total);
ok_check('master route is not heavy',          isHeavyApiRoute('master', ['api', 'v2', 'master']), false, $failures, $total);

// ── Session (R2-BE-47): the device-session rule on the row read by fetchAuthState() ──
$live = ['token_version' => 2, 'sess_id' => 's1', 'sess_token_version' => 2, 'sess_revoked_at' => null, 'sess_not_expired' => 1];
ok_check('live session with same token_version is allowed', sessionStateAllowsRequest($live, ['sid' => 's1']), true, $failures, $total);
ok_check('revoked session is rejected', sessionStateAllowsRequest(array_merge($live, ['sess_revoked_at' => '2026-12-25 10:00:00']), ['sid' => 's1']), false, $failures, $total);
ok_check('session of an older token_version is rejected', sessionStateAllowsRequest(array_merge($live, ['sess_token_version' => 1]), ['sid' => 's1']), false, $failures, $total);
ok_check('missing session row is rejected', sessionStateAllowsRequest(array_merge($live, ['sess_id' => null]), ['sid' => 's1']), false, $failures, $total);
ok_check('token without sid is not checked here', sessionStateAllowsRequest($live, []), true, $failures, $total);

// ── DB-backed checks: skipped here ──
skip_check('consumeRateLimit counts atomically under parallel requests', 'needs MySQL with rate_limit_counter', $skipped);
skip_check('consumeRateLimit resets on a new window',                    'needs MySQL with rate_limit_counter', $skipped);
skip_check('verifyAndConsumeOtp rejects a reused code',                  'needs MySQL with otp_codes', $skipped);
skip_check('applyDualApproval blocks self-approval',                     'needs MySQL with finance tables (see tests/security/DualApprovalTest.php)', $skipped);

echo PHP_EOL . ($total - $failures) . "/$total passed, $skipped skipped (DB)" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
