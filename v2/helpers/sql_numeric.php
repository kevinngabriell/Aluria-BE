<?php
// BE-TRX-11/12: skala tetap untuk semua operasi bcmath. Qty disimpan DECIMAL(15,3) dan uang
// DECIMAL(15,2); memakai skala yang sama di setiap tahap mencegah selisih pembulatan
// antara item transaksi, saldo lot, dan jurnal.
const QTY_SCALE   = 3;
const MONEY_SCALE = 2;

// BE-TRX-01: numeric input that is interpolated into SQL must be a strict decimal.
// mysqli_real_escape_string() only escapes quotes and backslashes, so a value such as
// "0 WHERE 1=1 -- " or "(SELECT ...)" passes through unquoted SQL unchanged. Validating the
// charset first (digits, optional '-' and one '.') makes the value safe to interpolate.

// True when $value is a plain decimal: "12", "-3", "12.5", "0.125". Rejects spaces, comments,
// parentheses, hex, exponents, '+', and bools/arrays/null.
function isSqlDecimal($value, bool $allow_negative = true): bool {
    if (!is_scalar($value) || is_bool($value)) return false;
    $str = trim((string)$value);
    if (strlen($str) > 40) return false;
    $sign = $allow_negative ? '-?' : '';
    return preg_match('/^' . $sign . '\d+(\.\d+)?$/', $str) === 1;
}

// Returns the validated decimal (trimmed). Invalid input ends the request with 400, so callers
// never see an unvalidated value. Safe to interpolate into SQL, with or without quotes.
function sqlDecimal($value, string $field, bool $allow_negative = true): string {
    if (!isSqlDecimal($value, $allow_negative)) {
        jsonResponse(400, "$field must be a valid number");
    }
    return trim((string)$value);
}

// BE-TRX-17: qty transaksi dagang harus > 0. Input nol atau negatif ditolak dengan 400
// sebelum masuk SQL; dokumen tidak boleh menghasilkan saldo piutang/hutang atau stok negatif
// yang jurnalnya di-skip.
function sqlPositiveDecimal($value, string $field): string {
    $str = sqlDecimal($value, $field, false);
    if (bccomp($str, '0', 6) <= 0) {
        jsonResponse(400, "$field must be greater than 0");
    }
    return $str;
}

// BE-TRX-17: tanggal dokumen harus YYYY-MM-DD dan benar-benar ada di kalender. Dikembalikan
// sebagai string yang sudah divalidasi, aman untuk disisipkan ke SQL setelah di-escape.
function sqlDate($value, string $field): string {
    $str = is_string($value) ? trim($value) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
        jsonResponse(400, "$field must be a date in YYYY-MM-DD format");
    }
    [$year, $month, $day] = array_map('intval', explode('-', $str));
    if (!checkdate($month, $day, $year)) {
        jsonResponse(400, "$field is not a valid calendar date");
    }
    return $str;
}

// Pembulatan setengah ke atas untuk nilai uang (dipindah dari general.php agar bisa dipakai tes CLI tanpa bootstrap).
function roundMoneyHalfUp(string $value, int $scale = 2): string {
    $adjust = '0.' . str_repeat('0', $scale) . '5';
    return bccomp($value, '0', $scale + 1) >= 0
        ? bcadd($value, $adjust, $scale)
        : bcsub($value, $adjust, $scale);
}
