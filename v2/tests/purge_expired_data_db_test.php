<?php
// Tes retensi data (R2-BE-121) terhadap MySQL sungguhan. Membuat skema <nama>_test sendiri, mengisinya dengan
// fixture kecil (baris lama dan baru), menjalankan purgeExpiredData() dalam dry run lalu eksekusi dengan
// batch kecil, lalu menghapus skema itu lagi. Tidak menyentuh data lain di server.
// Run: php tests/purge_expired_data_db_test.php   (exit 0 = lulus atau dilewati)
//
// Koneksi: env TEST_DB_HOST/PORT/USER/PASS bila ada, bila tidak memakai DB_* dari .env (DB dev).
// Kedua nama skema (TEST_DB_CORE_SCHEMA, TEST_DB_APP_SCHEMA) HARUS berakhiran _test, atau tes berhenti.
// REQUIRE_DB_TESTS=1 mengubah SKIP menjadi FAIL.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/data_retention.php';

$require_db = getenv('REQUIRE_DB_TESTS') === '1';

function purgeTestEnvFile(string $path): array {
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

$dotenv = purgeTestEnvFile(__DIR__ . '/../.env');
$host   = getenv('TEST_DB_HOST') ?: ($dotenv['DB_HOST'] ?? '127.0.0.1');
$port   = (int)(getenv('TEST_DB_PORT') ?: ($dotenv['DB_PORT'] ?? 3306));
$user   = getenv('TEST_DB_USER') ?: ($dotenv['DB_USER'] ?? 'root');
$pass   = getenv('TEST_DB_PASS') !== false ? getenv('TEST_DB_PASS') : ($dotenv['DB_PASS'] ?? '');
$core   = getenv('TEST_DB_CORE_SCHEMA') ?: 'movira_core_purge_test';
$app    = getenv('TEST_DB_APP_SCHEMA') ?: 'aluria_purge_test';
$app_id = 'purge-test-app';
$other  = 'purge-test-other-app';

foreach ([$core, $app] as $schema) {
    if (!preg_match('/^[a-z0-9_]+_test$/', $schema)) {
        echo "FAIL: nama skema '$schema' harus berakhiran _test (tes ini membuat dan menghapus skema)" . PHP_EOL;
        exit(1);
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = new mysqli($host, $user, $pass, '', $port);
} catch (mysqli_sql_exception $e) {
    echo ($require_db ? 'FAIL' : 'SKIP') . ": MySQL tidak bisa dihubungi di $host:$port (" . $e->getMessage() . ')' . PHP_EOL;
    exit($require_db ? 1 : 0);
}

$failures = 0;
function purgeCheck(string $name, bool $ok, string $detail = ''): void {
    global $failures;
    if (!$ok) $failures++;
    echo ($ok ? 'PASS' : 'FAIL') . ": $name" . ($detail !== '' ? " ($detail)" : '') . PHP_EOL;
}

function purgeIds(mysqli $conn, string $table, string $id_col): array {
    $ids = [];
    $res = $conn->query("SELECT $id_col FROM $table ORDER BY $id_col");
    while ($row = $res->fetch_row()) $ids[] = $row[0];
    return $ids;
}

$old = date('Y-m-d H:i:s', time() - 400 * 86400);
$new = date('Y-m-d H:i:s', time() - 1 * 86400);

try {
    $conn->query("DROP DATABASE IF EXISTS `$core`");
    $conn->query("DROP DATABASE IF EXISTS `$app`");
    $conn->query("CREATE DATABASE `$core` DEFAULT CHARSET utf8mb4");
    $conn->query("CREATE DATABASE `$app` DEFAULT CHARSET utf8mb4");

    // Kolom yang dibaca predikat retensi, ditambah kolom minimum agar baris bisa diisi.
    $conn->query("CREATE TABLE `$core`.app_session (
        session_id VARCHAR(64) PRIMARY KEY, user_id VARCHAR(64) NOT NULL, app_id VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, revoked_at DATETIME NULL)");
    $conn->query("CREATE TABLE `$core`.otp_codes (
        otp_id VARCHAR(50) PRIMARY KEY, identifier VARCHAR(255) NOT NULL, purpose VARCHAR(32) NOT NULL,
        expire_at DATETIME NOT NULL, created_at DATETIME NOT NULL)");
    $conn->query("CREATE TABLE `$app`.approval_action_token (
        id VARCHAR(50) PRIMARY KEY, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL)");
    $conn->query("CREATE TABLE `$app`.notification (
        id VARCHAR(50) PRIMARY KEY, created_at DATETIME NOT NULL)");
    $conn->query("CREATE TABLE `$app`.notification_delivery (
        id VARCHAR(50) PRIMARY KEY, notification_id VARCHAR(50) NOT NULL, status VARCHAR(20) NOT NULL,
        created_at DATETIME NOT NULL, KEY idx_notification (notification_id))");
    $conn->query("CREATE TABLE `$app`.notification_outbox (
        id VARCHAR(50) PRIMARY KEY, delivery_id VARCHAR(50) NOT NULL, status VARCHAR(20) NOT NULL,
        created_at DATETIME NOT NULL, KEY idx_delivery (delivery_id))");

    // Sesi: dua lama (satu milik APP_ID ini, satu milik aplikasi lain), satu baru.
    $conn->query("INSERT INTO `$core`.app_session VALUES
        ('s-old-mine', 'u1', '$app_id', '$old', '$old', NULL),
        ('s-old-other', 'u2', '$other', '$old', '$old', NULL),
        ('s-old-mine-2', 'u1', '$app_id', '$old', '$old', '$old'),
        ('s-new-mine', 'u1', '$app_id', '$new', '$new', NULL)");
    // OTP: satu lama, satu baru.
    $conn->query("INSERT INTO `$core`.otp_codes VALUES
        ('otp-old', 'a@b.c', 'register', '$old', '$old'),
        ('otp-new', 'a@b.c', 'register', '$new', '$new')");
    // Token persetujuan: satu lama, satu baru.
    $conn->query("INSERT INTO `$app`.approval_action_token VALUES
        ('tok-old', '$old', '$old'), ('tok-new', '$new', '$new')");

    // Notifikasi dan turunannya. Nama id mengikuti peran di tes.
    $conn->query("INSERT INTO `$app`.notification VALUES
        ('n-sent-old', '$old'),     -- semua anak terminal dan lama: terhapus semua
        ('n-queued-old', '$old'),   -- delivery queued: tetap
        ('n-pending-old', '$old'),  -- outbox masih pending: delivery dan notifikasi tetap
        ('n-nodeliv-old', '$old'),  -- tanpa delivery: terhapus
        ('n-failed-old', '$old'),   -- delivery failed lama, tanpa outbox: terhapus
        ('n-new', '$new')");
    $conn->query("INSERT INTO `$app`.notification_delivery VALUES
        ('d-sent-old', 'n-sent-old', 'sent', '$old'),
        ('d-queued-old', 'n-queued-old', 'queued', '$old'),
        ('d-pending-old', 'n-pending-old', 'sent', '$old'),
        ('d-failed-old', 'n-failed-old', 'failed', '$old'),
        ('d-new', 'n-new', 'sent', '$new')");
    $conn->query("INSERT INTO `$app`.notification_outbox VALUES
        ('o-sent-old', 'd-sent-old', 'sent', '$old'),
        ('o-pending-old', 'd-pending-old', 'pending', '$old'),
        ('o-new', 'd-new', 'sent', '$new')");

    // 1. Dry run: hitung saja, tidak ada yang terhapus.
    $dry = purgeExpiredData($conn, $core, $app, $app_id, 90, false, 2);
    purgeCheck('dry run hitung sesi lama milik app ini', $dry['tables']["$core.app_session"]['matched'] === 2,
        'got ' . $dry['tables']["$core.app_session"]['matched']);
    purgeCheck('dry run tidak menghapus', $dry['tables']["$core.app_session"]['deleted'] === 0
        && count(purgeIds($conn, "`$core`.app_session", 'session_id')) === 4);

    // 2. Eksekusi dengan batch 2 (memaksa lebih dari satu putaran DELETE).
    $run = purgeExpiredData($conn, $core, $app, $app_id, 90, true, 2);
    $t   = $run['tables'];

    purgeCheck('sesi: hanya milik app ini yang lama terhapus', $t["$core.app_session"]['deleted'] === 2
        && purgeIds($conn, "`$core`.app_session", 'session_id') === ['s-new-mine', 's-old-other'],
        'remaining: ' . implode(',', purgeIds($conn, "`$core`.app_session", 'session_id')));
    purgeCheck('otp: baris lama terhapus, baru tetap', $t["$core.otp_codes"]['deleted'] === 1
        && purgeIds($conn, "`$core`.otp_codes", 'otp_id') === ['otp-new']);
    purgeCheck('token persetujuan: baris lama terhapus, baru tetap', $t["$app.approval_action_token"]['deleted'] === 1
        && purgeIds($conn, "`$app`.approval_action_token", 'id') === ['tok-new']);

    purgeCheck('outbox: hanya status terminal lama yang terhapus',
        $t["$app.notification_outbox"]['deleted'] === 1
        && purgeIds($conn, "`$app`.notification_outbox", 'id') === ['o-new', 'o-pending-old'],
        'remaining: ' . implode(',', purgeIds($conn, "`$app`.notification_outbox", 'id')));

    purgeCheck('delivery: queued dan yang masih dirujuk outbox tetap',
        purgeIds($conn, "`$app`.notification_delivery", 'id') === ['d-new', 'd-pending-old', 'd-queued-old'],
        'remaining: ' . implode(',', purgeIds($conn, "`$app`.notification_delivery", 'id')));

    purgeCheck('notifikasi: yang masih punya delivery tetap, sisanya lama terhapus',
        purgeIds($conn, "`$app`.notification", 'id') === ['n-new', 'n-pending-old', 'n-queued-old'],
        'remaining: ' . implode(',', purgeIds($conn, "`$app`.notification", 'id')));

    // 3. Tidak ada baris yatim: setiap delivery punya notifikasi, setiap outbox punya delivery.
    $orphan_del = (int)$conn->query("SELECT COUNT(*) FROM `$app`.notification_delivery d
        WHERE NOT EXISTS (SELECT 1 FROM `$app`.notification n WHERE n.id = d.notification_id)")->fetch_row()[0];
    $orphan_out = (int)$conn->query("SELECT COUNT(*) FROM `$app`.notification_outbox o
        WHERE NOT EXISTS (SELECT 1 FROM `$app`.notification_delivery d WHERE d.id = o.delivery_id)")->fetch_row()[0];
    purgeCheck('tidak ada delivery yatim', $orphan_del === 0, "orphan=$orphan_del");
    purgeCheck('tidak ada outbox yatim', $orphan_out === 0, "orphan=$orphan_out");

    // 4. Eksekusi kedua tidak menghapus apa-apa lagi (idempoten).
    $again = purgeExpiredData($conn, $core, $app, $app_id, 90, true, 2);
    $sum   = array_sum(array_column($again['tables'], 'deleted'));
    purgeCheck('eksekusi ulang idempoten', $sum === 0, "deleted=$sum");

} catch (Throwable $e) {
    $failures++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    $conn->query("DROP DATABASE IF EXISTS `$core`");
    $conn->query("DROP DATABASE IF EXISTS `$app`");
    $conn->close();
}

echo $failures === 0 ? 'OK: purge_expired_data_db_test' . PHP_EOL : "FAILED: $failures" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
