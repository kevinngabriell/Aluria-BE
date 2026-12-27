<?php
/**
 * Regression test for BE-CORE-28: SSO exchange and the pushed-content client share moviraRequest().
 * Runs offline: the base URL points at a closed local port, so the transport error path is exercised.
 *
 * Run: php tests/movira_request_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// config.php refuses to start without these (BE-CORE-31).
$_ENV['APP_ENV']         = 'development';
$_ENV['JWT_SECRET']      = 'test-secret-test-secret-test-secret-00';
$_ENV['JWT_SECRET_V2']   = 'test-secret-v2-test-secret-v2-test-0001';
$_ENV['OTP_PEPPER']      = 'test-pepper';
$_ENV['CORE_SCHEMA']     = 'movira_core_test';
$_ENV['APP_SCHEMA']      = 'aluria_test';
$_ENV['APP_ID']          = 'test-app';
$_ENV['SSO_MOVIRA_API_URL'] = 'http://127.0.0.1:9';   // port 9 is closed: connection refused
$_ENV['SSO_CLIENT_ID']      = 'test-client';
$_ENV['SSO_CLIENT_SECRET']  = 'test-secret';

require_once dirname(__DIR__) . '/v2/helpers/movira_content_client.php';

$failures = 0;
$passes   = 0;
$check = function (bool $ok, string $label) use (&$failures, &$passes): void {
    if ($ok) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL: $label\n";
    }
};

$res = moviraRequest('POST', 'sso/exchange', [], ['code' => 'abc']);
$check($res['error'] === 'unreachable', 'closed port reports error=unreachable');
$check($res['http_code'] === 0 && $res['decoded'] === [], 'unreachable has no status or body');

$check(moviraTlsOptions()[CURLOPT_SSL_VERIFYPEER] === true, 'TLS peer verification is always on');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
