<?php
// BE-TRX-21: Retur pembelian (purchase_return) dan retur penjualan (sales_return).
//
// Satu helper untuk dua arah, dipilih lewat $kind ('purchase' | 'sales').
//
// Dampak fisik (stok):
//   purchase : barang dikembalikan ke supplier   -> stock_out (FIFO dari lot QC passed).
//   sales    : barang dikembalikan oleh customer -> stock_in (lot baru, qc passed, harga lot = HPP sesuai metode).
//
// Dampak keuangan (refund_method per retur):
//   credit_note : tagihan dikurangi. Baseline AP/AR (finance_payment.due_amount) turun sebesar retur.
//                 Hanya boleh bila sisa tagihan cukup.
//   cash_refund : uang dikembalikan lewat bank. Tagihan tidak berubah karena sudah lunas.
//
// Jurnal (Dr / Cr), BE-TRX-21 (PPN). Bentuk mengikuti jurnal faktur asalnya:
//   purchase credit_note : Dr Hutang usaha (total)  / Cr Beban pembelian (harga PO) + Cr Selisih harga + Cr PPN Masukan
//   purchase cash_refund : Dr Bank (total)          / Cr sama seperti di atas
//   sales    credit_note : Dr Pendapatan (net) + Dr PPN Keluaran / Cr Piutang usaha (total)
//   sales    cash_refund : Dr Pendapatan (net) + Dr PPN Keluaran / Cr Bank (total)
// total = net + PPN. Faktur yang diposting sebelum pemisahan PPN (lihat invoiceJournalHasTaxSplit)
// diretur dengan bentuk kotor, supaya jurnal balik sama persis dengan jurnal aslinya.
//
// Batasan: HPP tidak dijurnal ulang. Model jurnal saat ini tidak punya akun persediaan.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/document_common.php';
require_once __DIR__ . '/document_number.php';
require_once __DIR__ . '/document_state.php';
require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/manual_journal_rules.php';
require_once __DIR__ . '/warehouse_stock.php';
require_once __DIR__ . '/landed_cost.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/accounting_period.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/notification.php';
require_once __DIR__ . '/invoice_tax_math.php';
require_once __DIR__ . '/invoice_tax_split.php';
require_once __DIR__ . '/tax_accounts.php';
require_once __DIR__ . '/finance_payment.php';

function returnKindConfig(string $kind): array {
    $configs = [
        'purchase' => [
            'table' => 'purchase_return', 'item_table' => 'purchase_return_item', 'item_fk' => 'purchase_return_id',
            'status_table' => 'purchase_status', 'number_type' => 'purchase_return', 'number_column' => 'return_display_number',
            'number_prefix' => 'RB', 'label' => 'Retur pembelian',
            'parent' => 'purchase_invoice', 'parent_item' => 'purchase_invoice_item', 'parent_fk' => 'purchase_invoice_id',
            'parent_label' => 'Faktur pembelian', 'party' => 'supplier_id',
            'source_module' => 'purchase_return',
            'kind' => 'purchase', 'parent_source' => 'purchase_invoice',
            'tax_roles' => ['ppn_input', 'purchase_price_variance'],
        ],
        'sales' => [
            'table' => 'sales_return', 'item_table' => 'sales_return_item', 'item_fk' => 'sales_return_id',
            'status_table' => 'sales_status', 'number_type' => 'sales_return', 'number_column' => 'return_display_number',
            'number_prefix' => 'RJ', 'label' => 'Retur penjualan',
            'parent' => 'sales_invoice', 'parent_item' => 'sales_invoice_item', 'parent_fk' => 'sales_invoice_id',
            'parent_label' => 'Faktur penjualan', 'party' => 'customer_id',
            'source_module' => 'sales_return',
            'kind' => 'sales', 'parent_source' => 'sales_invoice',
            'tax_roles' => ['ppn_output'],
        ],
    ];
    if (!isset($configs[$kind])) {
        throw new InvalidArgumentException("Unknown return kind: $kind");
    }
    return $configs[$kind];
}

/** Status yang ikut menghabiskan sisa faktur: draft dan approved. Rejected dan voided tidak. */
function returnCountedStatusCodes(): array {
    return [documentStatusCode('Draft'), documentStatusCode('Approved')];
}

/**
 * Validasi item retur terhadap faktur induk. Item harus milik faktur itu, dan qty tidak boleh melebihi
 * sisa item faktur (qty faktur dikurangi retur draft/approved lain untuk item yang sama, kecuali $exclude_return_id).
 * Mengembalikan item yang sudah dilengkapi product_id, product_name, unit_price, amount.
 */
function resolveReturnItems($conn, array $cfg, string $company_id, string $parent_id, array $items, ?string $exclude_return_id): array {
    if (empty($items)) {
        throw new BusinessRuleException('Items wajib diisi', 400);
    }
    $counted = "'" . implode("','", returnCountedStatusCodes()) . "'";

    // BE-TRX-21: pemisahan PPN dan selisih harga untuk seluruh faktur induk, dihitung sekali.
    $tax_split = invoiceJournalHasTaxSplit($conn, $company_id, $cfg['parent_source'], $parent_id, $cfg['tax_roles']);
    $splits    = $cfg['kind'] === 'purchase'
        ? purchaseInvoiceItemSplits($conn, $company_id, $parent_id)
        : salesInvoiceItemSplits($conn, $company_id, $parent_id);

    $resolved = [];
    $seen_invoice_items = [];
    foreach (array_values($items) as $i => $item) {
        $n = $i + 1;
        $invoice_item_id = trim((string)($item['invoice_item_id'] ?? ''));
        if ($invoice_item_id === '') {
            throw new BusinessRuleException("Item $n: invoice_item_id wajib diisi", 400);
        }
        // BE-14: satu item faktur hanya boleh muncul sekali per retur. Qty dibandingkan sisa per baris,
        // jadi dua baris untuk item yang sama bisa melampaui sisa.
        if (isset($seen_invoice_items[$invoice_item_id])) {
            throw new BusinessRuleException("Item $n: invoice_item_id $invoice_item_id sudah dipakai di baris sebelumnya. Gabungkan qty-nya dalam satu baris", 400);
        }
        $seen_invoice_items[$invoice_item_id] = true;
        $quantity = sqlPositiveDecimal($item['quantity'] ?? '', 'quantity');

        $src = dbOne($conn, "SELECT ii.id, ii.product_id, ii.product_name, ii.quantity, ii.unit_price
            FROM " . APP_SCHEMA . ".{$cfg['parent_item']} ii
            JOIN " . APP_SCHEMA . ".{$cfg['parent']} p ON p.id = ii.{$cfg['parent_fk']}
            WHERE ii.id = ? AND ii.{$cfg['parent_fk']} = ? AND p.company_id = ? AND ii.deleted_at IS NULL LIMIT 1",
            [$invoice_item_id, $parent_id, $company_id]);
        if (!$src) {
            throw new BusinessRuleException("Item $n: item tidak ditemukan pada {$cfg['parent_label']} ini", 404);
        }

        $params = [$invoice_item_id];
        $exclude_sql = '';
        if ($exclude_return_id !== null) {
            $exclude_sql = ' AND r.id <> ?';
            $params[]    = $exclude_return_id;
        }
        $used = dbOne($conn, "SELECT COALESCE(SUM(ri.quantity), 0) AS used
            FROM " . APP_SCHEMA . ".{$cfg['item_table']} ri
            JOIN " . APP_SCHEMA . ".{$cfg['table']} r ON r.id = ri.{$cfg['item_fk']}
            LEFT JOIN " . APP_SCHEMA . ".{$cfg['status_table']} rs ON rs.id = r.status_id
            WHERE ri.invoice_item_id = ? AND r.deleted_at IS NULL AND ri.deleted_at IS NULL
              AND COALESCE(rs.status_code, '') IN ($counted)$exclude_sql", $params);
        $remaining = bcsub((string)$src['quantity'], (string)($used['used'] ?? '0'), 3);
        if (bccomp($quantity, $remaining, 3) > 0) {
            throw new BusinessRuleException("Qty retur {$src['product_name']} melebihi sisa faktur (sisa $remaining)", 409);
        }

        if (!isset($splits[$invoice_item_id])) {
            throw new BusinessRuleException("Item $n: pemisahan PPN untuk item ini tidak ditemukan", 422);
        }
        $parts      = invoiceReturnItemParts($cfg['kind'], $splits[$invoice_item_id], $quantity, (string)$src['quantity'], $tax_split);
        $unit_price = bcadd((string)$src['unit_price'], '0', 4);
        $resolved[] = [
            'invoice_item_id' => $invoice_item_id,
            'product_id'      => $src['product_id'],
            'product_name'    => $src['product_name'],
            'quantity'        => $quantity,
            'unit_price'      => $unit_price,
            'amount'          => $parts['net'],      // sebelum PPN
            'ppn_amount'      => $parts['ppn'],
            'gross'           => $parts['gross'],    // sebelum PPN + PPN: yang mengubah AR/AP
            'expense'         => $parts['expense'],  // beban pembelian atau pendapatan yang dibalik
            'variance'        => $parts['variance'], // selisih harga yang dibalik (pembelian)
        ];
    }
    return $resolved;
}

/** Jumlah retur dalam mata uang faktur: net (sebelum PPN), ppn, gross (yang mengubah AR/AP), expense, variance. */
function returnTotals(array $resolved): array {
    $sum = sumInvoiceReturnParts($resolved, ['amount', 'ppn_amount', 'gross', 'expense', 'variance']);
    return [
        'net'      => $sum['amount'],
        'ppn'      => $sum['ppn_amount'],
        'gross'    => $sum['gross'],
        'expense'  => $sum['expense'],
        'variance' => $sum['variance'],
    ];
}

function createReturnDocument($conn, string $kind, array $input, string $username, string $company_id): void {
    $cfg = returnKindConfig($kind);

    $parent_id = trim((string)($input[$cfg['parent_fk']] ?? ''));
    if ($parent_id === '') {
        jsonResponse(400, "{$cfg['parent_fk']} wajib diisi");
        return;
    }
    $return_date = sqlDate($input['return_date'] ?? '', 'return_date');
    $refund      = trim((string)($input['refund_method'] ?? ''));
    if (!in_array($refund, ['credit_note', 'cash_refund'], true)) {
        jsonResponse(400, 'refund_method harus credit_note atau cash_refund');
        return;
    }
    $bank_account_id = trim((string)($input['bank_account_id'] ?? ''));
    if ($refund === 'cash_refund' && $bank_account_id === '') {
        jsonResponse(400, 'bank_account_id wajib diisi untuk cash_refund');
        return;
    }
    $location_id = trim((string)($input['location_id'] ?? ''));
    if ($location_id === '') {
        jsonResponse(400, 'location_id wajib diisi (gudang tempat barang dikeluarkan/diterima kembali)');
        return;
    }

    assertAccountingPeriodOpen($conn, $company_id, $return_date);

    // BE-69: lokasi, rekening bank, dan status faktur induk diperiksa saat draft dibuat, bukan saat approve.
    // Draft yang tidak mungkin disetujui tidak tersimpan.
    $parent = dbOne($conn, "SELECT p.id, p.{$cfg['party']} AS party, st.status_code AS parent_status_code
        FROM " . APP_SCHEMA . ".{$cfg['parent']} p
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['status_table']} st ON st.id = p.status_id
        WHERE p.id = ? AND p.company_id = ? AND p.deleted_at IS NULL LIMIT 1", [$parent_id, $company_id]);
    if (!$parent) {
        jsonResponse(404, "{$cfg['parent_label']} not found");
        return;
    }
    if (($parent['parent_status_code'] ?? '') !== documentStatusCode('Approved')) {
        jsonResponse(409, "{$cfg['parent_label']} harus Approved sebelum retur dibuat");
        return;
    }
    if (!isTenantRefValid($conn, 'warehouse_location', $location_id, $company_id)) {
        jsonResponse(404, 'Warehouse location not found');
        return;
    }
    if ($refund === 'cash_refund' && !isTenantRefValid($conn, 'bank_account', $bank_account_id, $company_id)) {
        jsonResponse(404, 'Bank account not found');
        return;
    }

    $resolved = resolveReturnItems($conn, $cfg, $company_id, $parent_id, is_array($input['items'] ?? null) ? $input['items'] : [], null);
    $totals   = returnTotals($resolved);
    $total    = $totals['gross'];
    $draft_id = getDocumentStatusId($conn, APP_SCHEMA . '.' . $cfg['status_table'], 'Draft');
    if (!$draft_id) {
        jsonResponse(500, 'Default status "Draft" is not configured');
        return;
    }

    $now       = date('Y-m-d H:i:s');
    $return_id = generateUUID();
    $code      = getCompanyCode($conn, $company_id) ?: 'CO';

    txBegin($conn);
    try {
        $number = allocateDocumentNumber($conn, $company_id, $cfg['number_type'], DOCUMENT_NUMBER_NO_TYPE,
            $cfg['number_prefix'] . "-$code-" . substr(str_replace('-', '', $return_date), 0, 6) . '-{seq}', 5, $username);

        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".{$cfg['table']}
                (id, company_id, {$cfg['number_column']}, {$cfg['parent_fk']}, {$cfg['party']}, return_date, refund_method,
                 bank_account_id, location_id, notes, total_amount, ppn_amount, status_id, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$return_id, $company_id, $number, $parent_id, $parent['party'], $return_date, $refund,
                 $refund === 'cash_refund' ? $bank_account_id : null, $location_id,
                 trim((string)($input['notes'] ?? '')) !== '' ? trim((string)$input['notes']) : null,
                 $total, $totals['ppn'], $draft_id, $username, $now]);

        foreach ($resolved as $r) {
            dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".{$cfg['item_table']}
                    (id, {$cfg['item_fk']}, invoice_item_id, product_id, product_name, quantity, unit_price, amount, ppn_amount, created_by, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [generateUUID(), $return_id, $r['invoice_item_id'], $r['product_id'], $r['product_name'],
                     $r['quantity'], $r['unit_price'], $r['amount'], $r['ppn_amount'], $username, $now]);
        }
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }

    // R2-BE-112: permintaan approval untuk retur yang baru dibuat.
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_pending',
        'source_module'      => $cfg['source_module'],
        'source_document_id' => $return_id,
        'title'              => "{$cfg['label']} Menunggu Approval",
        'body'               => "Dokumen {$cfg['label']} *$number* membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
        'created_by'         => $username,
        'recipients'         => resolveApprovalRecipients($conn, $company_id, $cfg['source_module']),
    ]);

    jsonResponse(201, "{$cfg['label']} created", ['id' => $return_id, 'return_display_number' => $number]);
}

// Mata uang faktur induk untuk kolom currency_name di daftar dan detail retur (FE-50). Retur tidak menyimpan
// mata uang sendiri: total retur dihitung dari harga item faktur, jadi ikut mata uang faktur (lewat order untuk pembelian).
function returnCurrencySelectSql(array $cfg): string {
    $schema = APP_SCHEMA;
    if ($cfg['kind'] === 'purchase') {
        return "(SELECT cur.currency_name FROM $schema.purchase_invoice pi
            JOIN $schema.purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
            LEFT JOIN $schema.currency cur ON cur.id = po.currency_id
            WHERE pi.id = r.{$cfg['parent_fk']} LIMIT 1) AS currency_name";
    }
    return "(SELECT cur.currency_name FROM $schema.sales_invoice si
        LEFT JOIN $schema.currency cur ON cur.id = si.currency_id
        WHERE si.id = r.{$cfg['parent_fk']} LIMIT 1) AS currency_name";
}

function listReturnDocuments($conn, string $kind, string $company_id, array $params): void {
    $cfg    = returnKindConfig($kind);
    $page   = max(1, (int)($params['page'] ?? 1));
    $limit  = min(50, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $total = dbOne($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".{$cfg['table']} r
        WHERE r.company_id = ? AND r.deleted_at IS NULL", [$company_id]);
    $rows = dbAll($conn, "SELECT r.*, st.status_name, st.status_code,
        " . returnCurrencySelectSql($cfg) . "
        FROM " . APP_SCHEMA . ".{$cfg['table']} r
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['status_table']} st ON st.id = r.status_id
        WHERE r.company_id = ? AND r.deleted_at IS NULL
        ORDER BY r.created_at DESC LIMIT $limit OFFSET $offset", [$company_id]);

    jsonResponse(200, "{$cfg['label']} found", [
        'data'       => $rows,
        'pagination' => [
            'total'       => (int)$total['total'],
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil(((int)$total['total']) / $limit),
        ],
    ]);
}

function getReturnDocument($conn, string $kind, string $id, string $company_id): void {
    $cfg = returnKindConfig($kind);
    $row = dbOne($conn, "SELECT r.*, st.status_name, st.status_code,
        " . returnCurrencySelectSql($cfg) . "
        FROM " . APP_SCHEMA . ".{$cfg['table']} r
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['status_table']} st ON st.id = r.status_id
        WHERE r.id = ? AND r.company_id = ? AND r.deleted_at IS NULL LIMIT 1", [$id, $company_id]);
    if (!$row) {
        jsonResponse(404, "{$cfg['label']} not found");
        return;
    }
    $row['items'] = dbAll($conn, "SELECT * FROM " . APP_SCHEMA . ".{$cfg['item_table']}
        WHERE {$cfg['item_fk']} = ? AND deleted_at IS NULL", [$id]);
    jsonResponse(200, "{$cfg['label']} found", $row);
}

/**
 * Sisa tagihan faktur (dalam mata uang faktur): baseline due dikurangi pembayaran posted.
 * BE-12: dicocokkan per pihak + nomor faktur. BE-72: baris baseline dikunci FOR UPDATE, jadi dua
 * nota kredit yang disetujui bersamaan tidak sama-sama membaca sisa yang sama. Wajib di dalam txBegin().
 */
// BE-86: pelunasan yang memakai diskon juga mengurangi tagihan (paid + diskon), sama dengan FINANCE_INVOICE_OUTSTANDING_SQL.
function invoiceOutstanding($conn, string $company_id, string $party_column, string $party_id, string $invoice_number): string {
    assertFinancePartyColumn($party_column);
    $due  = lockFinanceInvoiceDue($conn, $company_id, $party_column, $party_id, $invoice_number) ?? '0';
    $settled = dbOne($conn, "SELECT COALESCE(SUM(" . FINANCE_PAYMENT_SETTLEMENT_ROW_SQL . "), 0) AS settled
        FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NOT NULL
          AND transaction_status = 'posted' AND deleted_at IS NULL", [$company_id, $invoice_number, $party_id]);
    return bcsub($due, bcadd((string)$settled['settled'], '0', MONEY_SCALE), MONEY_SCALE);
}

/** Total pembayaran posted (paid_amount) untuk satu faktur dan pihaknya. */
function invoicePostedPaidTotal($conn, string $company_id, string $party_column, string $party_id, string $invoice_number): string {
    assertFinancePartyColumn($party_column);
    $paid = dbOne($conn, "SELECT COALESCE(SUM(paid_amount), 0) AS paid FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NOT NULL
          AND transaction_status = 'posted' AND deleted_at IS NULL", [$company_id, $invoice_number, $party_id]);
    return bcadd((string)$paid['paid'], '0', MONEY_SCALE);
}

/**
 * BE-31: cash_refund hanya boleh sebesar pembayaran posted dikurangi pengembalian kas yang sudah
 * disetujui untuk faktur itu. Dipanggil saat approve (di dalam transaksi, setelah parent dikunci).
 */
function assertCashRefundWithinPaid($conn, string $kind, string $company_id, string $parent_id, string $return_id,
        string $party_column, string $party_id, string $invoice_number, string $amount): void {
    $cfg      = returnKindConfig($kind);
    $paid     = invoicePostedPaidTotal($conn, $company_id, $party_column, $party_id, $invoice_number);
    $refunded = dbOne($conn, "SELECT COALESCE(SUM(r.total_amount), 0) AS refunded
        FROM " . APP_SCHEMA . ".{$cfg['table']} r
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['status_table']} st ON st.id = r.status_id
        WHERE r.{$cfg['parent_fk']} = ? AND r.company_id = ? AND r.refund_method = 'cash_refund'
          AND r.id <> ? AND r.deleted_at IS NULL AND st.status_code = ?",
        [$parent_id, $company_id, $return_id, documentStatusCode('Approved')]);
    $capacity = bcsub($paid, bcadd((string)$refunded['refunded'], '0', MONEY_SCALE), MONEY_SCALE);
    if (bccomp($amount, $capacity, MONEY_SCALE) > 0) {
        throw new BusinessRuleException("Pengembalian kas ($amount) melebihi pembayaran yang sudah diterima dan belum dikembalikan ($capacity). Pilih credit_note untuk sisa tagihan", 409);
    }
}

/** Mengurangi baseline due sebesar retur (credit_note). Wajib dipanggil setelah invoiceOutstanding() di transaksi yang sama. */
function reduceInvoiceDue($conn, string $company_id, string $party_column, string $party_id, string $invoice_number, string $amount, string $username): void {
    assertFinancePartyColumn($party_column);
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".finance_payment
        SET due_amount = due_amount - ?, updated_by = ?, updated_at = ?
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NULL AND deleted_at IS NULL",
        [$amount, $username, $now, $company_id, $invoice_number, $party_id]);
}

/**
 * Jurnal retur (BE-TRX-21). $parts dalam IDR:
 *   purchase: gross, expense (beban), variance (selisih harga), ppn
 *   sales   : gross, net (pendapatan), ppn
 * Akun pajak dan selisih dibuat otomatis bila belum ada dan nilainya tidak nol.
 */
function postReturnJournal($conn, string $kind, array $ret, string $company_id, string $return_id, array $parts, string $username, string $memo): void {
    $gross = (string)$parts['gross'];
    if (bccomp($gross, '0', MONEY_SCALE) <= 0) {
        return; // nilai nol tidak perlu jurnal
    }

    if ($ret['refund_method'] === 'cash_refund') {
        $bank = dbOne($conn, "SELECT account_code_id FROM " . APP_SCHEMA . ".bank_account
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$ret['bank_account_id'], $company_id]);
        if (!$bank) {
            throw new BusinessRuleException('Bank account tidak ditemukan', 404);
        }
        $main_account_id = $bank['account_code_id'];
    } else {
        $flag = $kind === 'purchase' ? 'is_default_payable' : 'is_default_receivable';
        $main = getDefaultAccountCode($conn, $company_id, $flag);
        if (!$main) {
            throw new BusinessRuleException("Akun default belum diatur: $flag", 422);
        }
        $main_account_id = $main['id'];
    }

    $lines = [];
    if ($kind === 'purchase') {
        $expense_acc = getDefaultAccountCode($conn, $company_id, 'is_default_purchase_expense');
        if (!$expense_acc) {
            throw new BusinessRuleException('Akun default belum diatur: is_default_purchase_expense', 422);
        }
        // Model persediaan: nilai barang yang dikembalikan dikeluarkan dari Persediaan, bukan beban.
        $goods_acc = isInventoryCostingEnabled($conn, $company_id)
            ? ensureAccountByRole($conn, $company_id, 'inventory', $username)
            : $expense_acc;
        $lines[] = journalDebitLine($conn, $company_id, $main_account_id, $gross);                 // Dr hutang / bank
        $lines[] = journalDebitLine($conn, $company_id, $goods_acc['id'], bcmul((string)$parts['expense'], '-1', MONEY_SCALE));
        if (bccomp((string)$parts['variance'], '0', MONEY_SCALE) !== 0) {
            $var = ensureAccountByRole($conn, $company_id, 'purchase_price_variance', $username);
            $lines[] = journalDebitLine($conn, $company_id, $var['id'], bcmul((string)$parts['variance'], '-1', MONEY_SCALE));
        }
        if (bccomp((string)$parts['ppn'], '0', MONEY_SCALE) !== 0) {
            $ppn_in = ensureAccountByRole($conn, $company_id, 'ppn_input', $username);
            $lines[] = journalDebitLine($conn, $company_id, $ppn_in['id'], bcmul((string)$parts['ppn'], '-1', MONEY_SCALE));
        }
    } else {
        $revenue_acc = getDefaultAccountCode($conn, $company_id, 'is_default_sales_revenue');
        if (!$revenue_acc) {
            throw new BusinessRuleException('Akun default belum diatur: is_default_sales_revenue', 422);
        }
        $lines[] = journalDebitLine($conn, $company_id, $main_account_id, bcmul($gross, '-1', MONEY_SCALE)); // Cr piutang / bank
        $lines[] = journalDebitLine($conn, $company_id, $revenue_acc['id'], (string)$parts['net']);          // Dr pendapatan
        if (bccomp((string)$parts['ppn'], '0', MONEY_SCALE) !== 0) {
            $ppn_out = ensureAccountByRole($conn, $company_id, 'ppn_output', $username);
            $lines[] = journalDebitLine($conn, $company_id, $ppn_out['id'], (string)$parts['ppn']);         // Dr PPN keluaran
        }
    }

    postGeneralJournalEntry($conn, $company_id, $ret['return_date'] ? substr((string)$ret['return_date'], 0, 10) : date('Y-m-d'),
        $memo, $kind === 'purchase' ? 'purchase_return' : 'sales_return', $return_id, $lines, $username);
}

/**
 * Isi approve, dipanggil di dalam withDocumentLock (transaksi sudah terbuka, status Draft sudah dikunci).
 * Mengembalikan array untuk mutate: code dan message. Audit ditulis di dalam fungsi ini (R2-BE-123).
 */
function approveReturnInTransaction($conn, string $kind, string $return_id, string $company_id, string $username): array {
    $cfg = returnKindConfig($kind);
    $schema = APP_SCHEMA;

    $ret = dbOne($conn, "SELECT * FROM $schema.{$cfg['table']} WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1",
        [$return_id, $company_id]);
    if (!$ret) {
        return ['code' => 404, 'message' => "{$cfg['label']} not found"];
    }
    $approved_id = getDocumentStatusId($conn, "$schema.{$cfg['status_table']}", 'Approved');
    if (!$approved_id) {
        return ['code' => 500, 'message' => 'Status "Approved" is not configured'];
    }

    // Faktur induk dikunci dan harus tetap Approved (belum voided, belum ditolak).
    $parent_id = $ret[$cfg['parent_fk']];
    $parent = dbOne($conn, "SELECT p.*, st.status_code AS parent_status_code
        FROM $schema.{$cfg['parent']} p
        LEFT JOIN $schema.{$cfg['status_table']} st ON st.id = p.status_id
        WHERE p.id = ? AND p.company_id = ? AND p.deleted_at IS NULL LIMIT 1 FOR UPDATE", [$parent_id, $company_id]);
    if (!$parent) {
        return ['code' => 404, 'message' => "{$cfg['parent_label']} not found"];
    }
    if (($parent['parent_status_code'] ?? '') !== documentStatusCode('Approved')) {
        return ['code' => 409, 'message' => "{$cfg['parent_label']} harus Approved sebelum retur diproses"];
    }

    // Cap ulang, dengan mengecualikan retur ini sendiri.
    $stored = dbAll($conn, "SELECT invoice_item_id, quantity FROM $schema.{$cfg['item_table']}
        WHERE {$cfg['item_fk']} = ? AND deleted_at IS NULL", [$return_id]);
    $resolved = resolveReturnItems($conn, $cfg, $company_id, $parent_id,
        array_map(fn($i) => ['invoice_item_id' => $i['invoice_item_id'], 'quantity' => $i['quantity']], $stored), $return_id);
    foreach ($resolved as $r) {
        if (empty($r['product_id'])) {
            throw new BusinessRuleException("Produk {$r['product_name']} tidak punya product_id; retur tidak bisa mengubah stok", 409);
        }
    }
    $totals = returnTotals($resolved);
    $total  = $totals['gross'];

    $return_date = substr((string)$ret['return_date'], 0, 10);
    $number      = $ret[$cfg['number_column']];
    $location_id = $ret['location_id'];

    // ── Stok ──
    if ($kind === 'purchase') {
        $lines = array_map(fn($r) => ['product_id' => $r['product_id'], 'quantity' => $r['quantity']], $resolved);
        // BE-69: retur pembelian mengeluarkan lot dari penerimaan PO faktur ini, bukan lot tertua mana pun.
        $origin_receives = dbAll($conn, "SELECT id FROM $schema.purchase_receive
            WHERE purchase_order_id = ? AND company_id = ? AND deleted_at IS NULL", [$parent['purchase_order_id'] ?? '', $company_id]);
        $origin_ids = array_column($origin_receives, 'id');
        $alloc = allocateWarehouseStockOutFifo($conn, $company_id, $lines, $location_id, $origin_ids);
        $short = [];
        foreach ($resolved as $idx => $r) {
            if (bccomp((string)($alloc['shortfalls'][$idx] ?? '0'), '0', 3) > 0) {
                $short[] = "{$r['product_name']} (kurang {$alloc['shortfalls'][$idx]})";
            }
        }
        if (!empty($short)) {
            return ['code' => 409, 'message' => 'Stok gudang tidak cukup untuk retur pembelian: ' . implode(', ', $short)];
        }
        if (!empty($alloc['items'])) {
            createWarehouseStockMovement($conn, $company_id, $username, $return_date, 'stock_out',
                $alloc['items'], 'purchase_return', $return_id, "Retur pembelian $number");
        }
    } else {
        $method = getLandedCostMethod($conn, $company_id);
        $cost_col = $method === 'fifo' ? 'unit_cost_fifo' : ($method === 'average' ? 'unit_cost_average' : null);
        $inventory = isInventoryCostingEnabled($conn, $company_id);
        $return_cost = bcadd('0', '0', 6);
        $stock_items = [];
        foreach ($resolved as $r) {
            $unit_cost = null;
            if ($cost_col !== null && !empty($parent['sales_delivery_id'])) {
                $c = dbOne($conn, "SELECT $cost_col AS cost FROM $schema.sales_delivery_item
                    WHERE sales_delivery_id = ? AND product_id = ? AND deleted_at IS NULL AND $cost_col IS NOT NULL
                    ORDER BY created_at DESC LIMIT 1", [$parent['sales_delivery_id'], $r['product_id']]);
                $unit_cost = $c['cost'] ?? null;
            } elseif (!empty($parent['sales_delivery_id'])) {
                // Metode manual: barang retur kembali ke stok dengan harga beli lot yang dulu dikirim.
                $unit_cost = deliveredLotUnitCost($conn, $company_id, (string)$parent['sales_delivery_id'], (string)$r['product_id']);
            }
            if ($inventory) {
                if ($unit_cost === null) {
                    throw new BusinessRuleException("HPP asal {$r['product_name']} tidak diketahui (Surat Jalan asal tidak punya harga). Retur tidak bisa dijurnal", 409);
                }
                $return_cost = bcadd($return_cost, bcmul((string)$r['quantity'], (string)$unit_cost, 6), 6);
            }
            $lot_id = createWarehouseLotRecord($conn, $company_id, $username, $r['product_id'], $location_id,
                $return_date, 'passed', 'sales_return', $return_id);
            if ($unit_cost !== null) {
                setWarehouseLotUnitCost($conn, $lot_id, $company_id, $unit_cost);
            }
            $stock_items[] = ['warehouse_lot_id' => $lot_id, 'product_id' => $r['product_id'], 'quantity' => $r['quantity']];
        }
        if (!empty($stock_items)) {
            createWarehouseStockMovement($conn, $company_id, $username, $return_date, 'stock_in',
                $stock_items, 'sales_return', $return_id, "Retur penjualan $number");
        }
        // Model persediaan: barang kembali masuk Persediaan dan HPP dibalik sebesar harga asalnya.
        if ($inventory) {
            // BE-15: jurnal HPP memakai source_module sendiri. Jurnal nilai retur memakai 'sales_return',
            // jadi keduanya tidak bentrok di uq_gj_source_active.
            postInventoryMovementJournal($conn, $company_id, $return_date, "HPP dibalik - Retur penjualan $number",
                'sales_return_cogs', $return_id, roundMoneyHalfUp($return_cost, MONEY_SCALE), 'inventory', 'cogs', $username);
        }
    }

    // ── Nilai rupiah ──
    // Faktur valas memakai kurs faktur untuk semua jenis retur, sama dengan jurnal fakturnya.
    $kurs = $parent['kurs'] ?? null;
    $rate = ($kurs !== null && bccomp((string)$kurs, '0', 6) > 0) ? bcadd((string)$kurs, '0', 6) : '1.000000';
    $to_idr = fn(string $v): string => roundMoneyHalfUp(bcmul($v, $rate, 6), MONEY_SCALE);
    if ($kind === 'purchase') {
        $expense_idr  = $to_idr($totals['expense']);
        $variance_idr = $to_idr($totals['variance']);
        $ppn_idr      = $to_idr($totals['ppn']);
        $net_idr      = bcadd($expense_idr, $variance_idr, MONEY_SCALE);
        $parts_idr = [
            'net' => $net_idr, 'expense' => $expense_idr, 'variance' => $variance_idr, 'ppn' => $ppn_idr,
            'gross' => bcadd($net_idr, $ppn_idr, MONEY_SCALE),
        ];
    } else {
        $net_idr = $to_idr($totals['net']);
        $ppn_idr = $to_idr($totals['ppn']);
        $parts_idr = [
            'net' => $net_idr, 'expense' => $net_idr, 'variance' => '0.00', 'ppn' => $ppn_idr,
            'gross' => bcadd($net_idr, $ppn_idr, MONEY_SCALE),
        ];
    }

    // ── Tagihan ──
    $party_column = $cfg['party'];
    $party_id     = (string)$parent[$party_column];
    if ($ret['refund_method'] === 'credit_note') {
        $outstanding = invoiceOutstanding($conn, $company_id, $party_column, $party_id, $parent['invoice_display_number']);
        if (bccomp($total, $outstanding, MONEY_SCALE) > 0) {
            return ['code' => 409, 'message' => "Nilai retur ($total) melebihi sisa tagihan ($outstanding). Pilih cash_refund"];
        }
        reduceInvoiceDue($conn, $company_id, $party_column, $party_id, $parent['invoice_display_number'], $total, $username);
    } else {
        // BE-31: pengembalian kas dibatasi pada pembayaran yang sudah diterima.
        assertCashRefundWithinPaid($conn, $kind, $company_id, $parent_id, $return_id,
            $party_column, $party_id, $parent['invoice_display_number'], $total);
    }

    $memo = "{$cfg['label']} $number - {$cfg['parent_label']} {$parent['invoice_display_number']}";
    postReturnJournal($conn, $kind, $ret, $company_id, $return_id, $parts_idr, $username, $memo);

    // Nilai final ikut disimpan: item draft bisa berbeda kalau pemisahan PPN berubah sejak draft dibuat.
    foreach ($resolved as $r) {
        dbExec($conn, "UPDATE $schema.{$cfg['item_table']} SET amount = ?, ppn_amount = ?
            WHERE {$cfg['item_fk']} = ? AND invoice_item_id = ? AND deleted_at IS NULL",
            [$r['amount'], $r['ppn_amount'], $return_id, $r['invoice_item_id']]);
    }
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE $schema.{$cfg['table']}
        SET status_id = ?, total_amount = ?, ppn_amount = ?, approved_by = ?, approved_at = ?, updated_by = ?, updated_at = ?
        WHERE id = ? AND company_id = ?",
        [$approved_id, $total, $totals['ppn'], $username, $now, $username, $now, $return_id, $company_id]);

    // R2-BE-123: audit di dalam transaksi yang sama dengan perubahan status dan jurnal.
    insertAuditLog($conn, $company_id, $cfg['table'], $return_id, 'approved', $username);

    return [
        'code'    => 200,
        'message' => "{$cfg['label']} approved successfully",
    ];
}

function approveReturnDocument($conn, string $kind, string $return_id, string $company_id, string $username): void {
    $cfg = returnKindConfig($kind);
    withDocumentLock($conn, APP_SCHEMA . '.' . $cfg['table'], APP_SCHEMA . '.' . $cfg['status_table'], $return_id, $company_id,
        ['Draft'], $cfg['label'], 'approve',
        function () use ($conn, $kind, $return_id, $company_id, $username) {
            return approveReturnInTransaction($conn, $kind, $return_id, $company_id, $username);
        }, $username);
}

function deleteDraftReturn($conn, string $kind, string $return_id, string $company_id, string $username): void {
    $cfg = returnKindConfig($kind);
    withDocumentLock($conn, APP_SCHEMA . '.' . $cfg['table'], APP_SCHEMA . '.' . $cfg['status_table'], $return_id, $company_id,
        ['Draft'], $cfg['label'], 'delete',
        function () use ($conn, $kind, $return_id, $company_id, $username, $cfg) {
            $now = date('Y-m-d H:i:s');
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".{$cfg['table']} SET deleted_at = ?, updated_by = ?, updated_at = ?
                WHERE id = ? AND company_id = ?", [$now, $username, $now, $return_id, $company_id]);
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".{$cfg['item_table']} SET deleted_at = ?
                WHERE {$cfg['item_fk']} = ?", [$now, $return_id]);
            // R2-BE-123: audit di dalam transaksi yang sama dengan penghapusan.
            insertAuditLog($conn, $company_id, $cfg['table'], $return_id, 'deleted', $username);
            return ['code' => 200, 'message' => "{$cfg['label']} deleted"];
        }, $username);
}
