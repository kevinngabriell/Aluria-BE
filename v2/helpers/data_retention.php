<?php
// Retensi data yang tidak perlu disimpan selamanya (R2-BE-121). Dipakai oleh scripts/purge_expired_data.php
// (cron harian) dan tests/purge_expired_data_db_test.php. Setiap tabel dihapus dalam batch kecil, supaya
// tidak mengunci tabel yang dipakai semua aplikasi terlalu lama (pola yang sama dengan purge_request_log.php).
//
// Aturan per tabel, cutoff = sekarang dikurangi N hari:
//   app_session            CORE  expires_at < cutoff, hanya baris APP_ID ini
//                                (sesi yang sudah lewat masa berlakunya tidak lolos cek sid lagi)
//   otp_codes              CORE  created_at < cutoff
//                                (tabel ini dipakai bersama aplikasi lain; baris lama tidak dipakai siapa pun)
//   approval_action_token  APP   expires_at < cutoff
//   notification_outbox    APP   created_at < cutoff AND status IN ('sent','failed')
//                                (pending dan processing tidak disentuh: masih menunggu worker)
//   notification_delivery  APP   created_at < cutoff AND status <> 'queued'
//                                AND tidak lagi dirujuk notification_outbox
//   notification           APP   created_at < cutoff AND tidak punya notification_delivery
//
// Urutan hapus: anak lebih dulu, lalu induk, supaya tidak ada baris yatim. Pemeriksaan NOT EXISTS / NOT IN
// menjaga agar baris yang masih dipakai worker WhatsApp tidak ikut terhapus.

/**
 * Daftar target retensi. $core dan $app adalah nama skema (CORE_SCHEMA dan APP_SCHEMA).
 *
 * @return array<int, array{label:string, table:string, where:string, params:array<int, string>}>
 */
function dataRetentionTargets(string $core, string $app, string $cutoff, string $app_id): array {
    return [
        [
            'label'  => "$core.app_session",
            'table'  => "$core.app_session",
            'where'  => 'expires_at < ? AND app_id = ?',
            'params' => [$cutoff, $app_id],
        ],
        [
            'label'  => "$core.otp_codes",
            'table'  => "$core.otp_codes",
            'where'  => 'created_at < ?',
            'params' => [$cutoff],
        ],
        [
            'label'  => "$app.approval_action_token",
            'table'  => "$app.approval_action_token",
            'where'  => 'expires_at < ?',
            'params' => [$cutoff],
        ],
        [
            'label'  => "$app.notification_outbox",
            'table'  => "$app.notification_outbox",
            'where'  => "created_at < ? AND status IN ('sent', 'failed')",
            'params' => [$cutoff],
        ],
        [
            'label'  => "$app.notification_delivery",
            'table'  => "$app.notification_delivery",
            'where'  => "created_at < ? AND status <> 'queued'
                         AND id NOT IN (SELECT delivery_id FROM $app.notification_outbox)",
            'params' => [$cutoff],
        ],
        [
            'label'  => "$app.notification",
            'table'  => "$app.notification",
            'where'  => "created_at < ?
                         AND NOT EXISTS (SELECT 1 FROM $app.notification_delivery d WHERE d.notification_id = notification.id)",
            'params' => [$cutoff],
        ],
    ];
}

/**
 * Hitung (dan bila $execute, hapus) baris yang lewat retensi. Mengembalikan cutoff dan jumlah per tabel:
 *   ['cutoff' => 'Y-m-d H:i:s', 'tables' => [label => ['matched' => int, 'deleted' => int]]]
 * Dry run (execute = false) hanya menghitung. Error SQL dilempar sebagai exception ke pemanggil.
 */
function purgeExpiredData(mysqli $conn, string $core, string $app, string $app_id, int $days, bool $execute, int $batch = 5000): array {
    $cutoff  = date('Y-m-d H:i:s', time() - $days * 86400);
    $report  = ['cutoff' => $cutoff, 'tables' => []];

    foreach (dataRetentionTargets($core, $app, $cutoff, $app_id) as $t) {
        // Tabel (atau tabel yang dirujuk subquery-nya) yang belum ada di server dilewati, bukan gagal.
        // Hanya error 1146 (table doesn't exist) yang dilewati; error lain tetap dilempar.
        try {
            $types = str_repeat('s', count($t['params']));

            $count_stmt = $conn->prepare("SELECT COUNT(*) FROM {$t['table']} WHERE {$t['where']}");
            $count_args = $t['params'];
            $count_stmt->bind_param($types, ...$count_args);
            $count_stmt->execute();
            $matched = (int)$count_stmt->get_result()->fetch_row()[0];
            $count_stmt->close();

            $deleted = 0;
            if ($execute && $matched > 0) {
                $del_stmt = $conn->prepare("DELETE FROM {$t['table']} WHERE {$t['where']} LIMIT $batch");
                do {
                    $del_args = $t['params'];
                    $del_stmt->bind_param($types, ...$del_args);
                    $del_stmt->execute();
                    $n = $del_stmt->affected_rows;
                    $deleted += $n;
                } while ($n === $batch);
                $del_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1146) throw $e;
            $report['tables'][$t['label']] = ['matched' => 0, 'deleted' => 0, 'skipped' => 'tabel belum ada'];
            continue;
        }

        $report['tables'][$t['label']] = ['matched' => $matched, 'deleted' => $deleted];
    }

    return $report;
}
