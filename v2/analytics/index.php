<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/permission.php';
require_once __DIR__ . '/../helpers/analytics_dates.php';
require_once __DIR__ . '/../helpers/cache.php'; // BE-94: cacheGet / cacheSet
require_once __DIR__ . '/overview.php';
require_once __DIR__ . '/sales.php';
require_once __DIR__ . '/purchase.php';
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/warehouse.php';

const ANALYTICS_ACTIONS = ['overview', 'sales', 'purchase', 'finance', 'warehouse'];

// Modul yang hasilnya dicache (BE-94): [fungsi pembangun data, pesan respons].
const ANALYTICS_CACHEABLE = [
    'overview' => ['getOverviewAnalytics', 'Overview analytics found'],
    'sales'    => ['getSalesAnalytics', 'Sales analytics found'],
    'purchase' => ['getPurchaseAnalytics', 'Purchase analytics found'],
    'finance'  => ['getFinanceAnalytics', 'Finance analytics found'],
];

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if (!$app_role_id) {
    jsonResponse(400, 'No role assigned to this account yet.');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}
if (!in_array(route_action(), ANALYTICS_ACTIONS, true)) {
    jsonResponse(404, 'Route not found');
    exit;
}

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    validateAnalyticsWindowParams($_GET) or jsonResponse(400, 'from/to must be valid YYYY-MM-DD dates, from <= to, maximum range 24 months');

    if (!userHasPermission($conn, $app_role_id, 'analytics.' . route_action() . '.view')) {
        jsonResponse(403, 'You do not have permission to view this analytics module');
        exit;
    }

    // BE-94: overview, sales, purchase, finance dicache 60 detik per perusahaan dan parameter (helpers/cache.php).
    // Kunci memuat seluruh query string yang sudah tervalidasi, jadi rentang yang berbeda tidak tertukar.
    // Warehouse tidak dicache di sini (belum masuk cakupan BE-94).
    $action = route_action();
    if ($action === 'warehouse') {
        getWarehouseAnalytics($conn, $company_id, $_GET);
    } else {
        [$builder, $message] = ANALYTICS_CACHEABLE[$action];
        $query = $_GET;
        ksort($query);
        $cache_key = 'analytics:' . $action . ':' . $company_id . ':' . md5(json_encode($query));
        $data = cacheGet($cache_key);
        if (!is_array($data)) {
            $data = $builder($conn, $company_id, $_GET);
            cacheSet($cache_key, $data, 60);
        }
        jsonResponse(200, $message, $data);
    }

} catch (Exception $e) {
    handleModuleException($e);
}
