<?php
/**
 * Regression test for BE-CORE-15: v2 tokens must be bound to this API (iss, aud, jti)
 * and verified through firebase/php-jwt. Tokens without those claims, tampered tokens,
 * alg=none, and expired tokens must be rejected.
 *
 * Run: php tests/jwt_claims_test.php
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

use Firebase\JWT\JWT as FirebaseJWT;

$failures = 0;
$passes   = 0;

function expectRejected(string $name, string $token, string $expectedMessage, bool $allowRefresh = false): void {
    global $failures, $passes;
    try {
        JWT::decode($token, $allowRefresh);
        $failures++;
        echo "FAIL  $name: token was accepted\n";
    } catch (Exception $e) {
        if ($e->getMessage() === $expectedMessage && $e->getCode() === 401) {
            $passes++;
            echo "ok    $name\n";
        } else {
            $failures++;
            echo "FAIL  $name: got '{$e->getMessage()}' ({$e->getCode()}), expected '$expectedMessage'\n";
        }
    }
}

function expectAccepted(string $name, string $token, bool $allowRefresh = false): void {
    global $failures, $passes;
    try {
        $claims = JWT::decode($token, $allowRefresh);
        $passes++;
        echo "ok    $name\n";
    } catch (Exception $e) {
        $failures++;
        echo "FAIL  $name: rejected with '{$e->getMessage()}'\n";
    }
}

// Build a token by hand, bypassing JWT::encode, so individual claims can be left out or changed.
function rawToken(array $claims, string $secret = JWT_SECRET): string {
    return FirebaseJWT::encode($claims, $secret, 'HS256');
}

function baseClaims(array $overrides = []): array {
    $now = time();
    return array_merge([
        'user_id' => 'u-1',
        'iss'     => JWT::ISSUER,
        'aud'     => APP_ID,
        'iat'     => $now,
        'nbf'     => $now,
        'exp'     => $now + 600,
        'jti'     => bin2hex(random_bytes(8)),
    ], $overrides);
}

// 1. Round trip through encode/decode.
$token = JWT::encode(['user_id' => 'u-1']);
expectAccepted('encode -> decode round trip', $token);
$claims = JWT::decode($token);
if (($claims['iss'] ?? '') === JWT::ISSUER && ($claims['aud'] ?? '') === APP_ID && strlen($claims['jti'] ?? '') === 32) {
    $passes++;
    echo "ok    encode sets iss, aud, jti\n";
} else {
    $failures++;
    echo "FAIL  encode did not set iss/aud/jti\n";
}

// 2. Signature and algorithm.
$tampered = $token;
$tampered[strlen($tampered) - 3] = $tampered[strlen($tampered) - 3] === 'A' ? 'B' : 'A';
expectRejected('tampered signature', $tampered, 'Invalid token signature');

$wrongSecret = rawToken(baseClaims(), str_repeat('x', 40));
expectRejected('signed with another secret', $wrongSecret, 'Invalid token signature');

// Legacy secret + otherwise valid v2 claims: the secret split must stop this.
$legacySigned = rawToken(baseClaims(), str_repeat('L', 40));
expectRejected('valid v2 claims signed with legacy secret', $legacySigned, 'Invalid token signature');

$noneHeader = rtrim(strtr(base64_encode(json_encode(['alg' => 'none', 'typ' => 'JWT'])), '+/', '-_'), '=');
$noneBody   = rtrim(strtr(base64_encode(json_encode(baseClaims())), '+/', '-_'), '=');
expectRejected('alg none', "$noneHeader.$noneBody.", 'Invalid token');

expectRejected('malformed (two segments)', 'abc.def', 'Invalid token format');

// 3. Claims that bind the token to this API.
$legacyStyle = rawToken(['user_id' => 'u-1', 'iat' => time(), 'exp' => time() + 600]);
expectRejected('legacy token without iss/aud/jti', $legacyStyle, 'Invalid token issuer');

expectRejected('wrong issuer', rawToken(baseClaims(['iss' => 'legacy-auth'])), 'Invalid token issuer');

expectRejected('wrong audience', rawToken(baseClaims(['aud' => 'other-app'])), 'Invalid token audience');

$noJti = baseClaims();
unset($noJti['jti']);
expectRejected('missing jti', rawToken($noJti), 'Malformed token payload');

// 4. Time claims.
expectRejected('expired beyond leeway', rawToken(baseClaims(['exp' => time() - 120])), 'Token expired');

expectAccepted('expired within 30s leeway', rawToken(baseClaims(['exp' => time() - 10])));

expectRejected('nbf in the future', rawToken(baseClaims(['nbf' => time() + 300])), 'Invalid token');

// 5. Refresh vs access tokens.
$refresh = rawToken(baseClaims(['type' => 'refresh']));
expectRejected('refresh token used as access', $refresh, 'Cannot use refresh token as access token');
expectAccepted('refresh token accepted when refresh is expected', $refresh, true);

$access = JWT::encode(['user_id' => 'u-1']);
expectRejected('access token where refresh is expected', $access, 'Expected a refresh token', true);

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
