<?php
// BE-TRX-21 (PPN & selisih harga): akun pajak dan selisih harga pembelian.
//
// Akun dicari lewat nama (tanpa membedakan huruf besar). Kalau belum ada di chart perusahaan,
// akun dibuat otomatis di dalam transaksi pemanggil dengan kode pertama yang belum dipakai.
// Akun yang sudah ada tidak diubah.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/uuid.php';

const TAX_ACCOUNT_ROLES = [
    'ppn_input'               => ['name' => 'PPN MASUKAN',            'type' => 'asset',     'codes' => ['105-090-000', '105-091-000', '105-092-000']],
    'ppn_output'              => ['name' => 'PPN KELUARAN',           'type' => 'liability', 'codes' => ['205-090-000', '205-091-000', '205-092-000']],
    'purchase_price_variance' => ['name' => 'SELISIH HARGA PEMBELIAN', 'type' => 'expense',   'codes' => ['503-090-000', '503-091-000']],
    // Model persediaan (metode average/fifo): barang dibeli masuk persediaan, lalu pindah ke HPP saat keluar.
    'inventory'               => ['name' => 'PERSEDIAAN BARANG DAGANG', 'type' => 'asset',   'codes' => ['105-093-000', '105-094-000']],
    'cogs'                    => ['name' => 'HARGA POKOK PENJUALAN',    'type' => 'expense', 'codes' => ['501-090-000', '501-091-000']],
    // Barang sudah diterima (PR di-approve) tapi fakturnya belum masuk. Hutang sementara, dilunasi saat PI di-approve.
    'grni'                    => ['name' => 'PENERIMAAN BARANG BELUM DITAGIH', 'type' => 'liability', 'codes' => ['205-095-000', '205-096-000']],
    // Selisih hasil stok: penyesuaian, input stok manual, dan pembalikannya.
    'stock_adjustment'        => ['name' => 'SELISIH PERSEDIAAN',      'type' => 'expense', 'codes' => ['503-092-000', '503-093-000']],
    // Diskon pelunasan pelanggan: kontra pendapatan (tipe revenue, saldo debit), mengurangi penjualan bersih.
    // match_type: akun lama bernama sama tapi bertipe lain (mis. beban) tidak dipakai.
    'sales_discount'          => ['name' => 'POTONGAN PENJUALAN',      'type' => 'revenue', 'codes' => ['401-090-000', '401-091-000', '401-092-000'], 'match_type' => true],
];

function taxAccountSpec(string $role): array {
    if (!isset(TAX_ACCOUNT_ROLES[$role])) {
        throw new InvalidArgumentException("Unknown tax account role: $role");
    }
    return TAX_ACCOUNT_ROLES[$role];
}

/**
 * Mencari akun pajak tanpa membuat. Mengembalikan null bila belum ada.
 * R2-BE-75: akun dicari lewat account_role. Nama hanya dipakai untuk akun lama yang belum punya role,
 * jadi mengganti nama akun tidak membuat akun baru.
 */
function findAccountByRole($conn, string $company_id, string $role): ?array {
    $spec     = taxAccountSpec($role);
    $type_sql = !empty($spec['match_type']) ? "AND account_type = '{$spec['type']}'" : '';
    return dbOne($conn, "SELECT id, account_code, account_code_name, account_type
        FROM " . APP_SCHEMA . ".account_code
        WHERE company_id = ? AND is_active = 1 AND deleted_at IS NULL $type_sql
          AND (account_role = ? OR (account_role IS NULL AND UPPER(TRIM(account_code_name)) = ?))
        ORDER BY (account_role IS NULL) ASC, account_code ASC LIMIT 1", [$company_id, $role, $spec['name']]);
}

/** Mengembalikan akun pajak; membuatnya kalau belum ada. Harus dipanggil di dalam transaksi. */
function ensureAccountByRole($conn, string $company_id, string $role, string $username): array {
    $found = findAccountByRole($conn, $company_id, $role);
    if ($found) {
        return $found;
    }
    $spec = taxAccountSpec($role);

    $code = null;
    foreach ($spec['codes'] as $candidate) {
        // Kode dicek termasuk baris yang sudah dihapus lunak: kolom kode unik per perusahaan.
        $taken = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".account_code WHERE company_id = ? AND account_code = ? LIMIT 1",
            [$company_id, $candidate]);
        if (!$taken) {
            $code = $candidate;
            break;
        }
    }
    if ($code === null) {
        throw new BusinessRuleException("Kode akun untuk {$spec['name']} sudah terpakai semua. Buat akun ini manual di master akun", 422);
    }

    $id  = generateUUID();
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".account_code
            (id, company_id, account_code, account_code_name, account_code_name_alias, account_type, account_role, is_active, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)",
            [$id, $company_id, $code, $spec['name'], $spec['name'], $spec['type'], $role, $username, $now]);
    insertAuditLog($conn, $company_id, 'account_code', $id, 'created', $username);

    return ['id' => $id, 'account_code' => $code, 'account_code_name' => $spec['name'], 'account_type' => $spec['type']];
}

/**
 * Satu baris jurnal dari sisi debit, dengan tanda sesuai konvensi postGeneralJournalEntry:
 * akun aset/beban normalnya debit (positif = debit); akun lainnya normalnya kredit (positif = kredit).
 * $debit negatif berarti sisi kredit.
 */
function journalDebitLine($conn, string $company_id, string $account_code_id, string $debit): array {
    $row = dbOne($conn, "SELECT account_type FROM " . APP_SCHEMA . ".account_code
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$account_code_id, $company_id]);
    if (!$row) {
        throw new RuntimeException("Account code not found: $account_code_id");
    }
    $debit_normal = in_array($row['account_type'], ['asset', 'expense'], true);
    return ['account_code_id' => $account_code_id, 'amount' => $debit_normal ? $debit : bcmul($debit, '-1', MONEY_SCALE)];
}

/**
 * Apakah jurnal asal dokumen ini memakai pemisahan PPN/selisih (dibentuk setelah v76).
 * Faktur lama tidak punya baris di akun-akun ini, jadi dianggap diposting kotor.
 */
function invoiceJournalHasTaxSplit($conn, string $company_id, string $source_module, string $document_id, array $roles): bool {
    $ids = [];
    foreach ($roles as $role) {
        $acc = findAccountByRole($conn, $company_id, $role);
        if ($acc) {
            $ids[] = $acc['id'];
        }
    }
    if (empty($ids)) {
        return false;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $row = dbOne($conn, "SELECT COUNT(*) AS c FROM " . APP_SCHEMA . ".general_journal_detail d
        JOIN " . APP_SCHEMA . ".general_journal j ON j.id = d.general_journal_id
        WHERE j.company_id = ? AND j.source_module = ? AND j.source_document_id = ?
          AND d.account_code_id IN ($placeholders)", [$company_id, $source_module, $document_id, ...$ids]);
    return (int)($row['c'] ?? 0) > 0;
}
