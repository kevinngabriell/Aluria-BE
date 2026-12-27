<?php
// BE-TRX-21 (PPN & selisih harga): pemisahan nilai faktur dan bagian retur. Fungsi di file ini murni
// (tanpa database) supaya bisa diuji lewat tests/transaction_rules_test.php.
//
// Pembelian (PI), per item, dalam mata uang faktur:
//   gross    = total item (sudah termasuk PPN)
//   vat      = PPN masukan
//   net      = gross - vat                  (harga sebelum PPN)
//   po_net   = qty x harga PO, kalau item cocok dengan PO; kalau tidak = net
//   variance = net - po_net                  (selisih harga; positif kalau faktur lebih mahal dari PO)
// Jurnal PI: Dr Beban pembelian (po_net) + Dr/Cr Selisih harga (variance) + Dr PPN masukan (vat)
//            / Cr Hutang usaha (gross).
//
// Penjualan (SI), per item:
//   net = qty x harga; gross = total baris (sesuai metode pajak SI); ppn = gross - net.
// Jurnal SI: Dr Piutang (total) / Cr Pendapatan (net) + Cr PPN keluaran (total - net).
//
// Faktur lama (diposting sebelum pemisahan ini) tetap dibaca apa adanya: seluruh gross masuk ke beban
// atau pendapatan. Retur faktur lama mengikuti bentuk jurnal aslinya, jadi PPN faktur lama tidak dibalik.

require_once __DIR__ . '/sql_numeric.php';

// Toleransi selisih harga faktur terhadap harga PO, dalam persen dari nilai PO item.
// Di atas toleransi, approve PI ditolak (409). Di bawah atau sama dengan itu, selisih dicatat ke akun selisih.
const PURCHASE_PRICE_TOLERANCE_PERCENT = '2.00';

/**
 * Nama produk item yang selisih harganya melebihi toleransi. Item tanpa PO (po_net = net) tidak pernah
 * melebihi toleransi karena selisihnya nol. Mengembalikan daftar nama produk; kosong berarti aman.
 */
function purchasePriceToleranceViolations(array $splits, string $tolerance_percent = PURCHASE_PRICE_TOLERANCE_PERCENT): array {
    $names = [];
    foreach ($splits as $s) {
        $po_net = (string)$s['po_net'];
        if (bccomp($po_net, '0', MONEY_SCALE) <= 0) {
            continue;
        }
        $variance = (string)$s['variance'];
        if (bccomp($variance, '0', MONEY_SCALE) < 0) {
            $variance = bcmul($variance, '-1', MONEY_SCALE);
        }
        // |selisih| / po_net > toleransi/100  <=>  |selisih| * 100 > toleransi * po_net
        if (bccomp(bcmul($variance, '100', 6), bcmul($tolerance_percent, $po_net, 6), 6) > 0) {
            $names[] = (string)$s['product_name'];
        }
    }
    return $names;
}

/**
 * Bagian satu item retur dalam mata uang faktur.
 *
 * $kind        'purchase' | 'sales'
 * $split       hasil purchaseInvoiceItemSplits / salesInvoiceItemSplits untuk item faktur
 * $return_qty  qty yang diretur
 * $invoice_qty qty item di faktur
 * $tax_split   false untuk faktur lama (diposting kotor)
 *
 * Mengembalikan: gross (total yang berubah di AR/AP), net (sebelum PPN), ppn, expense (beban atau
 * pendapatan yang dibalik), variance (selisih harga yang dibalik). Invarian: gross = net + ppn dan
 * gross = expense + variance + ppn untuk pembelian.
 */
function invoiceReturnItemParts(string $kind, array $split, string $return_qty, string $invoice_qty, bool $tax_split): array {
    if (bccomp($invoice_qty, '0', QTY_SCALE) <= 0) {
        throw new InvalidArgumentException('invoice_qty harus lebih dari 0');
    }
    $ratio = bcdiv($return_qty, $invoice_qty, 10);

    if (!$tax_split) {
        $gross = roundMoneyHalfUp(bcmul($ratio, (string)$split['gross'], 6), MONEY_SCALE);
        return ['gross' => $gross, 'net' => $gross, 'ppn' => '0.00', 'expense' => $gross, 'variance' => '0.00'];
    }

    if ($kind === 'purchase') {
        $net     = roundMoneyHalfUp(bcmul($ratio, (string)$split['net'], 6), MONEY_SCALE);
        $ppn     = roundMoneyHalfUp(bcmul($ratio, (string)$split['vat'], 6), MONEY_SCALE);
        $expense = roundMoneyHalfUp(bcmul($ratio, (string)$split['po_net'], 6), MONEY_SCALE);
        return [
            'gross'    => bcadd($net, $ppn, MONEY_SCALE),
            'net'      => $net,
            'ppn'      => $ppn,
            'expense'  => $expense,
            'variance' => bcsub($net, $expense, MONEY_SCALE),
        ];
    }

    $net = roundMoneyHalfUp(bcmul($ratio, (string)$split['net'], 6), MONEY_SCALE);
    $ppn = roundMoneyHalfUp(bcmul($ratio, (string)$split['ppn'], 6), MONEY_SCALE);
    return ['gross' => bcadd($net, $ppn, MONEY_SCALE), 'net' => $net, 'ppn' => $ppn, 'expense' => $net, 'variance' => '0.00'];
}

/** Menjumlahkan bagian-bagian item retur. Setiap kunci di $keys dijumlah dengan skala MONEY_SCALE. */
function sumInvoiceReturnParts(array $parts_list, array $keys): array {
    $sum = array_fill_keys($keys, bcadd('0', '0', MONEY_SCALE));
    foreach ($parts_list as $p) {
        foreach ($keys as $k) {
            $sum[$k] = bcadd($sum[$k], (string)$p[$k], MONEY_SCALE);
        }
    }
    return $sum;
}
