<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';
require_once __DIR__ . '/../../helpers/excel_export.php'; // BE-97: export rincian PPN per faktur

// BE-GAP-01: rekap PPN per bulan untuk dasar SPT Masa PPN.
//  - PPN keluaran  = saldo akun PPN KELUARAN (liabilitas) dari jurnal posted, per bulan. Retur penjualan
//                    otomatis mengurangi angka karena masuk ke jurnal yang sama.
//  - PPN masukan   = saldo akun PPN MASUKAN (aset) dari jurnal posted, per bulan.
//  - Selisih       = keluaran - masukan. Positif berarti kurang bayar, negatif berarti lebih bayar (kredit).
// BE-32: rekap hanya dari jurnal faktur, retur, dan pembalikannya (VAT_INVOICE_SOURCE_MODULES).
// Setoran dan kliring PPN tampil di 'setoran', terpisah, sehingga rekap tidak menjadi nol setelah disetor.
// Angka ini bersumber dari buku besar (postedLedgerSubquery). Rincian per faktur pajak
// (nomor seri, NPWP lawan) belum ada di Aluria dan tidak dihasilkan di sini.
// Permission memakai reports.general_ledger.view (tidak ada key baru).

// BE-32: modul yang membentuk PPN dari faktur dan retur, beserta pembalikannya (<modul>_void).
// Hanya jurnal dari modul ini yang masuk rekap PPN. Jurnal lain di akun PPN (setoran, kliring) tidak.
const VAT_INVOICE_SOURCE_MODULES = [
    'sales_invoice', 'sales_invoice_void', 'sales_return', 'sales_return_void',
    'purchase_invoice', 'purchase_invoice_void', 'purchase_return', 'purchase_return_void',
];

// Mutasi PPN per bulan dan akun. $invoice_only = true: jurnal faktur dan retur saja. false: sisanya (setoran).
function fetchVatMonthlyNet($conn, string $company_id, array $account_ids, string $date_from, string $date_to, bool $invoice_only): array {
    if (!$account_ids) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($account_ids), '?'));
    $ledger = $invoice_only
        ? postedLedgerSubquery($company_id, $date_from, $date_to, VAT_INVOICE_SOURCE_MODULES)
        : postedLedgerSubquery($company_id, $date_from, $date_to, null, VAT_INVOICE_SOURCE_MODULES);
    return dbAll($conn, "SELECT DATE_FORMAT(l.transaction_date, '%Y-%m') AS ym, l.account_code_id,
            SUM(l.amount) AS net
        FROM $ledger l
        WHERE l.account_code_id IN ($placeholders)
        GROUP BY ym, l.account_code_id
        ORDER BY ym ASC", $account_ids);
}

function buildVatReportData($conn, string $company_id, $params): array {
    $date_from = isset($params['date_from']) && trim($params['date_from']) !== '' ? trim($params['date_from']) : date('Y-m-01');
    $date_to   = isset($params['date_to']) && trim($params['date_to']) !== '' ? trim($params['date_to']) : date('Y-m-d');
    foreach (['date_from' => $date_from, 'date_to' => $date_to] as $field => $value) {
        if (!isValidYmdDate($value)) {
            throw new InvalidArgumentException("$field harus berformat YYYY-MM-DD");
        }
    }
    if ($date_from > $date_to) {
        throw new InvalidArgumentException('date_from harus sebelum atau sama dengan date_to');
    }

    $output_account = findAccountByRole($conn, $company_id, 'ppn_output');
    $input_account  = findAccountByRole($conn, $company_id, 'ppn_input');
    $output_id      = $output_account['id'] ?? null;
    $input_id       = $input_account['id'] ?? null;

    $ids = array_values(array_filter([$output_id, $input_id]));
    $by_month = [];
    foreach (fetchVatMonthlyNet($conn, $company_id, $ids, $date_from, $date_to, true) as $row) {
        $ym = $row['ym'];
        $by_month[$ym] ??= ['month' => $ym, 'ppn_keluaran' => '0.00', 'ppn_masukan' => '0.00'];
        $net = bcadd((string)$row['net'], '0', 2);
        if ($row['account_code_id'] === $output_id) {
            $by_month[$ym]['ppn_keluaran'] = bcadd($by_month[$ym]['ppn_keluaran'], $net, 2); // liabilitas: normal kredit
        } elseif ($row['account_code_id'] === $input_id) {
            $by_month[$ym]['ppn_masukan'] = bcadd($by_month[$ym]['ppn_masukan'], $net, 2);   // aset: normal debit
        }
    }

    // BE-32: setoran dan kliring PPN ditampilkan sebagai baris terpisah, tidak mengurangi rekap faktur.
    $settlements = [];
    foreach (fetchVatMonthlyNet($conn, $company_id, $ids, $date_from, $date_to, false) as $row) {
        $ym = $row['ym'];
        $settlements[$ym] ??= ['month' => $ym, 'setoran_keluaran' => '0.00', 'setoran_masukan' => '0.00'];
        $net = bcadd((string)$row['net'], '0', 2);
        if ($row['account_code_id'] === $output_id) {
            $settlements[$ym]['setoran_keluaran'] = bcadd($settlements[$ym]['setoran_keluaran'], $net, 2);
        } elseif ($row['account_code_id'] === $input_id) {
            $settlements[$ym]['setoran_masukan'] = bcadd($settlements[$ym]['setoran_masukan'], $net, 2);
        }
    }

    $months = [];
    $total_output = '0.00';
    $total_input  = '0.00';
    foreach ($by_month as $m) {
        $m['selisih'] = bcsub($m['ppn_keluaran'], $m['ppn_masukan'], 2);
        $total_output = bcadd($total_output, $m['ppn_keluaran'], 2);
        $total_input  = bcadd($total_input, $m['ppn_masukan'], 2);
        $months[] = $m;
    }

    $invoices = fetchVatInvoiceDetail($conn, $company_id, $output_id, $input_id, $date_from, $date_to);

    return [
        'date_from'        => $date_from,
        'date_to'          => $date_to,
        'accounts_found'   => ['ppn_keluaran' => $output_id !== null, 'ppn_masukan' => $input_id !== null],
        'data'             => $months,
        'setoran'          => array_values($settlements),
        'faktur'           => $invoices,
        'totals'           => [
            'ppn_keluaran' => $total_output,
            'ppn_masukan'  => $total_input,
            'selisih'      => bcsub($total_output, $total_input, 2),
        ],
    ];
}

// BE-97: rincian PPN per faktur. Satu baris per faktur (penjualan = PPN keluaran, pembelian = PPN masukan) yang
// punya jurnal PPN posted dalam rentang tanggal. PPN bersih = jumlah jurnal faktur + pembalikannya, jadi faktur
// yang dibatalkan bernilai 0 dan ditandai 'Dibatalkan'. tax_method dan nomor faktur pajak diambil dari faktur penjualan.
// Dasar pengenaan pajak (DPP) belum dihitung di sini: jurnal tidak menyimpan DPP secara terpisah.
function fetchVatInvoiceDetail($conn, string $company_id, ?string $output_id, ?string $input_id, string $date_from, string $date_to): array {
    $rows = [];
    $sources = [
        ['module' => 'sales_invoice', 'account' => $output_id, 'side' => 'output'],
        ['module' => 'purchase_invoice', 'account' => $input_id, 'side' => 'input'],
    ];
    foreach ($sources as $src) {
        if ($src['account'] === null) {
            continue;
        }
        $base = $src['module'];
        $void = $base . '_void';
        // Faktur yang punya jurnal PPN di rentang tanggal. Jurnal pembalik (tanggal hari ini) ikut dijumlahkan,
        // jadi nilai bersih tetap benar walau pembalikannya jatuh di luar rentang.
        $per_doc = dbAll($conn, "SELECT gj.source_document_id, SUM(gjd.amount) AS net,
                SUM(CASE WHEN gj.source_module = ? THEN 1 ELSE 0 END) AS void_lines
            FROM " . APP_SCHEMA . ".general_journal_detail gjd
            JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            WHERE gjd.deleted_at IS NULL AND gjd.account_code_id = ? AND gj.company_id = ?
              AND gj.source_module IN (?, ?)
              AND gj.source_document_id IN (
                  SELECT gj2.source_document_id FROM " . APP_SCHEMA . ".general_journal gj2
                  JOIN " . APP_SCHEMA . ".general_journal_detail gjd2 ON gjd2.general_journal_id = gj2.id AND gjd2.deleted_at IS NULL AND gjd2.account_code_id = ?
                  WHERE gj2.company_id = ? AND gj2.source_module = ? AND gj2.transaction_status = 'posted' AND gj2.deleted_at IS NULL
                    AND gj2.transaction_date BETWEEN ? AND ?)
            GROUP BY gj.source_document_id",
            [$void, $src['account'], $company_id, $base, $void, $src['account'], $company_id, $base, $date_from, $date_to]);
        if (!$per_doc) {
            continue;
        }

        $ids          = array_column($per_doc, 'source_document_id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if ($base === 'sales_invoice') {
            $info_rows = dbAll($conn, "SELECT si.id, si.invoice_display_number AS invoice_number, si.invoice_date, si.tax_invoice_number, si.tax_method,
                    c.customer_name AS partner_name
                FROM " . APP_SCHEMA . ".sales_invoice si
                LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id
                WHERE si.id IN ($placeholders) AND si.company_id = ?", [...$ids, $company_id]);
        } else {
            $info_rows = dbAll($conn, "SELECT pi.id, pi.invoice_display_number AS invoice_number, pi.invoice_date, NULL AS tax_invoice_number, NULL AS tax_method,
                    s.supplier_name AS partner_name
                FROM " . APP_SCHEMA . ".purchase_invoice pi
                LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pi.supplier_id
                WHERE pi.id IN ($placeholders) AND pi.company_id = ?", [...$ids, $company_id]);
        }
        $info = [];
        foreach ($info_rows as $r) {
            $info[$r['id']] = $r;
        }

        foreach ($per_doc as $doc) {
            $meta = $info[$doc['source_document_id']] ?? [];
            $net  = bcadd((string)$doc['net'], '0', 2);
            $voided = (int)$doc['void_lines'] > 0;
            $rows[] = [
                'side'              => $src['side'],
                'document_id'       => $doc['source_document_id'],
                'invoice_number'    => $meta['invoice_number'] ?? '-',
                'tax_invoice_number' => $meta['tax_invoice_number'] ?? null,
                'invoice_date'      => $meta['invoice_date'] ?? null,
                'partner_name'      => $meta['partner_name'] ?? '-',
                'tax_method'        => $meta['tax_method'] ?? null,
                'ppn'               => $voided && bccomp($net, '0', 2) === 0 ? '0.00' : $net,
                'status'            => $voided ? 'Dibatalkan' : 'Aktif',
            ];
        }
    }

    usort($rows, fn($a, $b) => [$a['side'], (string)$a['invoice_date'], $a['invoice_number']] <=> [$b['side'], (string)$b['invoice_date'], $b['invoice_number']]);
    return $rows;
}

// BE-97: export rincian PPN per faktur ke xlsx (dua bagian: keluaran lalu masukan, dengan total per bagian).
function exportVatReport($conn, string $company_id, $params): void {
    $data = buildVatReportData($conn, $company_id, $params);

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('PPN per Faktur');
    $sheet->setCellValue('A1', 'RINCIAN PPN PER FAKTUR (' . $data['date_from'] . ' s.d. ' . $data['date_to'] . ')');
    $sheet->getStyle('A1')->getFont()->setBold(true);

    $headers = ['Arah', 'No Faktur', 'No Faktur Pajak', 'Tanggal', 'Partner', 'Metode Pajak', 'PPN', 'Status'];
    $sheet->fromArray($headers, null, 'A3');
    $sheet->getStyle('A3:H3')->getFont()->setBold(true);

    $row = 4;
    foreach (['output' => 'PPN Keluaran', 'input' => 'PPN Masukan'] as $side => $label) {
        $section_total = '0.00';
        foreach ($data['faktur'] as $f) {
            if ($f['side'] !== $side) {
                continue;
            }
            $sheet->setCellValue("A$row", $label);
            $sheet->setCellValue("B$row", $f['invoice_number']);
            $sheet->setCellValue("C$row", $f['tax_invoice_number'] ?? '-');
            $sheet->setCellValue("D$row", $f['invoice_date'] ?? '-');
            $sheet->setCellValue("E$row", $f['partner_name']);
            $sheet->setCellValue("F$row", $f['tax_method'] ?? '-');
            setNumericCell($sheet, "G$row", $f['ppn'], 2);
            $sheet->setCellValue("H$row", $f['status']);
            $section_total = bcadd($section_total, $f['ppn'], 2);
            $row++;
        }
        $sheet->setCellValue("F$row", 'Total ' . $label);
        setNumericCell($sheet, "G$row", $section_total, 2);
        $sheet->getStyle("F$row:G$row")->getFont()->setBold(true);
        $row += 2;
    }

    foreach (range('A', 'H') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    streamXlsx($spreadsheet, 'rincian_ppn_' . sanitizeFilename($data['date_from'] . '_' . $data['date_to']) . '.xlsx');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.general_ledger.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportVatReport($conn, $company_id, $_GET);
    } else {
        jsonResponse(200, 'VAT report found', buildVatReportData($conn, $company_id, $_GET));
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
