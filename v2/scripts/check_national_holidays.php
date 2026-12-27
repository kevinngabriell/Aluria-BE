<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Pengingat cron: pastikan libur nasional + cuti bersama tahun berikutnya sudah ada sebagai data global.
 * Tidak mengisi data sendiri (SKB tidak punya API); hanya memeriksa dan memberi sinyal.
 *
 * Membandingkan jumlah baris global aktif untuk tahun tersebut dengan file SKB di
 * scripts/data/national-holidays/skb-YYYY.json. Kalau belum lengkap, keluar dengan kode 2
 * (cron akan mengirim email/alert) dan menampilkan langkah impornya.
 *
 * Usage:
 *   php v2/scripts/check_national_holidays.php               # tahun depan
 *   php v2/scripts/check_national_holidays.php --year=2028
 *
 * Jadwal yang disarankan (1 Oktober, saat SKB tahun depan biasanya sudah terbit):
 *   0 8 1 10 * cd /path/to/Aluria-BE && php v2/scripts/check_national_holidays.php || echo "Libur nasional belum lengkap"
 *
 * Exit code: 0 = lengkap, 2 = belum lengkap / file SKB tidak ada, 1 = error koneksi.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/national_holiday_import.php';

$opts = getopt('', ['year::']);
$year = !empty($opts['year']) ? (int)$opts['year'] : ((int)date('Y') + 1);
$file = __DIR__ . '/data/national-holidays/skb-' . $year . '.json';

if (!is_file($file)) {
    echo "Belum ada file SKB untuk $year: $file\n";
    echo "Tambahkan file itu dari SKB resmi, lalu jalankan import_national_holidays.php --year=$year --apply\n";
    exit(2);
}

try {
    $loaded = loadNationalHolidayFile($file);
    $conn = getConn();
    $conn->select_db(APP_SCHEMA);
    $res = $conn->query("SELECT COUNT(*) FROM " . APP_SCHEMA . ".public_holiday
            WHERE company_id IS NULL AND deleted_at IS NULL AND YEAR(holiday_date) = $year");
    $count = (int)$res->fetch_row()[0];
} catch (Throwable $e) {
    fwrite(STDERR, "Gagal memeriksa: " . $e->getMessage() . "\n");
    exit(1);
}

$expected = count($loaded['rows']);
if ($count >= $expected) {
    echo "OK: libur global $year lengkap ($count/$expected).\n";
    exit(0);
}

echo "BELUM LENGKAP: libur global $year baru $count dari $expected.\n";
echo "Jalankan: php v2/scripts/import_national_holidays.php --year=$year --apply\n";
exit(2);
