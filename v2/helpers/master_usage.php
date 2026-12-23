<?php
// BE-MST-07: master yang sudah dirujuk dokumen tidak boleh dihapus. Dokumen lama akan menunjuk
// ke master yang hilang, dan labelnya kosong di UI maupun laporan.
//
// Rujukan dicari dari information_schema berdasarkan nama kolom (akhiran, mis. "%currency_id"),
// sehingga kolom seperti supplier_currency_id ikut terhitung dan modul baru yang merujuk master
// yang sama ikut terjaga tanpa daftar manual. Baris yang sudah soft-delete tetap dihitung.

require_once __DIR__ . '/db.php';

/**
 * Daftar "tabel (jumlah baris)" yang masih merujuk $id lewat kolom yang berakhiran $fk_column.
 * Kosong berarti master boleh dihapus.
 */
function masterReferenceBlockers($conn, string $table, string $fk_column, string $id): array {
    if (!preg_match('/^[a-z_]+$/', $table) || !preg_match('/^[a-z_]+$/', $fk_column)) {
        throw new InvalidArgumentException('Invalid table or column name for usage check');
    }
    // Garis bawah di LIKE adalah wildcard satu karakter; di-escape agar pola hanya cocok persis.
    $suffix_pattern = '%' . str_replace('_', '\_', $fk_column);

    $tables = dbAll($conn, "SELECT DISTINCT TABLE_NAME AS table_name FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = ? AND COLUMN_NAME LIKE ? AND TABLE_NAME <> ?
        ORDER BY TABLE_NAME", [APP_SCHEMA, $suffix_pattern, $table]);

    $blockers = [];
    foreach ($tables as $row) {
        $ref_table = $row['table_name'];
        // Nama dari information_schema disisipkan ke SQL, jadi tetap divalidasi. Nama yang tidak
        // dikenali menggagalkan pengecekan (fail closed), bukan dilewati diam-diam.
        if (!preg_match('/^[a-z_]+$/', $ref_table)) {
            throw new RuntimeException("Unexpected table name in usage check: $ref_table");
        }
        $ref_columns = dbAll($conn, "SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME LIKE ?", [APP_SCHEMA, $ref_table, $suffix_pattern]);
        foreach ($ref_columns as $col) {
            $ref_column = $col['column_name'];
            if (!preg_match('/^[a-z_]+$/', $ref_column)) {
                throw new RuntimeException("Unexpected column name in usage check: $ref_column");
            }
            $count = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".`$ref_table` WHERE `$ref_column` = ?", [$id]);
            $n = (int)($count['n'] ?? 0);
            if ($n > 0) {
                $blockers[] = "$ref_table.$ref_column ($n)";
            }
        }
    }
    return $blockers;
}

/** Menjawab 409 dengan daftar rujukan bila master masih dipakai. */
function assertMasterNotInUse($conn, string $table, string $fk_column, string $id, string $label): void {
    $blockers = masterReferenceBlockers($conn, $table, $fk_column, $id);
    if ($blockers) {
        jsonResponse(409, "$label tidak bisa dihapus karena sudah dipakai: " . implode(', ', $blockers)
            . '. Hapus atau ubah dokumen yang merujuknya terlebih dahulu.', ['blockers' => $blockers]);
    }
}
