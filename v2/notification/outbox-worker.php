<?php

// Worker antrean WhatsApp (BE-NTF-02). Mengirim baris notification_outbox yang jatuh tempo lewat WAHA.
// Hanya CLI. Dari HTTP, skrip ini langsung menolak (nginx juga memblokirnya, lihat deploy/nginx).
//
// Crontab (dijalankan tiap menit, satu proses per waktu lewat flock):
//   * * * * * flock -n /tmp/notification_outbox.lock php /home/ubuntu/apps/erpAPI-dev/v2/notification/outbox-worker.php >> /var/log/notification_outbox.log 2>&1

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/notification.php';
require_once __DIR__ . '/../helpers/notification_outbox.php';

try {
    $conn   = getConn();
    $counts = runNotificationOutbox($conn, 50, 20);
    echo date('Y-m-d H:i:s') . ' outbox: ' . json_encode($counts) . "\n";
} catch (Throwable $e) {
    error_log('outbox-worker failed: ' . $e->getMessage());
    fwrite(STDERR, 'outbox-worker failed: ' . $e->getMessage() . "\n");
    exit(1);
}
