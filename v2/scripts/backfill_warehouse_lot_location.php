<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * R2-FE-11: mengisi lokasi untuk lot lama yang bersaldo tetapi location_id-nya NULL.
 * Lot seperti ini dibuat oleh "Stok Masuk" sebelum form meminta lokasi. Surat Jalan hanya mengambil
 * stok dari lot yang berlokasi sama, jadi lot ini tidak pernah bisa dipakai.
 *
 * Default = DRY-RUN: hanya membaca dan mencetak daftar lot. Tidak ada tulisan ke database.
 * --apply  : mengisi location_id untuk setiap lot kandidat dalam satu transaksi, dan mencatat audit log.
 *            Meminta konfirmasi interaktif (ketik label target persis), seperti script FX.
 *
 * Lokasi tujuan wajib dipilih lewat --location. Skrip tidak menebak lokasi, karena lot yang salah
 * lokasi akan mengubah saldo per lokasi. Lot yang sudah punya lokasi, atau sudah dihapus, tidak disentuh.
 *
 * Usage:
 *   php v2/scripts/backfill_warehouse_lot_location.php --company=<company_id> [--location=<location_id>] [--apply] [--host=<db_host>]
 *
 * Tanpa --location, dry-run tetap jalan dan mencetak daftar lokasi aktif perusahaan untuk dipilih.
 * Target DB = DB_HOST + APP_SCHEMA dari .env (BE-CORE-20). --host overrides DB_HOST for this run.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php'; // fxConnect(), fxTargetLabel(), fxConfirmTarget()
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/general_journal.php'; // txBegin(), txCommit(), txRollback()
require_once __DIR__ . '/../helpers/uuid.php';

const BACKFILL_LOT_LOCATION_USERNAME = 'backfill-lot-location';

$opts        = getopt('', ['company:', 'location:', 'apply', 'host:']);
$company_id  = $opts['company'] ?? null;
$location_id = isset($opts['location']) ? trim((string)$opts['location']) : null;
$apply       = array_key_exists('apply', $opts);

if (!$company_id) {
    fwrite(STDERR, "Wajib --company=<company_id>.\n");
    exit(1);
}

$conn = fxConnect($opts['host'] ?? null);
echo 'Target DB: ' . fxTargetLabel($conn) . "\n";
echo 'Mode: ' . ($apply ? 'APPLY (menulis ke database)' : 'DRY-RUN (tanpa tulisan)') . "\n\n";

$cid = mysqli_real_escape_string($conn, $company_id);

// Lokasi aktif perusahaan, untuk dipilih.
$locations = [];
$res = mysqli_query($conn, "SELECT id, location_name FROM " . APP_SCHEMA . ".warehouse_location
    WHERE company_id = '$cid' AND deleted_at IS NULL ORDER BY location_name");
while ($row = mysqli_fetch_assoc($res)) $locations[$row['id']] = $row['location_name'];

echo "Lokasi aktif:\n";
foreach ($locations as $id => $name) echo "  $id  $name\n";
if (count($locations) === 0) {
    fwrite(STDERR, "Perusahaan ini belum punya lokasi aktif. Buat lokasi dulu.\n");
    exit(1);
}
echo "\n";

// Lot kandidat: bersaldo, belum dihapus, dan belum punya lokasi.
$res = mysqli_query($conn, "SELECT wl.id, wl.product_id, wl.lot_number, wl.lot_date, wl.expired_at, wl.end_balance, wl.unit_cost
    FROM " . APP_SCHEMA . ".warehouse_lot wl
    WHERE wl.company_id = '$cid' AND wl.deleted_at IS NULL AND wl.location_id IS NULL AND wl.end_balance > 0
    ORDER BY wl.product_id, wl.lot_date, wl.id");
$candidates = mysqli_fetch_all($res, MYSQLI_ASSOC);

echo 'Lot bersaldo tanpa lokasi: ' . count($candidates) . "\n";
foreach ($candidates as $lot) {
    echo sprintf("  %s  produk=%s  nomor_lot=%s  tgl_lot=%s  kedaluwarsa=%s  saldo=%s  unit_cost=%s\n",
        $lot['id'], $lot['product_id'], $lot['lot_number'] ?? '-', $lot['lot_date'],
        $lot['expired_at'] ?? '-', $lot['end_balance'], $lot['unit_cost'] ?? '-');
}
echo "\n";

if ($location_id === null || $location_id === '') {
    echo "Belum ada --location. Pilih salah satu id lokasi di atas, lalu jalankan lagi.\n";
    exit(0);
}
if (!isset($locations[$location_id])) {
    fwrite(STDERR, "--location $location_id bukan lokasi aktif perusahaan ini.\n");
    exit(1);
}
echo "Lokasi tujuan: {$locations[$location_id]} ($location_id)\n";
echo 'Lot yang akan diisi: ' . count($candidates) . "\n\n";

if (!$apply) {
    echo "DRY-RUN selesai. Jalankan lagi dengan --apply untuk menulis.\n";
    exit(0);
}
if (count($candidates) === 0) {
    echo "Tidak ada yang perlu diisi.\n";
    exit(0);
}

fxConfirmTarget($conn);

$loc_sql = mysqli_real_escape_string($conn, $location_id);
txBegin($conn);
try {
    foreach ($candidates as $lot) {
        $lot_id = $lot['id'];
        // Syarat WHERE dibuat ulang supaya lot yang berubah sejak dibaca tidak tertimpa.
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot
            SET location_id = '$loc_sql', updated_by = '" . BACKFILL_LOT_LOCATION_USERNAME . "', updated_at = NOW()
            WHERE id = '" . mysqli_real_escape_string($conn, $lot_id) . "' AND company_id = '$cid'
              AND location_id IS NULL AND deleted_at IS NULL");
        if (mysqli_affected_rows($conn) !== 1) {
            throw new RuntimeException("Lot $lot_id berubah saat diisi. Seluruh perubahan dibatalkan.");
        }
        insertAuditLog($conn, $company_id, 'warehouse_lot', $lot_id, 'updated', BACKFILL_LOT_LOCATION_USERNAME,
            'R2-FE-11: lokasi diisi lewat backfill (' . $location_id . ')');
    }
    txCommit($conn);
    echo 'Selesai: ' . count($candidates) . " lot diisi lokasinya.\n";
} catch (Throwable $e) {
    txRollback($conn);
    fwrite(STDERR, 'GAGAL, tidak ada yang ditulis: ' . $e->getMessage() . "\n");
    exit(1);
}
