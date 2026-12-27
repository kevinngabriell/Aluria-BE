<?php
require_once __DIR__ . '/general.php';

$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri    = trim($uri, '/');
$parts  = explode('/', $uri);

// nginx's /venken-api/ location strips that segment and forwards the rest as
// /v2/{module}/... — pad it back to api/v2/... so the indices below match
// both that proxied shape and a direct /api/v2/... request.
// Route::set() runs below, so read $parts directly here: route_param(0) is still empty at this point.
if (($parts[0] ?? '') === 'v2') {
    array_unshift($parts, 'api');
}

// Modules read their segments through route_param() / route_action(), not through $parts (BE-CORE-27).
Route::set($parts);

// Expect: api / v2 / {module} / {action} [/ {sub_action} [/ {sub_id}]]
$prefix  = route_param(0);
$version = route_param(1);
$module  = route_param(2);
$action  = route_param(3);

if ($prefix !== 'api' || $version !== 'v2') {
    jsonResponse(404, 'Route not found');
}

// Route flags read by requireAuth() (rate limit tier) and checked before dispatch (BE-CORE-16).
$GLOBALS['_api_heavy'] = isHeavyApiRoute($module, $parts);
enforceJsonRequestBody($module === 'files' || ($module === 'subscription' && route_action() === 'webhook'));

switch ($module) {

    case 'account':
        $actionMap = [
            'login'            => 'login.php',
            'verify-login-otp' => 'verify-login-otp.php',
            'register'         => 'register.php',
            'register-owner'   => 'register-owner.php',
            'send-otp'         => 'send-otp.php',
            'verify-email'               => 'verify-email.php',
            'resend-email-verification'  => 'resend-email-verification.php',
            'forgot-password'  => 'forgot-password.php',
            'reset-password'   => 'reset-password.php',
            'logout'           => 'logout.php',
            'sessions'         => 'sessions.php',
            'change-password'  => 'change-password.php',
            'my-permissions'   => 'my-permissions.php',
        ];
        $file = isset($actionMap[route_action()]) ? __DIR__ . '/auth/' . $actionMap[route_action()] : null;
        if (!$file) jsonResponse(404, 'Route not found');
        require $file;
        break;

    case 'permissions':
        require __DIR__ . '/auth/permission-roles.php';
        break;

    case 'profile':
        require __DIR__ . '/profile/index.php';
        break;

    case 'company':
        require __DIR__ . '/company/index.php';
        break;

    case 'subscription':
        if (route_action() === 'webhook') {
            require __DIR__ . '/subscription/webhook.php';
        } elseif (route_action() === 'plans' || route_action() === 'owner-checkout') {
            require __DIR__ . '/subscription/public.php';
        } else {
            require __DIR__ . '/subscription/index.php';
        }
        break;

    // ── Reference lookups for transaction dropdowns (no master.*.view needed) ──
    case 'lookup':
        require __DIR__ . '/lookup/index.php';
        break;

    // Deploy health check and smoke test (R2-BE-39). No login, no data.
    case 'health':
        require __DIR__ . '/health/index.php';
        break;

    // ── Master data — global lookups ────────────────────────────────────────
    case 'region':
        require __DIR__ . '/master/region/index.php';
        break;
    case 'origin':
        require __DIR__ . '/master/origin/index.php';
        break;
    case 'unit-of-measure':
        require __DIR__ . '/master/unit-of-measure/index.php';
        break;
    case 'currency':
        require __DIR__ . '/master/currency/index.php';
        break;
    case 'ppn-type':
        require __DIR__ . '/master/ppn-type/index.php';
        break;
    case 'purchase-status':
        require __DIR__ . '/master/purchase-status/index.php';
        break;
    case 'purchase-type':
        require __DIR__ . '/master/purchase-type/index.php';
        break;
    case 'sales-status':
        require __DIR__ . '/master/sales-status/index.php';
        break;
    case 'ship-via':
        require __DIR__ . '/master/ship-via/index.php';
        break;
    case 'shipment-period':
        require __DIR__ . '/master/shipment-period/index.php';
        break;
    case 'payment-method':
        require __DIR__ . '/master/payment-method/index.php';
        break;
    case 'payment-term':
        require __DIR__ . '/master/payment-term/index.php';
        break;
    case 'finance-category':
        require __DIR__ . '/master/finance-category/index.php';
        break;
    case 'salary-category':
        require __DIR__ . '/master/salary-category/index.php';
        break;

    // ── Master data — tenant-scoped ─────────────────────────────────────────
    case 'account-code':
        require __DIR__ . '/master/account-code/index.php';
        break;
    case 'bank-account':
        require __DIR__ . '/master/bank-account/index.php';
        break;
    case 'customer':
        require __DIR__ . '/master/customer/index.php';
        break;
    case 'supplier':
        require __DIR__ . '/master/supplier/index.php';
        break;
    case 'product':
        require __DIR__ . '/master/product/index.php';
        break;
    case 'files':
        require __DIR__ . '/files/index.php';
        break;
    case 'document-center':
        require __DIR__ . '/master/document-center/index.php';
        break;
    case 'document-watermark':
        require __DIR__ . '/master/document-watermark/index.php';
        break;
    case 'document-signature':
        require __DIR__ . '/master/document-signature/index.php';
        break;
    case 'company-setting-menu':
        // The module index runs requireAuth() and routes .../{id}/details to details.php itself.
        require __DIR__ . '/master/company-setting-menu/index.php';
        break;
    case 'sales-target':
        require __DIR__ . '/master/sales-target/index.php';
        break;
    case 'warehouse-location':
        require __DIR__ . '/master/warehouse-location/index.php';
        break;

    // ── Purchase flow ────────────────────────────────────────────────────────
    case 'purchase-order':
        require __DIR__ . '/purchase/purchase-order/index.php';
        break;
    case 'purchase-receive':
        require __DIR__ . '/purchase/purchase-receive/index.php';
        break;
    case 'purchase-invoice':
        require __DIR__ . '/purchase/purchase-invoice/index.php';
        break;

    // ── Sales flow ────────────────────────────────────────────────────────────
    case 'sales-order':
        require __DIR__ . '/sales/sales-order/index.php';
        break;
    case 'sales-delivery':
        require __DIR__ . '/sales/sales-delivery/index.php';
        break;
    case 'sales-invoice':
        require __DIR__ . '/sales/sales-invoice/index.php';
        break;
    case 'sales-sppb':
        require __DIR__ . '/sales/sales-sppb/index.php';
        break;
    case 'sales-profit':
        require __DIR__ . '/sales/sales-profit/index.php';
        break;
    case 'landed-cost-setting': // BE-TRX-21
        require __DIR__ . '/sales/landed-cost-setting/index.php';
        break;
    case 'sales-return': // BE-TRX-21
        require __DIR__ . '/sales/sales-return/index.php';
        break;
    case 'purchase-return': // BE-TRX-21
        require __DIR__ . '/purchase/purchase-return/index.php';
        break;

    // ── Finance ──────────────────────────────────────────────────────────────
    case 'finance-transaction':
        require __DIR__ . '/finance/finance-transaction/index.php';
        break;
    case 'finance-payment':
        require __DIR__ . '/finance/finance-payment/index.php';
        break;
    case 'bank-reconciliation': // BE-96: rekonsiliasi rekening koran sederhana
        require __DIR__ . '/finance/bank-reconciliation/index.php';
        break;
    case 'general-journal':
        require __DIR__ . '/finance/general-journal/index.php';
        break;
    case 'accounting-period': // BE-TRX-21
        require __DIR__ . '/finance/accounting-period/index.php';
        break;
    case 'budget': // R2-BE-97: anggaran laba rugi per akun per bulan, dan anggaran vs realisasi
        require __DIR__ . '/finance/budget/index.php';
        break;
    case 'auto-reversal': // R2-BE-97: jurnal pembalik otomatis
        require __DIR__ . '/finance/auto-reversal/index.php';
        break;
    case 'period-adjustment': // penyesuaian persediaan dan revaluasi valas akhir bulan
        require __DIR__ . '/finance/period-adjustment/index.php';
        break;
    case 'month-end': // R2-BE-97: checklist tutup bulan (hanya baca)
        require __DIR__ . '/reports/month-end/index.php';
        break;

    // ── Warehouse ────────────────────────────────────────────────────────────
    case 'warehouse-lot':
        require __DIR__ . '/warehouse/warehouse-lot/index.php';
        break;
    case 'warehouse-transaction':
        require __DIR__ . '/warehouse/warehouse-transaction/index.php';
        break;
    case 'reorder-point':
        require __DIR__ . '/warehouse/reorder-point/index.php';
        break;
    case 'stock-report':
        require __DIR__ . '/warehouse/stock-report/index.php';
        break;
    case 'warehouse-setting':
        require __DIR__ . '/warehouse/warehouse-setting/index.php';
        break;
    case 'sales-setting':
        require __DIR__ . '/sales/sales-setting/index.php';
        break;
    case 'warehouse-summary':
        require __DIR__ . '/warehouse/warehouse-summary/index.php';
        break;
    case 'stock-card': // FE-69: kartu stok dengan saldo berjalan di BE
        require __DIR__ . '/warehouse/stock-card/index.php';
        break;
    case 'unit-cost-gaps': // K1: lot bersaldo tanpa harga beli
        require __DIR__ . '/warehouse/unit-cost-gaps/index.php';
        break;
    case 'unit-cost-fill': // K1: isi harga lot (pembelian terakhir atau manual)
        require __DIR__ . '/warehouse/unit-cost-fill/index.php';
        break;
    case 'stock-opname': // BE-103: stok opname
        require __DIR__ . '/warehouse/stock-opname/index.php';
        break;
    case 'transfer-request': // BE-103: approval transfer gudang
        require __DIR__ . '/warehouse/transfer-request/index.php';
        break;

    // ── HR ───────────────────────────────────────────────────────────────────
    case 'salary-transaction':
        require __DIR__ . '/hr/salary-transaction/index.php';
        break;
    case 'employee':
        require __DIR__ . '/hr/employee/index.php';
        break;

    // ── Audit ────────────────────────────────────────────────────────────────
    case 'audit-log':
        require __DIR__ . '/audit/audit-log/index.php';
        break;

    // ── Pushed content (Movira-managed surveys/banners/announcements) ───────
    case 'content':
        require __DIR__ . '/content/index.php';
        break;

    // ── Notification ─────────────────────────────────────────────────────────
    case 'notification':
        require __DIR__ . '/notification/index.php';
        break;
    case 'approvals':
        require __DIR__ . '/notification/approvals.php';
        break;
    case 'notification-settings':
        require __DIR__ . '/notification/settings.php';
        break;

    // ── Global search ────────────────────────────────────────────────────────
    case 'search':
        require __DIR__ . '/search/index.php';
        break;

    // ── Dashboard / reporting ────────────────────────────────────────────────
    case 'dashboard':
        require __DIR__ . '/dashboard/index.php';
        break;
    case 'analytics':
        require __DIR__ . '/analytics/index.php';
        break;

    // ── Reports ──────────────────────────────────────────────────────────────
    case 'sales-report':
        require __DIR__ . '/reports/sales-report/index.php';
        break;
    case 'ar-ap-report':
        require __DIR__ . '/reports/ar-ap-report/index.php';
        break;
    case 'profit-loss':
        require __DIR__ . '/reports/profit-loss/index.php';
        break;
    case 'balance-sheet':
        require __DIR__ . '/reports/balance-sheet/index.php';
        break;
    case 'general-ledger':
        require __DIR__ . '/reports/general-ledger/index.php';
        break;
    case 'cash-book':
        require __DIR__ . '/reports/cash-book/index.php';
        break;
    case 'trial-balance': // BE-GAP-01
        require __DIR__ . '/reports/trial-balance/index.php';
        break;
    case 'vat-report': // BE-GAP-01: rekap PPN keluaran/masukan per bulan
        require __DIR__ . '/reports/vat-report/index.php';
        break;
    case 'cash-flow': // BE-GAP-01: arus kas metode langsung
        require __DIR__ . '/reports/cash-flow/index.php';
        break;
    case 'cogs-report':
        require __DIR__ . '/reports/cogs-report/index.php';
        break;

    default:
        jsonResponse(404, 'Route not found');
}
