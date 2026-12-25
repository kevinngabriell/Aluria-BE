<?php
// httpOnly access-token cookie (D12). Contract, shared with the FE (FE-C1):
//   name      AUTH_COOKIE_NAME (aluria_token)
//   flags     HttpOnly always; Secure unless APP_ENV=development; SameSite = AUTH_COOKIE_SAMESITE (default Lax)
//   path      /
//   domain    AUTH_COOKIE_DOMAIN when set, otherwise host-only (the API host)
//   set by    login (and any endpoint that issues a token)
//   cleared   logout, and whenever requireAuth() rejects the session (401)
// The FE does not read the cookie; it sends it with credentials: 'include'.

require_once __DIR__ . '/../config.php';

/** Options for setcookie(). $expires_at is a Unix timestamp; a past value deletes the cookie. */
function authCookieOptions(int $expires_at): array {
    $options = [
        'expires'  => $expires_at,
        'path'     => '/',
        'secure'   => APP_ENV !== 'development',
        'httponly' => true,
        'samesite' => AUTH_COOKIE_SAMESITE,
    ];
    if (AUTH_COOKIE_DOMAIN !== '') {
        $options['domain'] = AUTH_COOKIE_DOMAIN;
    }
    return $options;
}

/** Sets the access token cookie. A no-op when headers were already sent (CLI, tests). */
function setAuthCookie(string $token, int $ttl_seconds): void {
    if (headers_sent()) {
        return;
    }
    setcookie(AUTH_COOKIE_NAME, $token, authCookieOptions(time() + $ttl_seconds));
    $_COOKIE[AUTH_COOKIE_NAME] = $token;
}

/** Clears the access token cookie on the client. Sends the header even when the cookie is absent in this request. */
function clearAuthCookie(): void {
    if (headers_sent()) {
        return;
    }
    setcookie(AUTH_COOKIE_NAME, '', authCookieOptions(time() - 3600));
    unset($_COOKIE[AUTH_COOKIE_NAME]);
}
