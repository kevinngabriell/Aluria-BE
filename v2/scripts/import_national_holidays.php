<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Impor hari libur nasional + cuti bersama (SKB 3 Menteri) sebagai data GLOBAL.
 *
 * Default = DRY-RUN: tampilkan apa yang akan ditambahkan, tanpa tulis ke database.
 * --apply : tulis ke public_holiday (company_id NULL). Tanggal yang sudah ada dilewati.
 *
 * Usage:
 *   php v2/scripts/import_national_holidays.php --year=2027            # pakai scripts/data/national-holidays/skb-2027.json
 *   php v2/scripts/import_national_holidays.php --file=path/skb.json   # file lain dengan format yang sama
 *   php v2/scripts/import_national_holidays.php --year=2027 --apply
 *
 * Exit code: 0 = selesai, 1 = argumen/file tidak valid, 2 = gagal menulis.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/national_holiday_import.php';

const NATIONAL_HOLIDAY_IMPORT_USERNAME = 'import-national-holidays';

$opts  = getopt('', ['year::', 'file::', 'apply']);
$apply = array_key_exists('apply', $opts);

if (empty($opts['file']) && empty($opts['year'])) {
    fwrite(STDERR, "Pakai --year=YYYY atau --file=path.json\n");
    exit(1);
}

$file = !empty($opts['file'])
    ? $opts['file']
    : __DIR__ . '/data/national-holidays/skb-' . (int)$opts['year'] . '.json';

try {
    $loaded = loadNationalHolidayFile($file);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$year = $loaded['year'];
$rows = $loaded['rows'];
echo "File: $file\nTahun: $year, jumlah baris: " . count($rows) . "\n";

$conn = getConn();
$conn->select_db(APP_SCHEMA);

// Dry-run: cek dulu, tanpa tulisan. Yang sudah ada akan dilewati saat --apply.
if (!$apply) {
    $existing = [];
    $res = $conn->query("SELECT holiday_date FROM " . APP_SCHEMA . ".public_holiday
            WHERE company_id IS NULL AND deleted_at IS NULL AND YEAR(holiday_date) = $year");
    while ($r = $res->fetch_row()) { $existing[$r[0]] = true; }
    $todo = array_filter($rows, fn($r) => !isset($existing[$r['holiday_date']]));
    echo "DRY-RUN: akan menambah " . count($todo) . " libur global, lewati " . (count($rows) - count($todo)) . " yang sudah ada.\n";
    foreach ($todo as $r) { echo "  + {$r['holiday_date']}  {$r['label']}\n"; }
    echo "Jalankan dengan --apply untuk menulis.\n";
    exit(0);
}

try {
    $result = importNationalHolidays($conn, $year, $rows, NATIONAL_HOLIDAY_IMPORT_USERNAME);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "Gagal menulis: " . $e->getMessage() . "\n");
    exit(2);
}

echo "Selesai: {$result['inserted']} ditambahkan, " . count($result['skipped']) . " dilewati (sudah ada).\n";
exit(0);
