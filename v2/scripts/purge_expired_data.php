<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }

/**
 * R2-BE-121: retensi sesi, OTP, token persetujuan, dan notifikasi. Satu cron untuk semua tabel itu.
 * Aturan per tabel ada di helpers/data_retention.php.
 *
 * Dry run kecuali --execute. Default 90 hari.
 *
 *   php v2/scripts/purge_expired_data.php                 # hitung saja
 *   php v2/scripts/purge_expired_data.php --days=180      # hitung, retensi 180 hari
 *   php v2/scripts/purge_expired_data.php --execute       # hapus
 *
 * Jadwal harian (crontab www-data atau user deploy), misalnya:
 *   30 2 * * * php /home/ubuntu/apps/erpAPI-dev/v2/scripts/purge_expired_data.php --execute >> /var/log/purge_expired_data.log 2>&1
 * Jalankan setelah purge_request_log.php supaya tidak bersamaan.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/data_retention.php';

$days    = 90;
$execute = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--execute') {
        $execute = true;
    } elseif (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $days = (int)$m[1];
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}
if ($days < 1) {
    fwrite(STDERR, "--days must be at least 1\n");
    exit(2);
}

try {
    $conn   = getConn();
    $report = purgeExpiredData($conn, CORE_SCHEMA, APP_SCHEMA, APP_ID, $days, $execute);
} catch (Throwable $e) {
    fwrite(STDERR, 'Purge failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Cutoff: rows older than {$report['cutoff']} ($days days)\n";
foreach ($report['tables'] as $label => $counts) {
    if (isset($counts['skipped'])) {
        echo "  $label: dilewati ({$counts['skipped']})\n";
        continue;
    }
    $line = "  $label: {$counts['matched']} matched";
    if ($execute) {
        $line .= ", {$counts['deleted']} deleted";
    }
    echo $line . "\n";
}
if (!$execute) {
    echo "Dry run. Re-run with --execute to delete.\n";
    echo "Dry run menghitung tiap tabel sebelum anaknya dihapus, jadi angka notifikasi bisa lebih kecil\n";
    echo "dari hasil --execute (delivery yang ikut terhapus membebaskan notifikasi induknya).\n";
}
