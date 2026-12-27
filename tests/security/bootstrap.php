<?php
/**
 * PHPUnit bootstrap for the security suite (BE-CORE-24).
 *
 * Sets the environment that v2/config.php expects BEFORE loading it, so the helpers under
 * test run exactly as they do in production, but against throwaway values.
 *
 * DB settings for the DB-backed tests: TEST_DB_HOST, TEST_DB_PORT, TEST_DB_USER, TEST_DB_PASS
 * (defaults: 127.0.0.1:3306, user root, empty password). The suite only ever writes to the
 * schemas movira_core_test and aluria_test, which are dropped and recreated per test class.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

define('TEST_DB_HOST', getenv('TEST_DB_HOST') ?: '127.0.0.1');
define('TEST_DB_PORT', (int)(getenv('TEST_DB_PORT') ?: 3306));
define('TEST_DB_USER', getenv('TEST_DB_USER') ?: 'root');
define('TEST_DB_PASS', getenv('TEST_DB_PASS') ?: '');
define('TEST_CORE_SCHEMA', 'movira_core_test');
define('TEST_APP_SCHEMA', 'aluria_test');

// Test-only values. Never point these at a real environment.
// DB_* are also set for the child PHP processes that run the real endpoints (RegistrationFlowTest),
// which read them the same way as production does.
$testEnv = [
    'APP_ENV'                      => 'test',
    'APP_ID'                       => 'test-app',
    'CORE_SCHEMA'                  => TEST_CORE_SCHEMA,
    'APP_SCHEMA'                   => TEST_APP_SCHEMA,
    'DB_HOST'                      => TEST_DB_HOST,
    'DB_PORT'                      => (string)TEST_DB_PORT,
    'DB_USER'                      => TEST_DB_USER,  // required by config.php (BE-CORE-31)
    'DB_PASS'                      => TEST_DB_PASS,
    'JWT_SECRET_V2'                => 'test-jwt-secret-0123456789abcdef0123456789',
    'OTP_PEPPER'                   => 'test-otp-pepper-0123456789abcdef',
    'REGISTRATION_DEFAULT_ROLE_NAME' => 'Staff',
    'SUMOPOD_WEBHOOK_SECRET'       => 'whsec_' . base64_encode(str_repeat('t', 24)),
];
foreach ($testEnv as $key => $value) {
    $_ENV[$key] = $value;
    putenv("$key=$value");
}
// The only environment the child endpoint processes get (RegistrationFlowTest). They do NOT inherit
// the shell: a developer who sourced v2/.env would otherwise pass SMTP, WhatsApp (WAHA) and S3
// credentials of a real environment into the tests.
define('TEST_ENDPOINT_ENV', $testEnv);
define('TEST_BE_ROOT', dirname(__DIR__, 2));

// A developer's shell may export OTP_DEFAULT_CODE. That would make every OTP a fixed code and
// break the OTP tests, so clear it. Clear the legacy secret too, so it cannot match JWT_SECRET_V2.
foreach (['OTP_DEFAULT_CODE', 'JWT_SECRET'] as $key) {
    unset($_ENV[$key]);
    putenv($key);
}

require dirname(__DIR__, 2) . '/v2/config.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/jwt.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/otp.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/auth_state.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/dual_approval.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/sumopod.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/sumopod_webhook.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/whatsapp.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/account_security.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/login_notice.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/file_keys.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/session.php';
require_once dirname(__DIR__, 2) . '/v2/helpers/approval_step_up.php';

// Loaded here, not by each test file: PHPUnit loads test files alphabetically, so a subclass
// file would otherwise be parsed before its parent class exists.
require_once __DIR__ . '/DbTestCase.php';
