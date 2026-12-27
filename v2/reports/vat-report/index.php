<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';
require_once __DIR__ . '/../../helpers/excel_export.php'; // BE-97: export rincian PPN per faktur
require_once __DIR__ . '/../../helpers/vat_detail.php'; // BE-97: rincian per dokumen, DPP, dan e-Faktur

// BE-GAP-01: rekap PPN per bulan untuk dasar SPT Masa PPN.
//  - PPN keluaran  = saldo akun PPN KELUARAN (liabilitas) dari jurnal posted, per bulan. Retur penjualan
//                    otomatis mengurangi angka karena masuk ke jurnal yang sama.
//  - PPN masukan   = saldo akun PPN MASUKAN (aset) dari jurnal posted, per bulan.
//  - Selisih       = keluaran - masukan. Positif berarti kurang bayar, negatif berarti lebih bayar (kredit).
// BE-32: rekap hanya dari jurnal faktur, retur, dan pembalikannya (VAT_INVOICE_SOURCE_MODULES).
// Setoran dan kliring PPN tampil di 'setoran', terpisah, sehingga rekap tidak menjadi nol setelah disetor.
// Angka ini bersumber dari buku besar (postedLedgerSubquery). Rincian per dokumen (faktur dan retur)
// ada di field 'faktur' dan di export xlsx (BE-97). NPWP lawan belum ada di Aluria.
// Permission memakai reports.general_ledger.view (tidak ada key baru).

// BE-32: modul yang membentuk PPN dari faktur dan retur, beserta pembalikannya (<modul>_void).
// Hanya jurnal dari modul ini yang masuk rekap PPN. Jurnal lain di akun PPN (setoran, kliring) tidak.
const VAT_INVOICE_SOURCE_MODULES = [
    'sales_invoice', 'sales_invoice_void', 'sales_return', 'sales_return_void',
    'sales_invoice_tax_correction', // koreksi faktur 11/12 yang dulu tertagih 12% (scripts/correct_sales_ppn_11_12.php)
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

    $invoices   = fetchVatInvoiceDetail($conn, $company_id, $output_id, $input_id, $date_from, $date_to);
    $dpp_output = vatSideTotals($invoices, 'output')['dpp'];
    $dpp_input  = vatSideTotals($invoices, 'input')['dpp'];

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
            // DPP bertanda dari rincian per dokumen: retur dan faktur void mengurangi.
            'dpp_keluaran' => $dpp_output,
            'dpp_masukan'  => $dpp_input,
        ],
    ];
}

// BE-97: export rincian PPN per dokumen ke xlsx (dua bagian: keluaran lalu masukan, dengan total per bagian).
function exportVatReport($conn, string $company_id, $params): void {
    $data = buildVatReportData($conn, $company_id, $params);

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('PPN per Faktur');
    $sheet->setCellValue('A1', 'RINCIAN PPN PER FAKTUR (' . $data['date_from'] . ' s.d. ' . $data['date_to'] . ')');
    $sheet->getStyle('A1')->getFont()->setBold(true);

    $headers = ['Arah', 'Jenis', 'No Dokumen', 'No Faktur Pajak', 'Tanggal', 'Partner', 'Metode Pajak', 'DPP', 'PPN', 'Status'];
    $sheet->fromArray($headers, null, 'A3');
    $sheet->getStyle('A3:J3')->getFont()->setBold(true);

    $row = 4;
    foreach (['output' => 'PPN Keluaran', 'input' => 'PPN Masukan'] as $side => $label) {
        foreach ($data['faktur'] as $f) {
            if ($f['side'] !== $side) {
                continue;
            }
            $sheet->setCellValue("A$row", $label);
            $sheet->setCellValue("B$row", $f['jenis']);
            $sheet->setCellValue("C$row", $f['invoice_number']);
            $sheet->setCellValue("D$row", $f['tax_invoice_number'] ?? '-');
            $sheet->setCellValue("E$row", $f['invoice_date'] ?? '-');
            $sheet->setCellValue("F$row", $f['partner_name']);
            $sheet->setCellValue("G$row", $f['tax_method'] ?? '-');
            setNumericCell($sheet, "H$row", $f['dpp'], 2);
            setNumericCell($sheet, "I$row", $f['ppn'], 2);
            $sheet->setCellValue("J$row", $f['status']);
            $row++;
        }
        $side_total = vatSideTotals($data['faktur'], $side);
        $sheet->setCellValue("G$row", 'Total ' . $label);
        setNumericCell($sheet, "H$row", $side_total['dpp'], 2);
        setNumericCell($sheet, "I$row", $side_total['ppn'], 2);
        $sheet->getStyle("G$row:I$row")->getFont()->setBold(true);
        $row += 2;
    }

    foreach (range('A', 'J') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    streamXlsx($spreadsheet, 'rincian_ppn_' . sanitizeFilename($data['date_from'] . '_' . $data['date_to']) . '.xlsx');
}

// BE-97: export faktur pajak keluaran ke CSV e-Faktur. Header X-Efaktur-* berisi jumlah diekspor, dilewati,
// dan selisih PPN baris vs jurnal (untuk dicek sebelum unggah).
function exportEfaktur($conn, string $company_id, $params): void {
    $data = buildVatReportData($conn, $company_id, $params);
    $res  = buildEfakturCsv($conn, $company_id, $data);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="efaktur_' . sanitizeFilename($data['date_from'] . '_' . $data['date_to']) . '.csv"');
    header('X-Efaktur-Exported: ' . $res['exported']);
    header('X-Efaktur-Skipped: ' . count($res['skipped']));
    header('X-Efaktur-Ppn-Mismatch: ' . $res['ppn_mismatch']);
    echo $res['csv'];
    exit;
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
    } elseif (route_action() === 'efaktur') {
        exportEfaktur($conn, $company_id, $_GET);
    } else {
        jsonResponse(200, 'VAT report found', buildVatReportData($conn, $company_id, $_GET));
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
