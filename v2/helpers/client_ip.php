<?php
/**
 * Client IP resolution for rate limits and audit logs (BE-CORE-07).
 *
 * X-Forwarded-For is only honoured when the direct peer (REMOTE_ADDR) is a trusted
 * proxy. Each proxy APPENDS the address it received the request from
 * (nginx: `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`), so the
 * chain is walked from the RIGHT and the first entry that is not a trusted proxy is
 * the real client. Entries further left were written by the client and are ignored.
 *
 * Pure functions, no DB access, so they can be tested in isolation
 * (tests/client_ip_test.php).
 */

/** Canonical textual form of an IPv4/IPv6 address, or null if it is not an IP. */
function normalizeIPAddress(string $ip): ?string {
    $packed = @inet_pton(trim($ip));
    if ($packed === false) return null;
    return inet_ntop($packed);
}

/** Parse a comma-separated list such as "127.0.0.1,::1" into canonical IPs. */
function parseTrustedProxies(string $csv): array {
    $list = [];
    foreach (explode(',', $csv) as $entry) {
        $norm = normalizeIPAddress($entry);
        if ($norm !== null) $list[] = $norm;
    }
    return array_values(array_unique($list));
}

/**
 * @param string   $remote_addr     $_SERVER['REMOTE_ADDR']
 * @param string   $xff             $_SERVER['HTTP_X_FORWARDED_FOR'] (may be '')
 * @param string[] $trusted_proxies canonical IPs from parseTrustedProxies()
 */
function resolveClientIP(string $remote_addr, string $xff, array $trusted_proxies): string {
    $peer = normalizeIPAddress($remote_addr);
    if ($peer === null || !in_array($peer, $trusted_proxies, true)) {
        return $remote_addr;   // direct connection: the header is not trustworthy
    }
    if (trim($xff) === '') {
        return $remote_addr;
    }

    $hops = array_map('trim', explode(',', $xff));
    for ($i = count($hops) - 1; $i >= 0; $i--) {
        $hop = normalizeIPAddress($hops[$i]);
        if ($hop === null) {
            // Garbage inside the chain: do not guess which entry is the client.
            // Fall back to the proxy address, which fails closed (shared bucket, no bypass).
            break;
        }
        if (in_array($hop, $trusted_proxies, true)) {
            continue;          // another proxy hop, keep walking left
        }
        return $hop;
    }
    return $remote_addr;
}

/**
 * Trusted proxy list from the TRUSTED_PROXIES env var (comma-separated).
 * Default is loopback, which matches the local nginx -> PHP setup.
 * Set it in .env when there is any other hop in front of PHP (load balancer, CDN).
 */
function trustedProxies(): array {
    static $list = null;
    if ($list === null) {
        $csv  = $_ENV['TRUSTED_PROXIES'] ?? getenv('TRUSTED_PROXIES') ?: '127.0.0.1,::1';
        $list = parseTrustedProxies((string)$csv);
    }
    return $list;
}
