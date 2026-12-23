<?php

// BE-NTF-02: antrean WhatsApp. notifyNow() hanya menulis baris ke notification_outbox (migrasi v79).
// Worker (notification/outbox-worker.php, cron) yang memanggil WAHA. Klaim per baris memakai
// UPDATE ... WHERE status = 'pending', jadi beberapa worker tidak bisa mengirim baris yang sama.

require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/notification.php';

const OUTBOX_MAX_ATTEMPTS       = 5;
const OUTBOX_STALE_LOCK_MINUTES = 10;
const OUTBOX_BACKOFF_MINUTES    = [1, 5, 15, 60]; // jeda sebelum percobaan ke-2, 3, 4, 5

// Dipanggil dari notifyNow(). Satu baris per penerima WhatsApp.
function enqueueWhatsAppOutbox($conn, array $jobs): void {
    foreach ($jobs as $job) {
        $outbox_id = generateUUID();
        $payload   = json_encode([
            'recipient_name'     => $job['recipient_name'],
            'body'               => $job['body'],
            'type'               => $job['type'],
            'source_module'      => $job['source_module'],
            'source_document_id' => $job['source_document_id'],
            'username'           => $job['username'],
        ], JSON_UNESCAPED_UNICODE);

        mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".notification_outbox
                (id, company_id, notification_id, delivery_id, channel, recipient_user_id, recipient_phone, payload, status, attempts, next_attempt_at, created_by, created_at)
                VALUES (
                    '$outbox_id',
                    '" . mysqli_real_escape_string($conn, $job['company_id']) . "',
                    '" . mysqli_real_escape_string($conn, $job['notification_id']) . "',
                    '" . mysqli_real_escape_string($conn, $job['delivery_id']) . "',
                    'whatsapp',
                    '" . mysqli_real_escape_string($conn, $job['recipient_user_id']) . "',
                    '" . mysqli_real_escape_string($conn, $job['phone']) . "',
                    '" . mysqli_real_escape_string($conn, $payload) . "',
                    'pending', 0, NOW(),
                    '" . mysqli_real_escape_string($conn, $job['username']) . "',
                    NOW())");
    }
}

// Baris 'processing' yang terkunci lebih dari OUTBOX_STALE_LOCK_MINUTES (worker mati di tengah) dikembalikan.
function recoverStaleOutboxRows($conn): void {
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_outbox
            SET status = 'pending', locked_at = NULL
            WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL " . OUTBOX_STALE_LOCK_MINUTES . " MINUTE)");
}

function fetchDueOutboxRows($conn, int $limit): array {
    $result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".notification_outbox
            WHERE status = 'pending' AND next_attempt_at <= NOW()
            ORDER BY next_attempt_at ASC, created_at ASC LIMIT $limit");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// Klaim atomik. Mengembalikan baris yang sudah di-klaim, atau null kalau worker lain sudah mengambilnya.
function claimOutboxRow($conn, array $row): ?array {
    $id = mysqli_real_escape_string($conn, $row['id']);
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_outbox
            SET status = 'processing', locked_at = NOW(), attempts = attempts + 1
            WHERE id = '$id' AND status = 'pending'");
    if (mysqli_affected_rows($conn) !== 1) return null;
    $row['attempts'] = (int)$row['attempts'] + 1;
    return $row;
}

function setDeliveryStatus($conn, string $delivery_id, string $status, ?string $error, bool $set_sent_at): void {
    $delivery_sql = mysqli_real_escape_string($conn, $delivery_id);
    $error_sql    = $error === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, substr($error, 0, 1000)) . "'";
    $sent_at_sql  = $set_sent_at ? 'NOW()' : 'sent_at';
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_delivery
            SET status = '$status', error_message = $error_sql, sent_at = $sent_at_sql
            WHERE id = '$delivery_sql'");
}

// Mengirim satu baris yang sudah di-klaim. Kegagalan dijadwalkan ulang sampai OUTBOX_MAX_ATTEMPTS.
function processOutboxRow($conn, array $row): string {
    $id = mysqli_real_escape_string($conn, $row['id']);
    try {
        $payload = json_decode((string)$row['payload'], true) ?: [];
        $text    = 'Halo Bapak/Ibu' . (!empty($payload['recipient_name']) ? ' ' . $payload['recipient_name'] : '') . ",\n\n" . ($payload['body'] ?? '');

        if (($payload['type'] ?? '') === 'approval_pending') {
            $token = generateApprovalToken($conn, $row['company_id'], $row['notification_id'], $payload['source_module'], $payload['source_document_id'], $row['recipient_user_id'], $payload['username']);
            $text .= "\n\n" . rtrim(APPROVAL_BASE_URL, '/') . '/approve/' . $token;
        }

        $wa_result = sendWhatsAppText(buildWhatsAppChatId($row['recipient_phone']), $text);
        if (empty($wa_result['success'])) {
            throw new RuntimeException(substr(json_encode($wa_result), 0, 1000));
        }

        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_outbox
                SET status = 'sent', sent_at = NOW(), last_error = NULL, locked_at = NULL WHERE id = '$id'");
        setDeliveryStatus($conn, $row['delivery_id'], 'sent', null, true);
        return 'sent';
    } catch (Throwable $e) {
        $error = $e->getMessage();
        $attempt = (int)$row['attempts'];

        if ($attempt >= OUTBOX_MAX_ATTEMPTS) {
            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_outbox
                    SET status = 'failed', last_error = '" . mysqli_real_escape_string($conn, substr($error, 0, 1000)) . "', locked_at = NULL
                    WHERE id = '$id'");
            setDeliveryStatus($conn, $row['delivery_id'], 'failed', $error, false);
            return 'failed';
        }

        $backoff = OUTBOX_BACKOFF_MINUTES[min($attempt - 1, count(OUTBOX_BACKOFF_MINUTES) - 1)];
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".notification_outbox
                SET status = 'pending', last_error = '" . mysqli_real_escape_string($conn, substr($error, 0, 1000)) . "',
                    locked_at = NULL, next_attempt_at = DATE_ADD(NOW(), INTERVAL $backoff MINUTE)
                WHERE id = '$id'");
        setDeliveryStatus($conn, $row['delivery_id'], 'queued', $error, false);
        return 'retry';
    }
}

// Satu putaran worker: ambil baris jatuh tempo per batch sampai habis atau waktu habis.
function runNotificationOutbox($conn, int $budget_seconds = 50, int $batch_size = 20): array {
    $started = time();
    $counts  = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped_claimed' => 0];

    recoverStaleOutboxRows($conn);
    while (time() - $started < $budget_seconds) {
        $rows = fetchDueOutboxRows($conn, $batch_size);
        if (empty($rows)) break;

        foreach ($rows as $row) {
            $claimed = claimOutboxRow($conn, $row);
            if ($claimed === null) {
                $counts['skipped_claimed']++;
                continue;
            }
            $counts[processOutboxRow($conn, $claimed)]++;
        }
    }
    return $counts;
}
