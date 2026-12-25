<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/auth_cookie.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use Firebase\JWT\JWT as FirebaseJWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;

// Thin wrapper over firebase/php-jwt. Adds the claim checks that make a token
// bound to this API: iss, aud (APP_ID), jti, exp. Tokens from other systems that
// share JWT_SECRET (legacy /auth, /user stack) carry no iss/aud and are rejected.
class JWT {
    public const ACCESS_TTL = 36000;  // 10 hours
    public const ISSUER     = 'aluria-api';

    private const ALG    = 'HS256';
    private const LEEWAY = 30;  // seconds of clock skew tolerated for exp/nbf/iat

    // Tokens are stateless. Revocation is enforced per request by requireAuth()
    // against app_user (account_status, token_version, company status); see helpers/auth_state.php.
    // jti is issued for traceability; it is not stored, so it does not revoke anything by itself.
    public static function encode(array $payload, int $expireSeconds = self::ACCESS_TTL): string {
        $now = time();

        // `sub` is the standard subject claim and always equals user_id, the only actor identity
        // stored in the DB (see currentActorId() in general.php). Set it here so every issuer
        // (login, SSO) gets it without repeating the line. BE-CORE-33.
        if (!isset($payload['sub']) && isset($payload['user_id'])) {
            $payload['sub'] = (string)$payload['user_id'];
        }

        $payload['iss'] = self::ISSUER;
        $payload['aud'] = APP_ID;
        $payload['iat'] = $now;
        $payload['nbf'] = $now;
        $payload['exp'] = $now + $expireSeconds;
        $payload['jti'] = bin2hex(random_bytes(16));

        return FirebaseJWT::encode($payload, JWT_SECRET, self::ALG);
    }

    public static function decode(string $token, bool $allowRefresh = false): array {
        if (substr_count($token, '.') !== 2) {
            throw new Exception('Invalid token format', 401);
        }

        FirebaseJWT::$leeway = self::LEEWAY;

        try {
            $decoded = FirebaseJWT::decode($token, new Key(JWT_SECRET, self::ALG));
        } catch (ExpiredException $e) {
            throw new Exception('Token expired', 401);
        } catch (SignatureInvalidException $e) {
            throw new Exception('Invalid token signature', 401);
        } catch (Throwable $e) {
            // Wrong alg, malformed segments, nbf/iat in the future, etc.
            throw new Exception('Invalid token', 401);
        }

        // Nested values are not used; round-trip to plain arrays for the existing callers.
        $payload = json_decode(json_encode($decoded), true);
        if (!is_array($payload)) {
            throw new Exception('Malformed token payload', 401);
        }

        if (($payload['iss'] ?? null) !== self::ISSUER) {
            throw new Exception('Invalid token issuer', 401);
        }
        if (($payload['aud'] ?? null) !== APP_ID) {
            throw new Exception('Invalid token audience', 401);
        }
        if (!isset($payload['exp']) || empty($payload['jti'])) {
            throw new Exception('Malformed token payload', 401);
        }

        $isRefresh = ($payload['type'] ?? '') === 'refresh';
        if ($allowRefresh && !$isRefresh) {
            throw new Exception('Expected a refresh token', 401);
        }
        if (!$allowRefresh && $isRefresh) {
            throw new Exception('Cannot use refresh token as access token', 401);
        }

        return $payload;
    }

    /**
     * Token of the current request. The httpOnly cookie (helpers/auth_cookie.php) is the browser path (D12).
     * A Bearer header is still accepted for non-browser clients; when both are sent, the header wins.
     */
    public static function fromRequest(): array {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($auth, 'Bearer ')) {
            return self::decode(substr($auth, 7));
        }
        $cookie = $_COOKIE[AUTH_COOKIE_NAME] ?? '';
        if (is_string($cookie) && $cookie !== '') {
            return self::decode($cookie);
        }
        throw new Exception('Authorization header missing or malformed', 401);
    }
}
