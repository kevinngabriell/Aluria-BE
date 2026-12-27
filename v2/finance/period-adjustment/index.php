<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/period_adjustment.php';

// Jurnal penyesuaian akhir bulan (lihat helpers/period_adjustment.php).
//
//   GET  /period-adjustment?month=YYYY-MM                                 -> pratinjau (reports.general_ledger.view)
//   POST /period-adjustment/closing-rate {month, currency_id, rate}       -> kurs penutupan (accounting_period.manage)
//   POST /period-adjustment/inventory {month}                             -> posting penyesuaian persediaan sampai bulan itu
//   POST /period-adjustment/fx {month}                                    -> posting revaluasi valas bulan itu

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    $conn     = getConn();
    $username = (string)currentActorId($authUser);
    $action   = route_action();

    if ($method === 'GET') {
        if (!userHasPermission($conn, $app_role_id, 'reports.general_ledger.view')) {
            jsonResponse(403, 'You do not have permission to view period adjustments');
            exit;
        }
        $month      = trim((string)($_GET['month'] ?? '')) ?: date('Y-m');
        $period_end = periodAdjustmentMonthEnd($month);
        $costing    = getLandedCostMethod($conn, $company_id);
        $inventory  = $costing === 'manual'
            ? computeInventoryAdjustment($conn, $company_id, inventoryAdjustmentDate($month))
            : ['status' => 'skip', 'message' => "Metode HPP $costing menjurnal persediaan saat barang masuk dan keluar"];
        jsonResponse(200, 'Period adjustments found', [
            'month'       => $month,
            'hpp_method'  => $costing,
            'closed'      => isAccountingPeriodClosed($conn, $company_id, $period_end),
            'period_ended'=> $period_end <= date('Y-m-d'),
            'inventory'   => $inventory,
            'fx'          => previewFxRevaluation($conn, $company_id, $period_end),
        ]);
    } elseif ($method === 'POST') {
        if (!userHasPermission($conn, $app_role_id, 'accounting_period.manage')) {
            jsonResponse(403, 'You do not have permission to post period adjustments');
            exit;
        }
        $input      = input();
        $month      = trim((string)($input['month'] ?? ''));
        $period_end = periodAdjustmentMonthEnd($month);
        if ($month > date('Y-m')) {
            throw new InvalidArgumentException('month tidak boleh di masa depan');
        }
        if ($action !== 'closing-rate' && isAccountingPeriodClosed($conn, $company_id, $period_end)) {
            throw new BusinessRuleException("Periode $month sudah ditutup", 409);
        }
        if ($action === 'closing-rate') {
            setClosingRate($conn, $company_id, trim((string)($input['currency_id'] ?? '')), $period_end, trim((string)($input['rate'] ?? '')), $username);
            jsonResponse(200, 'Closing rate saved', ['period_end' => $period_end]);
        } elseif ($action === 'inventory') {
            if (isInventoryCostingEnabled($conn, $company_id)) {
                throw new BusinessRuleException('Penyesuaian persediaan hanya untuk metode HPP manual', 409);
            }
            $result = postInventoryAdjustmentsThrough($conn, $company_id, $month, $username);
            if ($result['status'] === 'error') {
                throw new BusinessRuleException($result['message'], 409);
            }
            jsonResponse(200, 'Inventory adjustments posted', $result);
        } elseif ($action === 'fx') {
            jsonResponse(200, 'FX revaluation posted', postFxRevaluations($conn, $company_id, $period_end, $username));
        } else {
            jsonResponse(404, 'Route not found');
        }
    } else {
        methodNotAllowed(['GET', 'POST']);
        exit;
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
