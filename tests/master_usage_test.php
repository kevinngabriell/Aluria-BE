<?php
/**
 * BE-MST-07: guard "master masih dipakai" terhadap MySQL sungguhan.
 * Run: TEST_DB_PORT=3306 php tests/master_usage_test.php   (exit 0 = all passed, 0 = skipped)
 *
 * Membuat schema aluria_master_usage_test sendiri dan menghapusnya di akhir. Tidak menyentuh
 * schema lain. Tanpa MySQL yang bisa dihubungi, tes dilewati (exit 0) dengan pesan SKIP, kecuali
 * REQUIRE_DB_TESTS=1 (CI): maka gagal (exit 1).
 *
 * Env yang dipakai (sama dengan tests/security/bootstrap.php): TEST_DB_HOST, TEST_DB_PORT,
 * TEST_DB_USER, TEST_DB_PASS.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$test_schema = 'aluria_master_usage_test';
$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('TEST_DB_PORT') ?: 3306);
$user = getenv('TEST_DB_USER') ?: 'root';
$pass = getenv('TEST_DB_PASS') ?: '';

// Probe koneksi sebelum config dimuat, supaya tanpa MySQL tesnya cukup SKIP.
mysqli_report(MYSQLI_REPORT_OFF);
$probe = @mysqli_connect($host, $user, $pass, '', $port);
if (!$probe) {
    // CI (REQUIRE_DB_TESTS=1) tidak boleh melewati tes ini diam-diam: database yang tidak ada adalah kegagalan.
    if (getenv('REQUIRE_DB_TESTS') === '1') {
        echo "FAIL: MySQL tidak bisa dihubungi di $host:$port (" . mysqli_connect_error() . "); REQUIRE_DB_TESTS=1\n";
        exit(1);
    }
    echo "SKIP: MySQL tidak bisa dihubungi di $host:$port (" . mysqli_connect_error() . ")\n";
    exit(0);
}
mysqli_close($probe);

// Env untuk config.php. APP_SCHEMA menunjuk ke schema tes.
$testEnv = [
    'APP_ENV'       => 'test',
    'APP_ID'        => 'test-app',
    'CORE_SCHEMA'   => 'movira_core_master_usage_test',
    'APP_SCHEMA'    => $test_schema,
    'DB_USER'       => $user,
    'DB_HOST'       => $host,
    'DB_PORT'       => (string)$port,
    'DB_PASS'       => $pass,
    'JWT_SECRET_V2' => 'test-jwt-secret-0123456789abcdef0123456789',
    'OTP_PEPPER'    => 'test-otp-pepper-0123456789abcdef',
];
foreach ($testEnv as $key => $value) {
    $_ENV[$key] = $value;
    putenv("$key=$value");
}

require_once dirname(__DIR__) . '/v2/config.php';
require_once dirname(__DIR__) . '/v2/connection/db.php';
require_once dirname(__DIR__) . '/v2/helpers/master_usage.php';

class MasterUsageRejected extends RuntimeException {}

function jsonResponse($code, $message, $data = []): void {
    throw new MasterUsageRejected((string)$message, (int)$code);
}

$failures = 0;
$total    = 0;
function check(string $name, bool $actual, bool $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

$conn = getConn();
$schema = APP_SCHEMA;
mysqli_query($conn, "DROP DATABASE IF EXISTS `$schema`");
mysqli_query($conn, "CREATE DATABASE `$schema` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
mysqli_select_db($conn, $schema);

$ddl = [
    "CREATE TABLE currency (id VARCHAR(36) PRIMARY KEY, currency_code VARCHAR(10))",
    "CREATE TABLE bank_account (id VARCHAR(36) PRIMARY KEY, currency_id VARCHAR(36))",
    "CREATE TABLE supplier (id VARCHAR(36) PRIMARY KEY, supplier_currency_id VARCHAR(36))",
    // Penjaga escape: '_' di pola LIKE tidak boleh cocok dengan karakter lain.
    "CREATE TABLE decoy (id VARCHAR(36) PRIMARY KEY, currencyxid VARCHAR(36))",
    "CREATE TABLE unit_of_measure (id VARCHAR(36) PRIMARY KEY)",
    "CREATE TABLE sales_order_item (id VARCHAR(36) PRIMARY KEY, uom_id VARCHAR(36))",
    "CREATE TABLE warehouse_location (id VARCHAR(36) PRIMARY KEY)",
    "CREATE TABLE sales_delivery (id VARCHAR(36) PRIMARY KEY, location_id VARCHAR(36))",
    "CREATE TABLE warehouse_lot (id VARCHAR(36) PRIMARY KEY, warehouse_location_id VARCHAR(36))",
];
foreach ($ddl as $sql) {
    if (!mysqli_query($conn, $sql)) {
        echo "SETUP FAILED: " . mysqli_error($conn) . "\n";
        exit(1);
    }
}

mysqli_query($conn, "INSERT INTO currency VALUES ('C1', 'USD'), ('C2', 'EUR'), ('C3', 'SGD')");
mysqli_query($conn, "INSERT INTO bank_account VALUES ('B1', 'C1')");
mysqli_query($conn, "INSERT INTO supplier VALUES ('S1', 'C1'), ('S2', 'C1')");
mysqli_query($conn, "INSERT INTO decoy VALUES ('D1', 'C2')");
mysqli_query($conn, "INSERT INTO unit_of_measure VALUES ('U1'), ('U2')");
mysqli_query($conn, "INSERT INTO sales_order_item VALUES ('I1', 'U1')");
mysqli_query($conn, "INSERT INTO warehouse_location VALUES ('L1'), ('L2')");
mysqli_query($conn, "INSERT INTO sales_delivery VALUES ('SD1', 'L1')");
mysqli_query($conn, "INSERT INTO warehouse_lot VALUES ('WL1', 'L1')");

try {
    // Mata uang: dirujuk lewat kolom yang berakhiran currency_id, termasuk supplier_currency_id.
    $blockers = masterReferenceBlockers($conn, 'currency', 'currency_id', 'C1');
    sort($blockers);
    check('currency C1 lists bank_account and supplier refs',
        $blockers === ['bank_account.currency_id (1)', 'supplier.supplier_currency_id (2)'], true, $failures, $total);

    // Kolom 'currencyxid' tidak boleh dianggap rujukan: '_' di LIKE sudah di-escape.
    check('currency C2 only in decoy column: not blocked',
        masterReferenceBlockers($conn, 'currency', 'currency_id', 'C2') === [], true, $failures, $total);

    check('currency C3 unused: not blocked',
        masterReferenceBlockers($conn, 'currency', 'currency_id', 'C3') === [], true, $failures, $total);

    // Satuan.
    check('uom U1 referenced by sales_order_item',
        masterReferenceBlockers($conn, 'unit_of_measure', 'uom_id', 'U1') === ['sales_order_item.uom_id (1)'], true, $failures, $total);
    check('uom U2 unused: not blocked',
        masterReferenceBlockers($conn, 'unit_of_measure', 'uom_id', 'U2') === [], true, $failures, $total);

    // Lokasi gudang: sufiks 'location_id' mencakup sales_delivery.location_id dan warehouse_lot.warehouse_location_id.
    $loc = masterReferenceBlockers($conn, 'warehouse_location', 'location_id', 'L1');
    sort($loc);
    check('location L1 referenced by delivery and lot',
        $loc === ['sales_delivery.location_id (1)', 'warehouse_lot.warehouse_location_id (1)'], true, $failures, $total);
    check('location L2 unused: not blocked',
        masterReferenceBlockers($conn, 'warehouse_location', 'location_id', 'L2') === [], true, $failures, $total);

    // assertMasterNotInUse menjawab 409 dengan daftar rujukan.
    $code = null; $message = null;
    try {
        assertMasterNotInUse($conn, 'currency', 'currency_id', 'C1', 'Mata uang');
    } catch (MasterUsageRejected $e) {
        $code = $e->getCode(); $message = $e->getMessage();
    }
    check('assert: referenced master answers 409', $code === 409, true, $failures, $total);
    check('assert: message names the label', is_string($message) && str_starts_with($message, 'Mata uang tidak bisa dihapus'), true, $failures, $total);

    $unused_threw = false;
    try {
        assertMasterNotInUse($conn, 'currency', 'currency_id', 'C3', 'Mata uang');
    } catch (MasterUsageRejected $e) {
        $unused_threw = true;
    }
    check('assert: unused master does not throw', $unused_threw === false, true, $failures, $total);

    // Nama tabel yang tidak aman ditolak sebelum menyentuh DB.
    $invalid = false;
    try {
        masterReferenceBlockers($conn, 'currency; DROP TABLE x', 'currency_id', 'C1');
    } catch (InvalidArgumentException $e) {
        $invalid = true;
    }
    check('invalid table name rejected', $invalid, true, $failures, $total);
} finally {
    mysqli_query($conn, "DROP DATABASE IF EXISTS `$schema`");
}

echo PHP_EOL . ($total - $failures) . " passed, $failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
