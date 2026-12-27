<?php
// Dummy settings for the CLI tests in this folder, so config.php loads without v2/.env (CI).
// APP_ENV=test also stops config.php from reading a developer's .env. No real credentials here.
foreach ([
    'APP_ENV'       => 'test',
    'APP_ID'        => 'test-app',
    'CORE_SCHEMA'   => 'core_test',
    'APP_SCHEMA'    => 'app_test',
    'JWT_SECRET_V2' => 'test-jwt-secret-0123456789abcdef0123456789',
    'OTP_PEPPER'    => 'test-otp-pepper-0123456789abcdef',
] as $key => $value) {
    $_ENV[$key] = $value;
    putenv("$key=$value");
}
