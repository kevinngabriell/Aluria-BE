<?php

require_once __DIR__ . '/ppn.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/db.php';

// BE-97: rincian PPN per dokumen (faktur dan retur) dan export e-Faktur. Dipakai oleh reports/vat-report.
// Angka PPN per dokumen dihitung dari jurnal posted (sumber yang sama dengan rekap bulanan). DPP dan
// nomor faktur pajak dihitung dari baris dokumen. Lihat fetchVatInvoiceDetail.

// Baris dokumen per modul, dikelompokkan per id dokumen. Setiap baris punya 'dpp' dan 'ppn' (string desimal, selalu
// positif, dalam IDR). Dokumen valas dikalikan kurs faktur, sama dengan jurnalnya; unit_price ikut dikalikan.
//  - sales_invoice: DPP = qty x harga dibulatkan 2 desimal; PPN = total baris (salesInvoiceLineTotal) - DPP, sama
//    dengan pemisahan di jurnal faktur (salesInvoiceItemSplits).
//  - purchase_invoice: DPP = qty x harga dibulatkan 2 desimal (purchaseLineAmounts); PPN = kolom vat yang sudah tersimpan.
//  - sales_return / purchase_return: amount dan ppn_amount dari baris retur.
function fetchVatDocLines($conn, string $company_id, string $module, array $ids): array {
    if (!$ids) {
        return [];
    }
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $app = APP_SCHEMA;
    switch ($module) {
        case 'sales_invoice':
            $rows = dbAll($conn, "SELECT sii.sales_invoice_id AS doc_id, sii.product_id, sii.product_name,
                    sii.quantity, sii.unit_price, sii.tax AS rate, si.tax_method, si.kurs,
                    pt.ppn_percentage AS so_ppn_percentage, pt.ppn_name AS so_ppn_name
                FROM $app.sales_invoice_item sii
                JOIN $app.sales_invoice si ON si.id = sii.sales_invoice_id
                LEFT JOIN $app.sales_order so ON so.id = si.sales_order_id AND so.company_id = si.company_id
                LEFT JOIN $app.ppn_type pt ON pt.id = so.ppn_type_id
                WHERE sii.sales_invoice_id IN ($ph) AND si.company_id = ? AND sii.deleted_at IS NULL
                ORDER BY sii.created_at, sii.id", [...$ids, $company_id]);
            $default_method = getSalesInvoiceTaxMethod($conn, $company_id); // faktur lama tanpa tax_method
            foreach ($rows as &$r) {
                $r['tax_method'] = $r['tax_method'] ?: $default_method;
                [$r['dpp'], $r['ppn']] = vatSalesLineAmounts($r);
            }
            unset($r);
            break;
        case 'purchase_invoice':
            $rows = dbAll($conn, "SELECT pii.purchase_invoice_id AS doc_id, pii.product_id, pii.product_name,
                    pii.quantity, pii.unit_price, COALESCE(pii.vat, 0) AS ppn, pi.kurs
                FROM $app.purchase_invoice_item pii
                JOIN $app.purchase_invoice pi ON pi.id = pii.purchase_invoice_id
                WHERE pii.purchase_invoice_id IN ($ph) AND pi.company_id = ? AND pii.deleted_at IS NULL
                ORDER BY pii.created_at, pii.id", [...$ids, $company_id]);
            foreach ($rows as &$r) {
                $r['dpp'] = roundMoneyHalfUp(bcmul((string)$r['quantity'], (string)$r['unit_price'], 6), 2);
            }
            unset($r);
            break;
        case 'sales_return':
            $rows = dbAll($conn, "SELECT sri.sales_return_id AS doc_id, sri.product_id, sri.product_name,
                    sri.quantity, sri.unit_price, sri.amount AS dpp, sri.ppn_amount AS ppn, fi.kurs
                FROM $app.sales_return_item sri
                JOIN $app.sales_return sr ON sr.id = sri.sales_return_id
                LEFT JOIN $app.sales_invoice fi ON fi.id = sr.sales_invoice_id
                WHERE sri.sales_return_id IN ($ph) AND sr.company_id = ? AND sri.deleted_at IS NULL
                ORDER BY sri.created_at, sri.id", [...$ids, $company_id]);
            break;
        case 'purchase_return':
            $rows = dbAll($conn, "SELECT pri.purchase_return_id AS doc_id, pri.product_id, pri.product_name,
                    pri.quantity, pri.unit_price, pri.amount AS dpp, pri.ppn_amount AS ppn, fi.kurs
                FROM $app.purchase_return_item pri
                JOIN $app.purchase_return pr ON pr.id = pri.purchase_return_id
                LEFT JOIN $app.purchase_invoice fi ON fi.id = pr.purchase_invoice_id
                WHERE pri.purchase_return_id IN ($ph) AND pr.company_id = ? AND pri.deleted_at IS NULL
                ORDER BY pri.created_at, pri.id", [...$ids, $company_id]);
            break;
        default:
            throw new InvalidArgumentException("Modul PPN tidak dikenal: $module");
    }

    $grouped = [];
    foreach ($rows as $r) {
        $grouped[$r['doc_id']][] = vatLineToIdr($r);
    }
    return $grouped;
}

// DPP dan PPN satu baris faktur penjualan. Rumus total baris hanya ada di salesInvoiceLineTotal (ppn.php), termasuk
// aturan 11/12, supaya rincian PPN tidak punya rumus kedua yang bisa berbeda dari jurnal.
function vatSalesLineAmounts(array $r): array {
    $dpp   = roundMoneyHalfUp(bcmul((string)$r['quantity'], (string)$r['unit_price'], 6), 2);
    $total = roundMoneyHalfUp(salesInvoiceLineTotal((string)$r['quantity'], (string)$r['unit_price'], (string)$r['rate'],
        (string)$r['tax_method'], isset($r['so_ppn_percentage']) ? (float)$r['so_ppn_percentage'] : null, $r['so_ppn_name'] ?? null), 2);
    return [$dpp, bcsub($total, $dpp, 2)];
}

// Nilai baris ke IDR memakai kurs faktur. Kurs kosong atau nol berarti IDR (kurs 1), sama dengan jurnal.
function vatLineToIdr(array $line): array {
    $kurs = (string)($line['kurs'] ?? '');
    if ($kurs === '' || bccomp($kurs, '0', 6) <= 0 || bccomp($kurs, '1', 6) === 0) {
        return $line;
    }
    $line['unit_price'] = bcmul((string)$line['unit_price'], $kurs, 6);
    $line['dpp']        = roundMoneyHalfUp(bcmul((string)$line['dpp'], $kurs, 6), 2);
    $line['ppn']        = roundMoneyHalfUp(bcmul((string)$line['ppn'], $kurs, 6), 2);
    return $line;
}

// DPP bertanda untuk rekap, mengikuti arah PPN di jurnal:
//   faktur terbit di rentang ini      : +DPP
//   faktur void di rentang ini        : -DPP (masuk masa pajak bulan void, bukan bulan faktur)
//   terbit dan void di rentang ini    : 0
//   retur                             : kebalikannya (retur mengurangi DPP, pembatalan retur menambah lagi)
// $issued dan $voided = jumlah jurnal asli dan jurnal pembalik dokumen itu di dalam rentang.
function vatSignedDpp(string $dpp, bool $is_return, int $issued, int $voided): string {
    $sign = ($issued - $voided) * ($is_return ? -1 : 1);
    return bcadd(bcmul($dpp, (string)$sign, 2), '0', 2);
}

// Total DPP dan PPN bertanda untuk satu sisi ('output' | 'input') dari baris fetchVatInvoiceDetail.
function vatSideTotals(array $rows, string $side): array {
    $sum = ['dpp' => '0.00', 'ppn' => '0.00'];
    foreach ($rows as $r) {
        if ($r['side'] !== $side) {
            continue;
        }
        $sum['dpp'] = bcadd($sum['dpp'], (string)$r['dpp'], 2);
        $sum['ppn'] = bcadd($sum['ppn'], (string)$r['ppn'], 2);
    }
    return $sum;
}

// Jumlah DPP per dokumen dari baris dokumen.
function sumVatDocDpp(array $grouped): array {
    $out = [];
    foreach ($grouped as $doc_id => $lines) {
        $sum = '0.00';
        foreach ($lines as $l) {
            $sum = bcadd($sum, (string)$l['dpp'], 2);
        }
        $out[$doc_id] = $sum;
    }
    return $out;
}

// Header dokumen untuk rincian PPN, per modul. Retur mengambil nomor faktur pajak dari faktur asalnya.
// Kolom yang tidak ada di modul (metode pajak pembelian) dikembalikan NULL.
function fetchVatDocInfo($conn, string $company_id, string $module, array $ids): array {
    if (!$ids) {
        return [];
    }
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $app = APP_SCHEMA;
    $sql = match ($module) {
        'sales_invoice' => "SELECT si.id, si.invoice_display_number AS invoice_number, si.invoice_date,
                si.tax_invoice_number, si.tax_method, c.customer_name AS partner_name
            FROM $app.sales_invoice si LEFT JOIN $app.customer c ON c.id = si.customer_id
            WHERE si.id IN ($ph) AND si.company_id = ?",
        'sales_return' => "SELECT sr.id, sr.return_display_number AS invoice_number, sr.return_date AS invoice_date,
                fi.tax_invoice_number, fi.tax_method, c.customer_name AS partner_name
            FROM $app.sales_return sr
            LEFT JOIN $app.sales_invoice fi ON fi.id = sr.sales_invoice_id
            LEFT JOIN $app.customer c ON c.id = sr.customer_id
            WHERE sr.id IN ($ph) AND sr.company_id = ?",
        'purchase_invoice' => "SELECT pi.id, pi.invoice_display_number AS invoice_number, pi.invoice_date,
                pi.tax_invoice_number, NULL AS tax_method, s.supplier_name AS partner_name
            FROM $app.purchase_invoice pi LEFT JOIN $app.supplier s ON s.id = pi.supplier_id
            WHERE pi.id IN ($ph) AND pi.company_id = ?",
        'purchase_return' => "SELECT pr.id, pr.return_display_number AS invoice_number, pr.return_date AS invoice_date,
                fi.tax_invoice_number, NULL AS tax_method, s.supplier_name AS partner_name
            FROM $app.purchase_return pr
            LEFT JOIN $app.purchase_invoice fi ON fi.id = pr.purchase_invoice_id
            LEFT JOIN $app.supplier s ON s.id = pr.supplier_id
            WHERE pr.id IN ($ph) AND pr.company_id = ?",
        default => throw new InvalidArgumentException("Modul PPN tidak dikenal: $module"),
    };
    $info = [];
    foreach (dbAll($conn, $sql, [...$ids, $company_id]) as $r) {
        $info[$r['id']] = $r;
    }
    return $info;
}

// Rincian PPN per dokumen: faktur dan retur, penjualan (PPN keluaran) dan pembelian (PPN masukan).
// Satu baris per dokumen yang punya jurnal PPN posted dalam rentang tanggal. PPN memakai baris jurnal yang sama
// dengan rekap bulanan (postedLedgerSubquery: posted, tanggal dalam rentang, modul faktur/retur dan pembalikannya),
// sehingga jumlah PPN rincian selalu sama dengan total rekap. Dokumen dengan jurnal pembalik (<modul>_void) di dalam
// rentang ditandai 'Dibatalkan'. Pembalik yang jatuh di luar rentang tidak ikut, sama seperti di rekap bulanan.
// DPP dihitung dari baris dokumen (lihat fetchVatDocLines), bukan dari jurnal, dan diberi tanda yang sama dengan PPN-nya
// (vatSignedDpp), sehingga total DPP bisa dijumlahkan langsung.
function fetchVatInvoiceDetail($conn, string $company_id, ?string $output_id, ?string $input_id, string $date_from, string $date_to): array {
    $sources = [
        // Koreksi PPN faktur 11/12 (scripts/correct_sales_ppn_11_12.php) mengubah PPN fakturnya tanpa mengubah DPP.
        ['module' => 'sales_invoice',    'side' => 'output', 'account' => $output_id, 'jenis' => 'Faktur',
         'corrections' => ['sales_invoice_tax_correction']],
        ['module' => 'sales_return',     'side' => 'output', 'account' => $output_id, 'jenis' => 'Retur'],
        ['module' => 'purchase_invoice', 'side' => 'input',  'account' => $input_id,  'jenis' => 'Faktur'],
        ['module' => 'purchase_return',  'side' => 'input',  'account' => $input_id,  'jenis' => 'Retur'],
    ];
    $rows = [];
    foreach ($sources as $src) {
        if ($src['account'] === null) {
            continue;
        }
        $base = $src['module'];
        $void = $base . '_void';
        $modules      = [$base, $void, ...($src['corrections'] ?? [])];
        $placeholders = implode(',', array_fill(0, count($modules), '?'));
        $per_doc = dbAll($conn, "SELECT gj.source_document_id, SUM(gjd.amount) AS net,
                COUNT(DISTINCT CASE WHEN gj.source_module = ? THEN gj.id END) AS issued_count,
                COUNT(DISTINCT CASE WHEN gj.source_module = ? THEN gj.id END) AS void_count
            FROM " . APP_SCHEMA . ".general_journal_detail gjd
            JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            WHERE gjd.deleted_at IS NULL AND gjd.account_code_id = ? AND gj.company_id = ?
              AND gj.source_module IN ($placeholders) AND gj.transaction_date BETWEEN ? AND ?
            GROUP BY gj.source_document_id",
            [$base, $void, $src['account'], $company_id, ...$modules, $date_from, $date_to]);
        if (!$per_doc) {
            continue;
        }
        $ids   = array_column($per_doc, 'source_document_id');
        $info  = fetchVatDocInfo($conn, $company_id, $base, $ids);
        $dpp   = sumVatDocDpp(fetchVatDocLines($conn, $company_id, $base, $ids));

        foreach ($per_doc as $doc) {
            $meta   = $info[$doc['source_document_id']] ?? [];
            $voided = (int)$doc['void_count'] > 0;
            $rows[] = [
                'side'               => $src['side'],
                'jenis'              => $src['jenis'],
                'module'             => $base,
                'document_id'        => $doc['source_document_id'],
                'invoice_number'     => $meta['invoice_number'] ?? '-',
                'tax_invoice_number' => $meta['tax_invoice_number'] ?? null,
                'invoice_date'       => $meta['invoice_date'] ?? null,
                'partner_name'       => $meta['partner_name'] ?? '-',
                'tax_method'         => $meta['tax_method'] ?? null,
                'dpp'                => vatSignedDpp($dpp[$doc['source_document_id']] ?? '0.00', $src['jenis'] === 'Retur',
                    (int)$doc['issued_count'], (int)$doc['void_count']),
                'ppn'                => bcadd((string)$doc['net'], '0', 2),
                'status'             => $voided ? 'Dibatalkan' : ((int)$doc['issued_count'] === 0 ? 'Koreksi' : 'Aktif'),
            ];
        }
    }

    usort($rows, fn($a, $b) => [$a['side'], $a['jenis'], (string)$a['invoice_date'], $a['invoice_number']]
        <=> [$b['side'], $b['jenis'], (string)$b['invoice_date'], $b['invoice_number']]);
    return $rows;
}

// ── e-Faktur ──────────────────────────────────────────────────────────────────
// Export faktur pajak keluaran (penjualan) untuk unggah ke e-Faktur. Format CSV mengikuti template e-Faktur
// (baris FK faktur, LT lawan transaksi, OF objek per baris). Faktur dibatalkan dan retur tidak diekspor:
// keduanya dilaporkan lewat jalur lain di e-Faktur. Angka dibulatkan ke rupiah utuh.
// CATATAN: template impor Coretax perlu dicek ulang oleh tim pajak sebelum dipakai untuk unggah.

// Nilai pengaturan perusahaan (company_setting). Null bila belum diisi.
function vatCompanySetting($conn, string $company_id, string $key): ?string {
    $row = dbOne($conn, "SELECT setting_value FROM " . APP_SCHEMA . ".company_setting WHERE company_id = ? AND setting_key = ? LIMIT 1", [$company_id, $key]);
    $value = trim((string)($row['setting_value'] ?? ''));
    return $value === '' ? null : $value;
}

function vatCsvField($value): string {
    return str_replace([',', "\r", "\n"], ' ', trim((string)$value));
}

function vatCsvRow(array $fields): string {
    return implode(',', array_map('vatCsvField', $fields));
}

// Membuat isi CSV e-Faktur. Mengembalikan ['csv' => string, 'exported' => int, 'skipped' => [...], 'ppn_mismatch' => int].
function buildEfakturCsv($conn, string $company_id, array $data): array {
    $npwp_seller = vatCompanySetting($conn, $company_id, 'company_npwp');
    if ($npwp_seller === null) {
        throw new InvalidArgumentException("Setting company_npwp belum diisi untuk perusahaan ini (company_setting). Isi NPWP penjual dulu.");
    }
    $seller_digits = preg_replace('/\D/', '', $npwp_seller);
    $seller_name   = vatCompanySetting($conn, $company_id, 'company_name') ?? '-';
    $seller_addr   = vatCompanySetting($conn, $company_id, 'company_address') ?? '-';

    $candidates = [];
    $skipped    = [];
    foreach ($data['faktur'] as $f) {
        if ($f['side'] !== 'output' || $f['jenis'] !== 'Faktur') {
            continue; // e-Faktur hanya untuk faktur penjualan; retur dan pembelian bukan faktur keluaran
        }
        if ($f['status'] !== 'Aktif') {
            $skipped[] = ['invoice' => $f['invoice_number'], 'reason' => $f['status'] === 'Koreksi' ? 'Koreksi PPN faktur bulan lain, buat faktur pajak pengganti' : 'Dibatalkan'];
            continue;
        }
        $digits = preg_replace('/\D/', '', (string)$f['tax_invoice_number']);
        if (strlen($digits) !== 16) {
            $skipped[] = ['invoice' => $f['invoice_number'], 'reason' => 'Nomor faktur pajak kosong atau bukan 16 digit'];
            continue;
        }
        $candidates[] = $f + ['digits' => $digits];
    }

    $ids    = array_column($candidates, 'document_id');
    $lines  = fetchVatDocLines($conn, $company_id, 'sales_invoice', $ids);
    $buyers = [];
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        foreach (dbAll($conn, "SELECT si.id, c.npwp, c.tax_invoice_name, c.tax_invoice_address, c.customer_name, c.customer_address
                FROM " . APP_SCHEMA . ".sales_invoice si LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id
                WHERE si.id IN ($ph)", $ids) as $b) {
            $buyers[$b['id']] = $b;
        }
    }

    $out      = [];
    $mismatch = 0;
    $exported = 0;
    foreach ($candidates as $f) {
        $doc_lines = $lines[$f['document_id']] ?? [];
        if (!$doc_lines) {
            $skipped[] = ['invoice' => $f['invoice_number'], 'reason' => 'Tidak ada baris barang'];
            continue;
        }
        $dpp_total = '0.00';
        $ppn_total = '0.00';
        foreach ($doc_lines as $l) {
            $dpp_total = bcadd($dpp_total, (string)$l['dpp'], 2);
            $ppn_total = bcadd($ppn_total, (string)$l['ppn'], 2);
        }
        // Selisih PPN baris dengan PPN jurnal bisa terjadi karena pembulatan. Dicatat, tidak diubah.
        if (bccomp(roundMoneyHalfUp($ppn_total, 0), roundMoneyHalfUp((string)$f['ppn'], 0), 0) !== 0) {
            $mismatch++;
        }

        $buyer     = $buyers[$f['document_id']] ?? [];
        $buyer_npw = preg_replace('/\D/', '', (string)($buyer['npwp'] ?? ''));
        $buyer_npw = strlen($buyer_npw) === 15 || strlen($buyer_npw) === 16 ? $buyer_npw : '000000000000000';
        $buyer_name = $buyer['tax_invoice_name'] ?: ($buyer['customer_name'] ?? '-');
        $buyer_addr = $buyer['tax_invoice_address'] ?: ($buyer['customer_address'] ?? '-');

        $date   = (string)$f['invoice_date'];
        $dd_mm  = $date !== '' ? date('d/m/Y', strtotime($date)) : '';
        $month  = $date !== '' ? (int)date('n', strtotime($date)) : 0;
        $year   = $date !== '' ? (int)date('Y', strtotime($date)) : 0;

        $out[] = vatCsvRow(['FK', substr($f['digits'], 0, 2), '0', $f['digits'], $month, $year, $dd_mm,
            $seller_digits, $seller_name, $seller_addr,
            roundMoneyHalfUp($dpp_total, 0), roundMoneyHalfUp($ppn_total, 0), '0', '', '0', '0', '0', '0', $f['invoice_number']]);
        $out[] = vatCsvRow(['LT', $buyer_npw, $buyer_name, $buyer_addr, '', '', '', '', '', '', '', '', '', '']);
        foreach ($doc_lines as $l) {
            $qty   = (string)$l['quantity'];
            $price = (string)$l['unit_price'];
            $out[] = vatCsvRow(['OF', $l['product_id'] ?: '-', $l['product_name'], roundMoneyHalfUp($price, 0), roundMoneyHalfUp($qty, 0),
                roundMoneyHalfUp(bcmul($qty, $price, 6), 0), '0', roundMoneyHalfUp((string)$l['dpp'], 0), roundMoneyHalfUp((string)$l['ppn'], 0), '0', '0']);
        }
        $exported++;
    }

    return [
        'csv'           => implode("\r\n", $out) . "\r\n",
        'exported'      => $exported,
        'skipped'       => $skipped,
        'ppn_mismatch'  => $mismatch,
    ];
}
