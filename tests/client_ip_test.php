<?php
/**
 * Regression test for BE-CORE-07: a client must not be able to choose its own IP
 * by prepending entries to X-Forwarded-For when the request came through a proxy.
 *
 * Run: php tests/client_ip_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/v2/helpers/client_ip.php';

$loopback = parseTrustedProxies('127.0.0.1,::1');

$cases = [
    'direct client, no XFF'                        => ['203.0.113.7', '', $loopback, '203.0.113.7'],
    'direct client sends spoofed XFF (ignored)'    => ['203.0.113.7', '1.2.3.4', $loopback, '203.0.113.7'],
    'nginx append, single real client'             => ['127.0.0.1', '198.51.100.9', $loopback, '198.51.100.9'],
    'attacker prepends fake IP (the bug)'          => ['127.0.0.1', '1.2.3.4, 198.51.100.9', $loopback, '198.51.100.9'],
    'rotating fake IPs give the same real client'  => ['127.0.0.1', '1.2.3.5, 198.51.100.9', $loopback, '198.51.100.9'],
    'two proxies, both trusted, client in middle'  => ['10.0.0.2', '9.9.9.9, 198.51.100.9, 10.0.0.1', parseTrustedProxies('127.0.0.1,::1,10.0.0.1,10.0.0.2'), '198.51.100.9'],
    'IPv6 client behind loopback proxy'            => ['::1', '2001:db8::1', $loopback, '2001:db8::1'],
    'IPv6 spelled differently, normalized'         => ['::1', '2001:0db8:0000::0001', $loopback, '2001:db8::1'],
    'trusted list in long IPv6 form still matches' => ['::1', '198.51.100.9', parseTrustedProxies('0:0:0:0:0:0:0:1'), '198.51.100.9'],
    'empty XFF from proxy falls back to proxy'     => ['127.0.0.1', '', $loopback, '127.0.0.1'],
    'garbage left of the client is ignored'        => ['127.0.0.1', 'evil, 198.51.100.9', $loopback, '198.51.100.9'],
    'garbage between trusted hops fails closed'    => ['10.0.0.1', '198.51.100.9, junk, 10.0.0.1', parseTrustedProxies('127.0.0.1,10.0.0.1'), '10.0.0.1'],
    'garbage entry at the right end fails closed'  => ['127.0.0.1', '198.51.100.9, not-an-ip', $loopback, '127.0.0.1'],
    'all hops trusted falls back to proxy'         => ['127.0.0.1', '127.0.0.1', $loopback, '127.0.0.1'],
    'empty REMOTE_ADDR'                            => ['', '1.2.3.4', $loopback, ''],
];

$failed = 0;
foreach ($cases as $name => [$remote, $xff, $trusted, $expected]) {
    $actual = resolveClientIP($remote, $xff, $trusted);
    if ($actual !== $expected) {
        $failed++;
        echo "FAIL: $name (expected '$expected', got '$actual')\n";
    } else {
        echo "ok:   $name\n";
    }
}

// parseTrustedProxies must drop junk and keep canonical IPv6.
$parsed = parseTrustedProxies(' 10.0.0.1 , not-an-ip, 0:0:0:0:0:0:0:1 ,, ');
if ($parsed !== ['10.0.0.1', '::1']) {
    $failed++;
    echo 'FAIL: parseTrustedProxies (got ' . json_encode($parsed) . ")\n";
} else {
    echo "ok:   parseTrustedProxies drops junk, canonicalizes\n";
}

$total = count($cases) + 1;
echo "\n" . ($total - $failed) . "/$total passed\n";
exit($failed === 0 ? 0 : 1);
