<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * BE-MIG-03: rencana penyeragaman collation ke utf8mb4_general_ci untuk APP_SCHEMA dan CORE_SCHEMA.
 *
 * Mencari tabel yang punya kolom teks dengan collation lain (mis. tabel accounting_period dari v72
 * yang memakai utf8mb4_unicode_ci), lalu mencetak ALTER TABLE ... CONVERT TO. Skrip ini hanya
 * mencetak SQL (dry run). Jalankan hasilnya di dev dulu, dengan backup dan preflight seperti migrasi lain.
 *
 * Setelah semua tabel seragam, COLLATE utf8mb4_general_ci di query bisa dihapus bertahap. Jangan
 * dihapus sebelum langkah ini diterapkan: query yang membandingkan dua kolom dengan collation
 * berbeda akan gagal dengan "Illegal mix of collations".
 *
 *   php v2/scripts/collation_plan.php
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';

const TARGET_COLLATION = 'utf8mb4_general_ci';

$conn = getConn();
$schemas = array_values(array_unique([APP_SCHEMA, CORE_SCHEMA]));

$placeholders = implode(',', array_fill(0, count($schemas), '?'));
$rows = dbAll($conn, "SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t, COLUMN_NAME AS c, COLLATION_NAME AS col
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA IN ($placeholders) AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> ?
    ORDER BY TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME", array_merge($schemas, [TARGET_COLLATION]));

$tables = [];
foreach ($rows as $row) {
    $tables[$row['s']][$row['t']][] = "{$row['c']} ({$row['col']})";
}

if (!$tables) {
    echo "Semua kolom teks di " . implode(', ', $schemas) . " sudah " . TARGET_COLLATION . ".\n";
    exit(0);
}

// Foreign key antar kolom teks mensyaratkan collation yang sama di kedua sisi. Tabel yang terlibat
// FK perlu dicek manual sebelum ALTER dijalankan.
$fk_rows = dbAll($conn, "SELECT DISTINCT TABLE_SCHEMA AS s, TABLE_NAME AS t, REFERENCED_TABLE_SCHEMA AS rs, REFERENCED_TABLE_NAME AS rt
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA IN ($placeholders) AND REFERENCED_TABLE_NAME IS NOT NULL", $schemas);

echo "-- Rencana collation (" . count($tables) . " tabel). Dry run, belum ada yang dijalankan.\n";
foreach ($tables as $schema => $by_table) {
    foreach ($by_table as $table => $columns) {
        echo "-- $schema.$table: " . implode(', ', $columns) . "\n";
        echo "ALTER TABLE `$schema`.`$table` CONVERT TO CHARACTER SET utf8mb4 COLLATE " . TARGET_COLLATION . ";\n";
    }
}

if ($fk_rows) {
    echo "\n-- PERHATIAN: ada foreign key di schema ini. Periksa urutan ALTER dan collation tabel induk:\n";
    foreach ($fk_rows as $fk) {
        echo "--   {$fk['s']}.{$fk['t']} -> {$fk['rs']}.{$fk['rt']}\n";
    }
}
exit(0);
