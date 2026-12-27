<?php

require_once __DIR__ . '/db.php';

// ── Nomor dokumen yang diterbitkan server (BE-TRX-10) ─────────────────────────
// Dulu nomor dihitung dengan COUNT(*) ... LIKE lalu dikirim dari client. Dua user yang memanggil
// generate-number bersamaan mendapat nomor yang sama, dan COUNT ikut menghitung baris yang sudah
// dihapus. Sekarang:
//  - Counter ada di document_sequence (v41, diubah v70): satu baris per
//    (company_id, document_type, type_id, scope_key). scope_key adalah template nomor (format dengan
//    token perusahaan dan periode sudah diisi, {seq} dibiarkan). Reset per periode mengikuti format,
//    seperti perilaku COUNT lama.
//  - Nomor dialokasikan di server saat create, di dalam transaksi create. Counter naik lewat
//    INSERT ... ON DUPLICATE KEY UPDATE dan dikunci sampai commit. Kalau create gagal dan di-rollback,
//    counter ikut kembali, jadi tidak ada nomor bolong dari create yang gagal.
//  - generate-number hanya pratinjau dan tidak menaikkan counter.

// Kolom nomor per jenis dokumen. Nama tabel dan kolom tidak bisa di-bind, jadi hanya dari whitelist ini.
const DOCUMENT_NUMBER_COLUMNS = [
    'purchase_order' => ['table' => 'purchase_order', 'column' => 'po_display_number'],
    'sales_order'    => ['table' => 'sales_order',    'column' => 'so_display_number'],
    'sales_delivery' => ['table' => 'sales_delivery', 'column' => 'do_display_number'],
    'sales_invoice'  => ['table' => 'sales_invoice',  'column' => 'invoice_display_number'],
    'sales_sppb'     => ['table' => 'sales_sppb',     'column' => 'sppb_display_number'],
    // BE-TRX-21 (journal_number): nomor jurnal per bulan, dialokasikan di dalam transaksi posting.
    'general_journal' => ['table' => 'general_journal', 'column' => 'journal_number'],
    // BE-TRX-21: nomor retur (v75).
    'purchase_return' => ['table' => 'purchase_return', 'column' => 'return_display_number'],
    'sales_return'    => ['table' => 'sales_return',    'column' => 'return_display_number'],
    // R2-BE-96: nomor voucher kas/bank, dialokasikan saat create kalau klien tidak mengisi voucher_number.
    'finance_transaction' => ['table' => 'finance_transaction', 'column' => 'voucher_number'],
];

// type_id untuk jenis dokumen yang tidak punya sub-tipe. Jangan pakai NULL: unique key tidak
// menganggap NULL sama, sehingga counter bisa ganda (lihat v41).
const DOCUMENT_NUMBER_NO_TYPE = 'none';

function documentNumberFormat(string $template, int $sequence, int $digits): string {
    return str_replace('{seq}', str_pad((string)$sequence, $digits, '0', STR_PAD_LEFT), $template);
}

// Pola LIKE dari template: karakter khusus LIKE di bagian literal di-escape, {seq} jadi %.
function documentNumberLikePattern(string $template): string {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $template);
    return str_replace('{seq}', '%', $escaped);
}

// Titik awal counter untuk template yang belum punya baris: jumlah baris lama yang cocok, termasuk
// yang sudah dihapus. Nomor setelah deploy melanjutkan dari situ, dan pengecekan bentrok di
// allocateDocumentNumber() melewati nomor yang sudah dipakai.
function documentNumberSeed($conn, string $company_id, string $document_type, string $type_id, string $template): int {
    $map    = DOCUMENT_NUMBER_COLUMNS[$document_type];
    $sql    = "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".{$map['table']}
               WHERE company_id = ? AND {$map['column']} LIKE ?";
    $params = [$company_id, documentNumberLikePattern($template)];
    if ($type_id !== DOCUMENT_NUMBER_NO_TYPE) {
        $sql      .= " AND type_id = ?";
        $params[]  = $type_id;
    }
    $row = dbOne($conn, $sql, $params);
    return (int)($row['total'] ?? 0);
}

function documentNumberCounter($conn, string $company_id, string $document_type, string $type_id, string $template): ?int {
    $row = dbOne($conn, "SELECT last_sequence FROM " . APP_SCHEMA . ".document_sequence
        WHERE company_id = ? AND document_type = ? AND type_id = ? AND scope_key = ? LIMIT 1",
        [$company_id, $document_type, $type_id, $template]);
    return $row ? (int)$row['last_sequence'] : null;
}

// Pratinjau nomor berikutnya. Tidak menulis apa pun, jadi nomor bisa berubah kalau ada create lain
// di antara pratinjau dan simpan. Nomor yang benar-benar dipakai ditentukan oleh allocateDocumentNumber().
function previewDocumentNumber($conn, string $company_id, string $document_type, string $type_id, string $template, int $digits): string {
    $counter = documentNumberCounter($conn, $company_id, $document_type, $type_id, $template);
    $next    = $counter !== null
        ? $counter + 1
        : documentNumberSeed($conn, $company_id, $document_type, $type_id, $template) + 1;
    return documentNumberFormat($template, $next, $digits);
}

// Mengalokasikan nomor berikutnya dan menaikkan counter. WAJIB dipanggil di dalam transaksi caller:
// baris counter dikunci sampai commit, dan rollback ikut mengembalikan counter.
// Melewati nomor yang sudah dipakai dokumen mana pun, termasuk yang dihapus (unique key tetap menghitungnya),
// mis. nomor manual, sehingga tidak bentrok.
function allocateDocumentNumber($conn, string $company_id, string $document_type, string $type_id, string $template, int $digits, string $username): string {
    $map = DOCUMENT_NUMBER_COLUMNS[$document_type];

    for ($attempt = 0; $attempt < 1000; $attempt++) {
        $counter        = documentNumberCounter($conn, $company_id, $document_type, $type_id, $template);
        // Baris baru mulai dari titik awal + 1. Kalau baris sudah ada, nilainya hanya dinaikkan.
        $insert_value   = $counter !== null ? 1 : documentNumberSeed($conn, $company_id, $document_type, $type_id, $template) + 1;
        $now            = date('Y-m-d H:i:s');

        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".document_sequence
                (id, company_id, document_type, type_id, scope_key, last_sequence, updated_by, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE last_sequence = last_sequence + 1, updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)",
            [generateUUID(), $company_id, $document_type, $type_id, $template, $insert_value, $username, $now]);

        $sequence = documentNumberCounter($conn, $company_id, $document_type, $type_id, $template);
        $number   = documentNumberFormat($template, (int)$sequence, $digits);

        $taken = dbOne($conn, "SELECT 1 FROM " . APP_SCHEMA . ".{$map['table']}
            WHERE company_id = ? AND {$map['column']} = ? LIMIT 1",
            [$company_id, $number]);
        if (!$taken) {
            return $number;
        }
    }

    throw new RuntimeException("Could not allocate a free $document_type number for template $template");
}

// Template nomor dokumen sales: "{seq}/{KODE}-{SUFFIX}/{BULAN_ROMAWI}/{TAHUN}", 3 digit. Ini format yang
// sudah dipakai sejak awal, hanya {seq} yang sekarang dialokasikan dari counter.
const DOCUMENT_NUMBER_SALES_DIGITS = 3;

// Bulan dan tahun mengikuti tanggal dokumen (YYYY-MM-DD); null (pratinjau tanpa tanggal) = hari ini.
function salesDocumentNumberTemplate(string $company_code, string $suffix, ?string $document_date = null): string {
    $time         = $document_date !== null ? strtotime($document_date) : time();
    $roman_month  = romanMonthLabel((int)date('n', $time));
    return "{seq}/$company_code-$suffix/$roman_month/" . date('Y', $time);
}

// Kode 1062 (duplicate key) pada INSERT/UPDATE dokumen. Dipakai untuk menjawab 409, bukan 500.
function isDuplicateKeyException(Throwable $e): bool {
    return $e instanceof mysqli_sql_exception && $e->getCode() === 1062;
}
