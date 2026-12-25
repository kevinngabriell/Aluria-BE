<?php
// Tes kartu stok (FE-69) terhadap MySQL sungguhan. Membuat skema <nama>_test sendiri, mengisinya dengan
// fixture kecil, lalu menghapus skema itu lagi. Tidak menyentuh data lain di server.
// Run: php tests/stock_card_db_test.php   (exit 0 = lulus atau dilewati)
//
// Koneksi: env TEST_DB_HOST/PORT/USER/PASS bila ada, bila tidak memakai DB_* dari .env (DB dev).
// Nama skema (TEST_DB_SCHEMA, default aluria_stockcard_test) HARUS berakhiran _test, atau tes berhenti.
// REQUIRE_DB_TESTS=1 mengubah SKIP menjadi FAIL.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/pagination.php';
require_once __DIR__ . '/../helpers/stock_card.php';

$require_db = getenv('REQUIRE_DB_TESTS') === '1';

function stockCardTestEnvFile(string $path): array {
    $out = [];
    if (!is_file($path)) return $out;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $m)) {
            $v = $m[2];
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[0] === substr($v, -1)) $v = substr($v, 1, -1);
            $out[$m[1]] = $v;
        }
    }
    return $out;
}

$dotenv = stockCardTestEnvFile(__DIR__ . '/../.env');
$host   = getenv('TEST_DB_HOST') ?: ($dotenv['DB_HOST'] ?? '127.0.0.1');
$port   = (int)(getenv('TEST_DB_PORT') ?: ($dotenv['DB_PORT'] ?? 3306));
$user   = getenv('TEST_DB_USER') ?: ($dotenv['DB_USER'] ?? 'root');
$pass   = getenv('TEST_DB_PASS') !== false ? getenv('TEST_DB_PASS') : ($dotenv['DB_PASS'] ?? '');
$schema = getenv('TEST_DB_SCHEMA') ?: 'aluria_stockcard_test';

if (!preg_match('/^[a-z0-9_]+_test$/', $schema)) {
    echo "FAIL: nama skema '$schema' harus berakhiran _test (tes ini membuat dan menghapus skema)" . PHP_EOL;
    exit(1);
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @mysqli_connect($host, $user, $pass, '', $port);
if (!$conn) {
    echo ($require_db ? 'FAIL' : 'SKIP') . ": MySQL tidak bisa dihubungi di $host:$port" . PHP_EOL;
    exit($require_db ? 1 : 0);
}

$failures = 0;
$total    = 0;
function check(string $name, $actual, $expected, int &$failures, int &$total): void {
    $total++;
    $ok = is_float($expected) ? abs((float)$actual - $expected) < 0.0005 : $actual === $expected;
    if ($ok) {
        echo "ok:   $name" . PHP_EOL;
    } else {
        $failures++;
        echo "FAIL: $name (dapat " . var_export($actual, true) . ", harus " . var_export($expected, true) . ")" . PHP_EOL;
    }
}

// ── Skema dan fixture ──────────────────────────────────────────────────────────
mysqli_query($conn, "DROP SCHEMA IF EXISTS $schema");
mysqli_query($conn, "CREATE SCHEMA $schema");
$ddl = [
    "CREATE TABLE $schema.warehouse_lot (
        id VARCHAR(50) PRIMARY KEY, company_id VARCHAR(50) NOT NULL, product_id VARCHAR(50) NOT NULL,
        beginning_balance DECIMAL(15,3) NOT NULL, deleted_at DATETIME NULL)",
    "CREATE TABLE $schema.warehouse_transaction (
        id VARCHAR(50) PRIMARY KEY, company_id VARCHAR(50) NOT NULL, transaction_date DATE NOT NULL,
        transaction_type ENUM('stock_in','stock_out','adjustment','transfer') NOT NULL,
        notes VARCHAR(500) NULL, created_at DATETIME NOT NULL, deleted_at DATETIME NULL)",
    "CREATE TABLE $schema.warehouse_transaction_item (
        id VARCHAR(50) PRIMARY KEY, warehouse_transaction_id VARCHAR(50) NOT NULL,
        warehouse_lot_id VARCHAR(50) NOT NULL, product_id VARCHAR(50) NOT NULL,
        quantity DECIMAL(15,3) NOT NULL, notes VARCHAR(500) NULL, created_at DATETIME NOT NULL, deleted_at DATETIME NULL)",
];
foreach ($ddl as $sql) {
    if (!mysqli_query($conn, $sql)) {
        echo "FAIL: DDL gagal: " . mysqli_error($conn) . PHP_EOL;
        mysqli_query($conn, "DROP SCHEMA IF EXISTS $schema");
        exit(1);
    }
}

// Lot: L1 dan L2 untuk produk p1 (saldo awal 10 dan 0), L3 untuk produk p2 (saldo awal 99).
// L4 sudah dihapus dan tidak boleh ikut.
$seed = [
    "INSERT INTO $schema.warehouse_lot VALUES
        ('L1','co1','p1',10,NULL), ('L2','co1','p1',0,NULL), ('L3','co1','p2',99,NULL), ('L4','co1','p1',500,'2026-06-01 00:00:00')",
    // Transaksi p1 (urut tanggal):
    //   T1 stock_in +20 di L1                  -> saldo 30
    //   T2 stock_out 5 di L1 (disimpan positif) -> saldo 25
    //   T3 transfer L1 -10, L2 +10              -> saldo 15, lalu 25
    //   T4 adjustment L2 -3                     -> saldo 22
    //   T5 stock_out 4 di L2                    -> saldo 18
    // Yang harus diabaikan: T6 (dihapus, transaksi), item I9 yang dihapus di T1, dan T7 (produk p2).
    "INSERT INTO $schema.warehouse_transaction VALUES
        ('T1','co1','2026-07-01','stock_in',NULL,'2026-07-01 08:00:00',NULL),
        ('T2','co1','2026-07-02','stock_out','pengiriman','2026-07-02 08:00:00',NULL),
        ('T3','co1','2026-07-03','transfer',NULL,'2026-07-03 08:00:00',NULL),
        ('T4','co1','2026-07-04','adjustment','koreksi','2026-07-04 08:00:00',NULL),
        ('T5','co1','2026-07-05','stock_out',NULL,'2026-07-05 08:00:00',NULL),
        ('T6','co1','2026-07-01','stock_in',NULL,'2026-07-01 09:00:00','2026-07-01 10:00:00'),
        ('T7','co1','2026-07-02','stock_in',NULL,'2026-07-02 08:00:00',NULL)",
    "INSERT INTO $schema.warehouse_transaction_item VALUES
        ('I1','T1','L1','p1',20,'masuk awal','2026-07-01 08:00:00',NULL),
        ('I2','T2','L1','p1',5,NULL,'2026-07-02 08:00:00',NULL),
        ('I3a','T3','L1','p1',-10,NULL,'2026-07-03 08:00:00',NULL),
        ('I3b','T3','L2','p1',10,NULL,'2026-07-03 08:01:00',NULL),
        ('I4','T4','L2','p1',-3,NULL,'2026-07-04 08:00:00',NULL),
        ('I5','T5','L2','p1',4,NULL,'2026-07-05 08:00:00',NULL),
        ('I9','T1','L1','p1',50,NULL,'2026-07-01 08:00:01','2026-07-01 09:00:00'),
        ('I6','T6','L1','p1',100,NULL,'2026-07-01 09:00:00',NULL),
        ('I7','T7','L3','p2',1,NULL,'2026-07-02 08:00:00',NULL)",
];
foreach ($seed as $sql) {
    if (!mysqli_query($conn, $sql)) {
        echo "FAIL: fixture gagal: " . mysqli_error($conn) . PHP_EOL;
        mysqli_query($conn, "DROP SCHEMA IF EXISTS $schema");
        exit(1);
    }
}

$all = ['limit' => 500];
try {
    // ── Produk p1, seluruh riwayat ───────────────────────────────────────────
    $card = fetchStockCard($conn, $schema, 'co1', 'p1', null, stockCardPaging($all));
    $s = $card['summary'];
    check('p1: total baris item 6 (T6, I9, dan produk lain diabaikan)', $card['total'], 6, $failures, $total);
    check('p1: saldo awal = 10 + 0 (lot dihapus L4 tidak ikut)', (float)$s['starting_balance'], 10.0, $failures, $total);
    check('p1: total masuk = 20 + 10', (float)$s['total_masuk'], 30.0, $failures, $total);
    check('p1: total keluar = 5 + 10 + 3 + 4', (float)$s['total_keluar'], 22.0, $failures, $total);
    check('p1: saldo akhir = 10 + 30 - 22', (float)$s['closing_balance'], 18.0, $failures, $total);

    $saldo = array_map(fn($r) => (float)$r['saldo'], $card['rows']);
    check('p1: saldo berjalan per baris 30,25,15,25,22,18',
        $saldo, [30.0, 25.0, 15.0, 25.0, 22.0, 18.0], $failures, $total);
    check('p1: kaki transfer sumber masuk sebagai keluar (bukan dihitung dua kali)',
        [(float)$card['rows'][2]['masuk'], (float)$card['rows'][2]['keluar']], [0.0, 10.0], $failures, $total);
    check('p1: kaki transfer tujuan masuk, tidak keluar',
        [(float)$card['rows'][3]['masuk'], (float)$card['rows'][3]['keluar']], [10.0, 0.0], $failures, $total);
    check('p1: catatan item dipakai bila ada', $card['rows'][0]['item_notes'], 'masuk awal', $failures, $total);
    check('p1: urut tanggal naik', $card['rows'][5]['transaction_date'], '2026-07-05', $failures, $total);

    // ── Paging: saldo halaman 2 dan 3 harus tetap dari awal riwayat ──────────
    $p2 = fetchStockCard($conn, $schema, 'co1', 'p1', null, stockCardPaging(['limit' => 2, 'page' => 2]));
    check('paging: halaman 2 berisi dua baris', count($p2['rows']), 2, $failures, $total);
    check('paging: saldo halaman 2 tetap 15 dan 25 (window atas seluruh riwayat)',
        [(float)$p2['rows'][0]['saldo'], (float)$p2['rows'][1]['saldo']], [15.0, 25.0], $failures, $total);
    check('paging: total tetap 6 di halaman 2', $p2['total'], 6, $failures, $total);
    $p3 = fetchStockCard($conn, $schema, 'co1', 'p1', null, stockCardPaging(['limit' => 2, 'page' => 3]));
    check('paging: saldo halaman 3 berakhir di 18', (float)$p3['rows'][1]['saldo'], 18.0, $failures, $total);
    $pbeyond = fetchStockCard($conn, $schema, 'co1', 'p1', null, stockCardPaging(['limit' => 2, 'page' => 9]));
    check('paging: halaman di luar jangkauan kosong, ringkasan tetap', [count($pbeyond['rows']), (float)$pbeyond['summary']['closing_balance']], [0, 18.0], $failures, $total);

    // ── Satu lot (L1): saldo awal lot itu saja ───────────────────────────────
    $l1 = fetchStockCard($conn, $schema, 'co1', 'p1', 'L1', stockCardPaging($all));
    check('lot L1: tiga baris (T1, T2, kaki sumber T3)', $l1['total'], 3, $failures, $total);
    check('lot L1: saldo berjalan 30, 25, 15', array_map(fn($r) => (float)$r['saldo'], $l1['rows']), [30.0, 25.0, 15.0], $failures, $total);
    check('lot L1: saldo akhir = 10 + 20 - 5 - 10 = 15', (float)$l1['summary']['closing_balance'], 15.0, $failures, $total);

    // ── Produk lain: tidak tercampur ─────────────────────────────────────────
    $p2prod = fetchStockCard($conn, $schema, 'co1', 'p2', null, stockCardPaging($all));
    check('p2: satu baris, saldo awal 99 + masuk 1 = 100', [$p2prod['total'], (float)$p2prod['summary']['closing_balance']], [1, 100.0], $failures, $total);

    // ── Produk tanpa riwayat ─────────────────────────────────────────────────
    $none = fetchStockCard($conn, $schema, 'co1', 'p9', null, stockCardPaging($all));
    check('p9: tanpa riwayat dan saldo nol', [$none['total'], (float)$none['summary']['closing_balance']], [0, 0.0], $failures, $total);

    // ── Batas paging ─────────────────────────────────────────────────────────
    $capped = stockCardPaging(['limit' => 'all']);
    check('limit=all diperlakukan sebagai 500 (bukan 5000)', $capped['limit'], STOCK_CARD_MAX_PAGE_SIZE, $failures, $total);
    check('limit melebihi 500 dibatasi 500', stockCardPaging(['limit' => 9999])['limit'], STOCK_CARD_MAX_PAGE_SIZE, $failures, $total);
    check('limit kosong memakai 50', stockCardPaging([])['limit'], STOCK_CARD_DEFAULT_PAGE_SIZE, $failures, $total);
} catch (Throwable $e) {
    $failures++;
    echo 'FAIL: pengecualian: ' . $e->getMessage() . PHP_EOL;
} finally {
    mysqli_query($conn, "DROP SCHEMA IF EXISTS $schema");
}

echo PHP_EOL . ($failures === 0 ? "PASS" : "FAIL") . ": $total cek, $failures gagal" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
