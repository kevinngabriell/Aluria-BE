<?php
// BE-MST-05 / BE-MST-06: validasi input untuk modul master. Input yang salah dibalas 422 dengan
// pesan jelas, bukan 500 dari TypeError/ValueError. Nilai uang dan persentase dikembalikan sebagai
// string desimal (tidak pernah lewat float), supaya aman dipakai di bcmath dan disisipkan ke SQL.

/**
 * Body JSON harus objek dan setiap field harus nilai tunggal. Tanpa ini, trim() dan
 * mysqli_real_escape_string() pada array menghasilkan TypeError.
 */
function requireMasterInputObject($input): array {
    if (!is_array($input)) {
        jsonResponse(400, 'Request body must be a JSON object');
    }
    foreach ($input as $field => $value) {
        if (is_array($value) || is_object($value)) {
            jsonResponse(422, "$field must be a single value, not a list or object");
        }
    }
    return $input;
}

/**
 * Angka desimal tanpa tanda minus, dengan batas bawah inklusif $min (default 0). Mengembalikan
 * string yang sudah dipangkas, siap untuk bcmath dan SQL. Menolak notasi ilmiah, spasi, dan '+'.
 */
function masterDecimal($value, string $field, string $min = '0'): string {
    if (!isSqlDecimal($value, false)) {
        jsonResponse(422, "$field must be a non-negative number");
    }
    $str = trim((string)$value);
    if (bccomp($str, $min, 6) < 0) {
        jsonResponse(422, "$field must be at least $min");
    }
    return $str;
}

/** Bilangan bulat dengan batas bawah $min dan atas $max. Angka dalam bentuk string juga diterima. */
function masterInt($value, string $field, int $min = 0, int $max = 2147483647): int {
    $is_int_value    = is_int($value);
    $is_int_string   = is_string($value) && preg_match('/^-?\d{1,18}$/', trim($value)) === 1;
    if (!$is_int_value && !$is_int_string) {
        jsonResponse(422, "$field must be a whole number");
    }
    $int = (int)$value;
    if ($int < $min || $int > $max) {
        jsonResponse(422, "$field must be between $min and $max");
    }
    return $int;
}

/**
 * BE-MST-05: field teks tidak boleh melebihi panjang kolomnya. Tanpa cek ini MySQL bisa memotong
 * nilai diam-diam (mode non-strict) atau gagal dengan 500 (strict). Panjang dibaca dari
 * information_schema (dalam karakter) dan di-cache per request. Hanya field yang ada sebagai kolom
 * dan bertipe teks yang dicek. Tabel adalah nama konstan dari modul, bukan input user.
 */
function masterTextLimits($conn, string $table, array $input): void {
    static $limits = [];
    if (!isset($limits[$table])) {
        $rows = dbAll($conn, "SELECT COLUMN_NAME AS column_name, CHARACTER_MAXIMUM_LENGTH AS max_length
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CHARACTER_MAXIMUM_LENGTH IS NOT NULL", [APP_SCHEMA, $table]);
        $limits[$table] = [];
        foreach ($rows as $row) {
            $limits[$table][$row['column_name']] = (int)$row['max_length'];
        }
    }
    foreach ($input as $field => $value) {
        if (!is_string($value) || !isset($limits[$table][$field])) continue;
        $max = $limits[$table][$field];
        if (mb_strlen($value, 'UTF-8') > $max) {
            jsonResponse(422, "$field must be at most $max characters");
        }
    }
}
