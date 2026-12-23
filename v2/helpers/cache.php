<?php

// BE-DSH-01: cache lintas request lewat Redis. Hanya dipakai kalau REDIS_HOST diisi dan ekstensi
// phpredis terpasang. Kalau tidak, semua fungsi di sini no-op dan request jalan seperti biasa.
// Redis Aluria di server 1 berjalan di 127.0.0.1:6380 dengan password (lihat docs/migrations/ dan
// deploy/). Cache tidak dipakai untuk data yang harus akurat (saldo, approval): hanya agregat dashboard.

function appCache(): ?Redis {
    static $client = null;
    static $tried  = false;
    if ($tried) return $client;
    $tried = true;

    $host = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '';
    if ($host === '' || !extension_loaded('redis')) return null;

    try {
        $redis = new Redis();
        $port  = (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379);
        if (!$redis->connect($host, $port, 1.0)) return null;
        $password = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';
        if ($password !== '' && !$redis->auth($password)) return null;
        $redis->setOption(Redis::OPT_READ_TIMEOUT, 1.0);
        $client = $redis;
    } catch (Throwable $e) {
        error_log('[cache] redis unavailable: ' . $e->getMessage());
        $client = null;
    }
    return $client;
}

const APP_CACHE_PREFIX = 'aluria:';

function cacheGet(string $key) {
    $redis = appCache();
    if (!$redis) return null;
    try {
        $raw = $redis->get(APP_CACHE_PREFIX . $key);
        return $raw === false ? null : json_decode($raw, true);
    } catch (Throwable $e) {
        return null;
    }
}

function cacheSet(string $key, $value, int $ttl_seconds): void {
    $redis = appCache();
    if (!$redis) return;
    try {
        $redis->setex(APP_CACHE_PREFIX . $key, $ttl_seconds, json_encode($value, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        // Cache gagal ditulis tidak boleh menggagalkan request.
    }
}
