<?php

/*
 * Satu jalur akses DB untuk helper dan modul (BE-CORE-25).
 *
 * Aturan:
 *  - Nilai dari luar (input user, id, tanggal, angka hasil hitungan) SELALU lewat $params.
 *    Jangan disisipkan ke string SQL, dan jangan pakai mysqli_real_escape_string() untuk nilai baru:
 *    escape tidak melindungi konteks tanpa kutip (angka, nama kolom, LIMIT, ORDER BY).
 *  - Nama tabel/kolom hanya boleh dari konstanta skema (APP_SCHEMA, CORE_SCHEMA) atau whitelist
 *    yang dicek di kode pemanggil.
 *  - Angka di-cast dulu ((int) / (float)) sebelum masuk $params.
 *
 * Tipe parameter ditebak dari PHP: int → i, float → d, bool → i (0/1), null → NULL, selain itu → s.
 */

function dbStatement(mysqli $conn, string $sql, array $params): mysqli_stmt {
    $stmt = $conn->prepare($sql);
    if ($params !== []) {
        $types  = '';
        $values = [];
        foreach ($params as $value) {
            if (is_bool($value)) {
                $types .= 'i';
                $values[] = (int)$value;
            } elseif (is_int($value)) {
                $types .= 'i';
                $values[] = $value;
            } elseif (is_float($value)) {
                $types .= 'd';
                $values[] = $value;
            } else {
                $types .= 's';
                $values[] = $value === null ? null : (string)$value;
            }
        }
        $stmt->bind_param($types, ...$values);
    }
    $stmt->execute();
    return $stmt;
}

/** SELECT banyak baris. Selalu array (kosong kalau tidak ada hasil). */
function dbAll(mysqli $conn, string $sql, array $params = []): array {
    $stmt   = dbStatement($conn, $sql, $params);
    $result = $stmt->get_result();
    $rows   = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

/** SELECT satu baris (tulis LIMIT 1 di SQL). null kalau tidak ada. */
function dbOne(mysqli $conn, string $sql, array $params = []): ?array {
    $rows = dbAll($conn, $sql, $params);
    return $rows[0] ?? null;
}

/** INSERT / UPDATE / DELETE. Mengembalikan jumlah baris terpengaruh. */
function dbExec(mysqli $conn, string $sql, array $params = []): int {
    $stmt     = dbStatement($conn, $sql, $params);
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}
