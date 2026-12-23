<?php
use PHPUnit\Framework\TestCase;
use Firebase\JWT\JWT as FirebaseJWT;

/**
 * Scenario 1 (BE-CORE-24): JWT decode rejects every token that is not one this API issued.
 * Pure logic, no DB.
 */
class JwtTest extends TestCase {

    private static function b64url(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public function testFreshAccessTokenIsAccepted(): void {
        $token = JWT::encode(['sub' => 'user-1']);
        $claims = JWT::decode($token);

        $this->assertSame('user-1', $claims['sub']);
        $this->assertSame(JWT::ISSUER, $claims['iss']);
        $this->assertSame(APP_ID, $claims['aud']);
    }

    public function testTamperedPayloadIsRejected(): void {
        // Privilege escalation attempt: keep the signature, swap the payload.
        $token = JWT::encode(['sub' => 'user-1', 'role' => 'staff']);
        [$header, $payload, $signature] = explode('.', $token);

        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $claims['role'] = 'owner';
        $tampered = $header . '.' . self::b64url(json_encode($claims)) . '.' . $signature;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid token signature');
        JWT::decode($tampered);
    }

    public function testUnsignedAlgNoneTokenIsRejected(): void {
        $header = self::b64url(json_encode(['alg' => 'none', 'typ' => 'JWT']));
        $payload = self::b64url(json_encode([
            'sub' => 'user-1', 'iss' => JWT::ISSUER, 'aud' => APP_ID,
            'exp' => time() + 600, 'jti' => 'abc',
        ]));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid token');
        JWT::decode("$header.$payload.");
    }

    public function testTokenSignedWithSharedSecretButNoIssuerIsRejected(): void {
        // Legacy stack shares the secret family but its tokens carry no iss/aud.
        $legacy = FirebaseJWT::encode([
            'sub' => 'user-1', 'aud' => APP_ID, 'exp' => time() + 600, 'jti' => 'abc',
        ], JWT_SECRET, 'HS256');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid token issuer');
        JWT::decode($legacy);
    }

    public function testTokenForAnotherAudienceIsRejected(): void {
        $token = FirebaseJWT::encode([
            'sub' => 'user-1', 'iss' => JWT::ISSUER, 'aud' => 'other-app',
            'exp' => time() + 600, 'jti' => 'abc',
        ], JWT_SECRET, 'HS256');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid token audience');
        JWT::decode($token);
    }

    public function testExpiredTokenIsRejectedBeyondLeeway(): void {
        $token = JWT::encode(['sub' => 'user-1'], -120);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Token expired');
        JWT::decode($token);
    }

    public function testRefreshTokenCannotBeUsedAsAccessToken(): void {
        $refresh = JWT::encode(['sub' => 'user-1', 'type' => 'refresh'], 600);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot use refresh token as access token');
        JWT::decode($refresh);
    }

    public function testAccessTokenCannotBeUsedAsRefreshToken(): void {
        $access = JWT::encode(['sub' => 'user-1'], 600);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expected a refresh token');
        JWT::decode($access, true);
    }
}
