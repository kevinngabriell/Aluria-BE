<?php
/**
 * Regression test for BE-CORE-33: issued tokens carry the standard `sub` claim equal to
 * user_id, so `sub` and `user_id` agree and audit `*_by` columns hold one identity.
 *
 * currentActorId() (general.php) is not loaded here because general.php needs the DB.
 * Its logic is the single line `sub ?? user_id`, checked below against the same rule.
 *
 * Run: php tests/actor_identity_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ENV', 'development');
define('APP_ID', 'test-app');
define('DB_USER', 'test-user');          // config.php fail-fast (BE-CORE-31); no DB is used here
define('CORE_SCHEMA', 'test_core');
define('APP_SCHEMA', 'test_app');
define('JWT_SECRET', str_repeat('s', 40));
define('OTP_PEPPER', 'test-pepper-value');

require dirname(__DIR__) . '/v2/helpers/jwt.php';

$failures = 0;
$passes   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "ok    $name\n";
    } else {
        $failures++;
        echo "FAIL  $name" . ($detail !== '' ? ": $detail" : '') . "\n";
    }
}

// Same rule as currentActorId() in v2/general.php.
function actorIdRule(array $authUser): ?string {
    $id = $authUser['sub'] ?? $authUser['user_id'] ?? null;
    return $id === null ? null : (string)$id;
}

$userId = '0b7e5c3a-1111-4a2b-9c3d-222233334444';
$token  = JWT::encode([
    'user_id'  => $userId,
    'username' => 'someone@example.test',
    'app_id'   => 'test-app',
]);
$claims = JWT::decode($token);

check('issued token has sub', isset($claims['sub']));
check('sub equals user_id', ($claims['sub'] ?? null) === $userId, var_export($claims['sub'] ?? null, true));
check('username claim is still present (log use)', ($claims['username'] ?? null) === 'someone@example.test');
check('actor id resolves to user_id', actorIdRule($claims) === $userId);

// Old tokens issued before this change have no sub: the rule must fall back to user_id.
$legacy = JWT::decode(JWT::encode(['user_id' => $userId]));
unset($legacy['sub']);
check('legacy token without sub falls back to user_id', actorIdRule($legacy) === $userId);

// An explicit sub from the caller is kept, not overwritten.
$explicit = JWT::decode(JWT::encode(['user_id' => $userId, 'sub' => 'custom-sub']));
check('explicit sub is not overwritten', ($explicit['sub'] ?? null) === 'custom-sub');

check('no identity gives null, not empty string', actorIdRule([]) === null);

echo "\n$passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
