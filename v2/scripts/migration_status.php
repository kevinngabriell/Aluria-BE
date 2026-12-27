<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * BE-MIG-02: status migrasi per environment. Status disimpan di tabel APP_SCHEMA.schema_migrations
 * (version, checksum, applied_at, applied_by), bukan lagi di header markdown.
 *
 * Berkas yang dihitung: semua .md di v2/docs/migrations dan semua .sql di subfolder v2/migrations.
 * Kunci versi adalah nama berkas.
 * Checksum SHA-256 dipakai untuk mendeteksi berkas yang sudah diterapkan lalu diubah (drift).
 *
 * Skrip ini TIDAK menjalankan SQL migrasi. Penerapan tetap manual: backup, preflight, dan urutan dari
 * dokumen masing-masing. Setelah diterapkan dan diverifikasi, catat dengan --record.
 *
 *   php v2/scripts/migration_status.php                                  # status (baca saja)
 *   php v2/scripts/migration_status.php --init --execute                 # buat tabel schema_migrations
 *   php v2/scripts/migration_status.php --record=v81_master_numeric_columns.md --by=nama --execute
 *
 * Exit code: 0 bila semua berkas tercatat dan tidak ada drift; 1 bila ada yang pending atau drift.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';

const SCHEMA_MIGRATIONS_DDL = "CREATE TABLE IF NOT EXISTS %s.schema_migrations (
    version     VARCHAR(191) NOT NULL,
    checksum    CHAR(64)     NOT NULL,
    applied_at  DATETIME     NOT NULL,
    applied_by  VARCHAR(191) NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$init    = false;
$execute = false;
$record  = null;
$by      = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--init') {
        $init = true;
    } elseif ($arg === '--execute') {
        $execute = true;
    } elseif (preg_match('/^--record=([A-Za-z0-9_.\-]+)$/', $arg, $m)) {
        $record = $m[1];
    } elseif (preg_match('/^--by=([A-Za-z0-9_.@\- ]{1,191})$/', $arg, $m)) {
        $by = trim($m[1]);
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}
if ($record !== null && $by === null) {
    fwrite(STDERR, "--record needs --by=<nama> (siapa yang memverifikasi penerapan)\n");
    exit(2);
}

$conn   = getConn();
$table  = APP_SCHEMA . '.schema_migrations';
$v2_dir = dirname(__DIR__);

/** Semua berkas migrasi yang dikenal, dengan nama berkas sebagai kunci. */
function migrationFiles(string $v2_dir): array {
    $files = array_merge(
        glob($v2_dir . '/docs/migrations/*.md') ?: [],
        glob($v2_dir . '/migrations/*/*.sql') ?: []
    );
    $by_name = [];
    foreach ($files as $path) {
        $name = basename($path);
        if (isset($by_name[$name])) {
            fwrite(STDERR, "Duplicate migration name: $name\n");
            exit(1);
        }
        $by_name[$name] = $path;
    }
    ksort($by_name);
    return $by_name;
}

$tableExists = (bool)dbOne($conn, "SELECT 1 AS ok FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'schema_migrations'", [APP_SCHEMA]);

if ($init) {
    $ddl = sprintf(SCHEMA_MIGRATIONS_DDL, APP_SCHEMA);
    if (!$execute) {
        echo "DRY RUN. Akan dijalankan:\n$ddl;\n";
        exit(0);
    }
    mysqli_query($conn, $ddl);
    echo "Tabel $table siap.\n";
    $tableExists = true;
}

if ($record !== null) {
    $files = migrationFiles($v2_dir);
    if (!isset($files[$record])) {
        fwrite(STDERR, "Berkas tidak ditemukan di docs/migrations atau migrations: $record\n");
        exit(2);
    }
    if (!$tableExists) {
        fwrite(STDERR, "Tabel $table belum ada. Jalankan dengan --init --execute dulu.\n");
        exit(2);
    }
    $checksum = hash_file('sha256', $files[$record]);
    $existing = dbOne($conn, "SELECT checksum FROM $table WHERE version = ?", [$record]);
    if ($existing) {
        echo $existing['checksum'] === $checksum
            ? "Sudah tercatat dengan checksum yang sama: $record\n"
            : "SUDAH TERCATAT dengan checksum berbeda: $record. Periksa apakah berkas berubah setelah diterapkan.\n";
        exit($existing['checksum'] === $checksum ? 0 : 1);
    }
    if (!$execute) {
        echo "DRY RUN. Akan dicatat: $record (sha256 $checksum, oleh $by)\n";
        exit(0);
    }
    dbExec($conn, "INSERT INTO $table (version, checksum, applied_at, applied_by) VALUES (?, ?, NOW(), ?)",
        [$record, $checksum, $by]);
    echo "Dicatat: $record oleh $by\n";
    exit(0);
}

// Mode status (baca saja).
$files = migrationFiles($v2_dir);
$applied = [];
if ($tableExists) {
    foreach (dbAll($conn, "SELECT version, checksum, applied_at, applied_by FROM $table") as $row) {
        $applied[$row['version']] = $row;
    }
} else {
    echo "Tabel $table belum ada: semua berkas dianggap pending. Jalankan --init --execute.\n\n";
}

$pending = 0;
$drift   = 0;
foreach ($files as $name => $path) {
    $checksum = hash_file('sha256', $path);
    if (!isset($applied[$name])) {
        $pending++;
        echo "PENDING  $name\n";
        continue;
    }
    $row = $applied[$name];
    if ($row['checksum'] !== $checksum) {
        $drift++;
        echo "DRIFT    $name (berkas berubah sejak dicatat {$row['applied_at']} oleh {$row['applied_by']})\n";
    } else {
        echo "APPLIED  $name ({$row['applied_at']}, {$row['applied_by']})\n";
    }
}
foreach ($applied as $name => $row) {
    if (!isset($files[$name])) {
        echo "UNKNOWN  $name (tercatat, berkasnya tidak ada)\n";
    }
}

echo "\nPending: $pending, drift: $drift, total berkas: " . count($files) . "\n";
exit($pending + $drift > 0 ? 1 : 0);
