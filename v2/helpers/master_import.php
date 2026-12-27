<?php

// BE-GAP-03: import CSV master (dry-run lalu commit) dan pemulihan master yang sudah dihapus (soft delete).
//
// Import bersifat semua-atau-tidak-sama-sekali: commit hanya jalan kalau seluruh baris valid.
// Dry-run (default) hanya mengembalikan hasil validasi per baris, tanpa menulis apa pun.
// Supplier: supplier_origin_id wajib, jadi file membawa nama origin (supplier_origin_name) yang dicocokkan
// ke tabel origin. Nama origin yang tidak ditemukan menjadi error baris, bukan id yang ditebak.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/general_journal.php'; // txBegin / txCommit / txRollback
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/uuid.php';

const MASTER_IMPORT_MAX_ROWS  = 500;
const MASTER_IMPORT_MAX_BYTES = 1048576; // 1 MiB

// Hanya master di sini yang bisa di-import atau dipulihkan lewat helper ini. Nama tabel dan kolom
// berasal dari konstanta ini, bukan dari input user.
const MASTER_IMPORT_SPECS = [
    'customer' => [
        'table'        => 'customer',
        'name_column'  => 'customer_name',
        'audit_module' => 'customer',
        'import'       => true,
        'columns'      => [
            'customer_name'        => ['type' => 'text', 'max' => 255, 'required' => true],
            'customer_address'     => ['type' => 'text', 'max' => 255],
            'customer_phone'       => ['type' => 'text', 'max' => 50],
            'customer_pic_name'    => ['type' => 'text', 'max' => 255],
            'customer_pic_contact' => ['type' => 'text', 'max' => 255],
            'customer_top_days'    => ['type' => 'int', 'max' => 365],
            'npwp'                 => ['type' => 'text', 'max' => 50],
            'tax_invoice_name'     => ['type' => 'text', 'max' => 255],
            'tax_invoice_address'  => ['type' => 'text', 'max' => 255],
            'credit_limit'         => ['type' => 'decimal', 'max' => 999999999999],
        ],
    ],
    'product' => [
        'table'        => 'product',
        'name_column'  => 'product_name',
        'audit_module' => 'product',
        'import'       => true,
        'unique'       => ['product_code'], // R2-BE-105: kode ganda ditolak, sama seperti nama
        'columns'      => [
            'product_name' => ['type' => 'text', 'max' => 255, 'required' => true],
            'product_code' => ['type' => 'text', 'max' => 100],
            'product_desc' => ['type' => 'text', 'max' => 255],
            'hs_code'      => ['type' => 'text', 'max' => 50],
        ],
    ],
    'supplier' => [
        'table'        => 'supplier',
        'name_column'  => 'supplier_name',
        'audit_module' => 'supplier',
        'import'       => true,
        'columns'      => [
            'supplier_name'        => ['type' => 'text', 'max' => 255, 'required' => true],
            'supplier_origin_name' => ['type' => 'text', 'max' => 255, 'required' => true,
                'lookup' => ['table' => 'origin', 'name_column' => 'origin_name', 'as' => 'supplier_origin_id']],
            'supplier_address'     => ['type' => 'text', 'max' => 500],
            'supplier_phone'       => ['type' => 'text', 'max' => 20],
            'supplier_pic_name'    => ['type' => 'text', 'max' => 255],
            'supplier_pic_contact' => ['type' => 'text', 'max' => 100],
            // Opsional, tapi wajib untuk asal luar negeri (lihat row_rule). Kode mata uang, mis. USD.
            'supplier_currency_code' => ['type' => 'text', 'max' => 10,
                'lookup' => ['table' => 'currency', 'name_column' => 'currency_code', 'as' => 'supplier_currency_id']],
            'npwp'                 => ['type' => 'text', 'max' => 25],
            'tax_invoice_name'     => ['type' => 'text', 'max' => 255],
            'tax_invoice_address'  => ['type' => 'text', 'max' => 500],
        ],
        'row_rule'     => 'masterImportSupplierCurrencyRule',
    ],
    'account_code' => [
        'table'                 => 'account_code',
        'name_column'           => 'account_code',  // kode akun unik per perusahaan
        'names_include_deleted' => true,            // uq_account_code di DB ikut menghitung baris yang sudah dihapus
        'audit_module'          => 'account_code',
        'import'                => true,
        'columns'               => [
            'account_code'            => ['type' => 'text', 'max' => 50, 'required' => true],
            'account_code_name'       => ['type' => 'text', 'max' => 255, 'required' => true],
            'account_code_name_alias' => ['type' => 'text', 'max' => 255],
            'account_type'            => ['type' => 'enum', 'required' => true,
                'values' => ['asset', 'liability', 'equity', 'revenue', 'expense']],
        ],
    ],
];

function masterImportSpec(string $master): array {
    if (!isset(MASTER_IMPORT_SPECS[$master])) {
        throw new InvalidArgumentException("Master tidak dikenal: $master");
    }
    return MASTER_IMPORT_SPECS[$master];
}

/**
 * R2-BE-105: pemisah kolom dari baris header. Excel berbahasa Indonesia menyimpan CSV dengan titik koma.
 * Dipilih pemisah yang paling sering muncul di baris pertama; tanpa pemisah apa pun dipakai koma.
 */
function masterImportDetectDelimiter(string $csv): string {
    $first_line = strtok(ltrim($csv), "\r\n");
    if ($first_line === false) return ',';
    $counts = [',' => substr_count($first_line, ','), ';' => substr_count($first_line, ';'), "\t" => substr_count($first_line, "\t")];
    arsort($counts);
    $best = array_key_first($counts);
    return $counts[$best] > 0 ? (string)$best : ',';
}

/** Membaca CSV (dengan tanda kutip dan baris baru di dalam sel). Baris pertama adalah header. */
function masterImportParseCsv(string $csv): array {
    $csv = str_replace("\xEF\xBB\xBF", '', $csv); // BOM dari Excel
    $delimiter = masterImportDetectDelimiter($csv);
    $fh  = fopen('php://temp', 'r+');
    fwrite($fh, $csv);
    rewind($fh);

    $rows = [];
    while (($cells = fgetcsv($fh, null, $delimiter, '"', '')) !== false) { // escape kosong: RFC 4180
        if ($cells === [null]) {
            continue; // baris kosong
        }
        $rows[] = array_map(fn($cell) => trim((string)$cell), $cells);
    }
    fclose($fh);

    if (!$rows) {
        return ['headers' => [], 'rows' => []];
    }
    $headers = array_map('strtolower', array_shift($rows));
    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Validasi satu nilai sesuai aturan kolom. Mengembalikan [nilai_normal, pesan_error].
 * Nilai kosong untuk kolom opsional menjadi null.
 */
function masterImportCheckValue(string $value, array $rule, string $column): array {
    if ($value === '') {
        return !empty($rule['required']) ? [null, "$column wajib diisi"] : [null, null];
    }
    switch ($rule['type']) {
        case 'int':
            if (!preg_match('/^\d+$/', $value) || (int)$value > $rule['max']) {
                return [null, "$column harus bilangan bulat 0-{$rule['max']}"];
            }
            return [(string)(int)$value, null];
        case 'decimal':
            if (!preg_match('/^\d{1,12}(\.\d{1,2})?$/', $value) || (float)$value > $rule['max']) {
                return [null, "$column harus angka positif dengan maksimal 2 desimal"];
            }
            return [bcadd($value, '0', 2), null];
        case 'enum':
            $normal = strtolower($value);
            if (!in_array($normal, $rule['values'], true)) {
                return [null, "$column harus salah satu: " . implode(', ', $rule['values'])];
            }
            return [$normal, null];
        default:
            if (mb_strlen($value) > $rule['max']) {
                return [null, "$column maksimal {$rule['max']} karakter"];
            }
            return [$value, null];
    }
}

/**
 * Validasi seluruh CSV tanpa menulis. Mengembalikan total baris, baris valid (sudah dinormalisasi),
 * dan daftar error per nomor baris data (baris pertama setelah header = 1).
 */
/**
 * Aturan lintas-kolom supplier: asal luar negeri wajib punya mata uang, sama seperti createSupplier/updateSupplier.
 * Dipanggil per baris dengan $data yang sudah berisi id hasil lookup. Null = lolos.
 */
function masterImportSupplierCurrencyRule($conn, array $data): ?string {
    $origin_id = $data['supplier_origin_id'] ?? null;
    if ($origin_id === null) return null; // error asal sudah dicatat oleh kolom itu sendiri
    $origin = dbAll($conn, "SELECT is_domestic FROM " . APP_SCHEMA . ".origin WHERE id = ? AND deleted_at IS NULL LIMIT 1", [$origin_id]);
    if (!$origin || (int)$origin[0]['is_domestic'] === 1) return null;
    if (empty($data['supplier_currency_id'])) {
        return 'supplier_currency_code wajib diisi untuk asal luar negeri';
    }
    return null;
}

function masterImportPlan($conn, string $company_id, array $spec, string $csv): array {
    $parsed  = masterImportParseCsv($csv);
    $headers = $parsed['headers'];
    $errors  = [];

    if (!$headers) {
        return ['total' => 0, 'valid' => [], 'errors' => [['row' => 0, 'message' => 'CSV kosong atau tanpa baris header']]];
    }
    foreach (array_diff($headers, array_keys($spec['columns'])) as $unknown) {
        $errors[] = ['row' => 0, 'message' => "Kolom tidak dikenal: $unknown"];
    }
    foreach ($spec['columns'] as $column => $rule) {
        if (!empty($rule['required']) && !in_array($column, $headers, true)) {
            $errors[] = ['row' => 0, 'message' => "Kolom wajib tidak ada di header: $column"];
        }
    }
    if (count($parsed['rows']) > MASTER_IMPORT_MAX_ROWS) {
        $errors[] = ['row' => 0, 'message' => 'Maksimal ' . MASTER_IMPORT_MAX_ROWS . ' baris per import'];
    }
    if ($errors) {
        return ['total' => count($parsed['rows']), 'valid' => [], 'errors' => $errors];
    }

    $name_column = $spec['name_column'];
    $alive_only  = empty($spec['names_include_deleted']) ? ' AND deleted_at IS NULL' : '';
    $existing    = [];
    foreach (dbAll($conn, "SELECT LOWER(TRIM($name_column)) AS n FROM " . APP_SCHEMA . ".{$spec['table']}
            WHERE company_id = ?$alive_only", [$company_id]) as $row) {
        $existing[$row['n']] = true;
    }

    // Kolom dengan 'lookup' menerjemahkan nama ke id master lain (mis. nama origin -> supplier_origin_id).
    $lookups = [];
    foreach ($spec['columns'] as $column => $rule) {
        if (empty($rule['lookup'])) continue;
        $lk  = $rule['lookup'];
        $map = [];
        foreach (dbAll($conn, "SELECT id, LOWER(TRIM({$lk['name_column']})) AS n FROM " . APP_SCHEMA . ".{$lk['table']}
                WHERE deleted_at IS NULL") as $row) {
            $map[$row['n']] = $row['id'];
        }
        $lookups[$column] = ['as' => $lk['as'], 'map' => $map];
    }

    // R2-BE-105: kolom kode (mis. product_code) juga tidak boleh ganda, di file maupun di master aktif.
    $unique_existing = [];
    $unique_seen     = [];
    foreach ($spec['unique'] ?? [] as $unique_column) {
        $unique_existing[$unique_column] = [];
        $unique_seen[$unique_column]     = [];
        foreach (dbAll($conn, "SELECT LOWER(TRIM($unique_column)) AS n FROM " . APP_SCHEMA . ".{$spec['table']}
                WHERE company_id = ? AND deleted_at IS NULL AND $unique_column IS NOT NULL AND TRIM($unique_column) <> ''", [$company_id]) as $row) {
            $unique_existing[$unique_column][$row['n']] = true;
        }
    }

    $valid = [];
    $seen  = [];
    foreach ($parsed['rows'] as $index => $cells) {
        $row_no = $index + 1;
        if (count($cells) !== count($headers)) {
            $errors[] = ['row' => $row_no, 'message' => 'Jumlah kolom tidak sama dengan header'];
            continue;
        }
        $assoc      = array_combine($headers, $cells);
        $data       = [];
        $row_errors = [];
        foreach ($spec['columns'] as $column => $rule) {
            [$normal, $error] = masterImportCheckValue((string)($assoc[$column] ?? ''), $rule, $column);
            if ($error !== null) {
                $row_errors[] = $error;
            } else {
                $data[$column] = $normal;
            }
        }

        foreach ($lookups as $column => $lk) {
            if (!isset($data[$column])) { // kosong atau tidak valid: error sudah dicatat di atas
                unset($data[$column]); // kolom lookup (mis. supplier_currency_code) bukan kolom tabel; jangan ikut INSERT
                continue;
            }
            $found = $lk['map'][mb_strtolower($data[$column])] ?? null;
            if ($found === null) {
                $row_errors[] = "$column tidak ditemukan di master";
            } else {
                $data[$lk['as']] = $found;
            }
            unset($data[$column]);
        }

        if (!empty($spec['row_rule'])) {
            $rule_error = $spec['row_rule']($conn, $data);
            if ($rule_error !== null) $row_errors[] = $rule_error;
        }

        $key = mb_strtolower((string)($data[$name_column] ?? ''));
        if ($key !== '') {
            if (isset($seen[$key])) {
                $row_errors[] = "$name_column sama dengan baris {$seen[$key]} di file ini";
            } elseif (isset($existing[$key])) {
                $row_errors[] = "$name_column sudah ada di master";
            }
            $seen[$key] = $row_no;
        }
        foreach ($unique_existing as $unique_column => $existing_keys) {
            $unique_key = mb_strtolower(trim((string)($data[$unique_column] ?? '')));
            if ($unique_key === '') continue;
            if (isset($unique_seen[$unique_column][$unique_key])) {
                $row_errors[] = "$unique_column sama dengan baris {$unique_seen[$unique_column][$unique_key]} di file ini";
            } elseif (isset($existing_keys[$unique_key])) {
                $row_errors[] = "$unique_column sudah ada di master";
            }
            $unique_seen[$unique_column][$unique_key] = $row_no;
        }

        if ($row_errors) {
            foreach ($row_errors as $message) {
                $errors[] = ['row' => $row_no, 'message' => $message];
            }
        } else {
            $valid[] = ['row' => $row_no, 'data' => $data];
        }
    }

    return ['total' => count($parsed['rows']), 'valid' => $valid, 'errors' => $errors];
}

/** Menulis seluruh baris valid dalam satu transaksi. Kolom berasal dari spesifikasi, bukan dari input. */
function masterImportCommit($conn, string $company_id, string $username, array $spec, array $valid): int {
    txBegin($conn);
    try {
        foreach ($valid as $item) {
            $columns = array_keys($item['data']);
            $id      = generateUUID();
            $now     = date('Y-m-d H:i:s');
            $sql     = 'INSERT INTO ' . APP_SCHEMA . ".{$spec['table']} (id, company_id, " . implode(', ', $columns)
                . ', created_by, created_at) VALUES (' . implode(', ', array_fill(0, count($columns) + 4, '?')) . ')';
            dbExec($conn, $sql, [$id, $company_id, ...array_values($item['data']), $username, $now]);
            insertAuditLog($conn, $company_id, $spec['audit_module'], $id, 'created', $username);
        }
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    return count($valid);
}

/**
 * Handler POST /{master}/import. Body: {"csv": "...", "dry_run": true}. dry_run default true.
 * Commit ditolak (422) bila ada satu pun baris yang tidak valid.
 */
function handleMasterCsvImport($conn, string $master, array $input, string $company_id, string $username): void {
    $spec = masterImportSpec($master);
    if (empty($spec['import'])) {
        jsonResponse(404, "Import tidak tersedia untuk $master");
        return;
    }
    $csv = $input['csv'] ?? null;
    if (!is_string($csv) || trim($csv) === '') {
        jsonResponse(400, 'csv is required');
        return;
    }
    if (strlen($csv) > MASTER_IMPORT_MAX_BYTES) {
        jsonResponse(400, 'Ukuran CSV maksimal 1 MB');
        return;
    }

    $dry_run = !in_array($input['dry_run'] ?? true, [false, 'false', 0, '0'], true);
    $plan    = masterImportPlan($conn, $company_id, $spec, $csv);

    $inserted = 0;
    if (!$dry_run) {
        if ($plan['errors']) {
            jsonResponse(422, 'Import dibatalkan: masih ada baris yang tidak valid', [
                'dry_run' => false, 'total_rows' => $plan['total'], 'valid_rows' => count($plan['valid']),
                'inserted' => 0, 'errors' => $plan['errors'],
            ]);
            return;
        }
        $inserted = masterImportCommit($conn, $company_id, $username, $spec, $plan['valid']);
    }

    jsonResponse($dry_run ? 200 : 201, $dry_run ? 'Dry-run import selesai' : 'Import berhasil', [
        'dry_run'    => $dry_run,
        'total_rows' => $plan['total'],
        'valid_rows' => count($plan['valid']),
        'inserted'   => $inserted,
        'errors'     => $plan['errors'],
    ]);
}

/**
 * Handler POST /{master}/{id}/restore: mengembalikan baris soft-delete. Ditolak bila nama sudah dipakai
 * data aktif, supaya tidak ada dua master aktif dengan nama yang sama.
 */
function handleMasterRestore($conn, string $master, string $id, string $company_id, string $username): void {
    $spec        = masterImportSpec($master);
    $name_column = $spec['name_column'];
    $table       = APP_SCHEMA . ".{$spec['table']}";

    $row = dbOne($conn, "SELECT id, $name_column AS name, deleted_at FROM $table WHERE id = ? AND company_id = ? LIMIT 1", [$id, $company_id]);
    if (!$row) {
        jsonResponse(404, 'Data tidak ditemukan');
        return;
    }
    if ($row['deleted_at'] === null) {
        jsonResponse(409, 'Data tidak dalam status terhapus');
        return;
    }
    $clash = dbOne($conn, "SELECT id FROM $table WHERE company_id = ? AND deleted_at IS NULL
        AND LOWER(TRIM($name_column)) = LOWER(TRIM(?)) LIMIT 1", [$company_id, (string)$row['name']]);
    if ($clash) {
        jsonResponse(409, 'Tidak bisa dipulihkan: nama sudah dipakai data aktif');
        return;
    }

    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE $table SET deleted_at = NULL, updated_by = ?, updated_at = ? WHERE id = ? AND company_id = ?",
        [$username, $now, $id, $company_id]);
    insertAuditLog($conn, $company_id, $spec['audit_module'], $id, 'restored', $username);
    jsonResponse(200, 'Data berhasil dipulihkan', ['id' => $id]);
}
