<?php
/**
 * GET  /v2/content/pending                      -> relays Movira's GET /app/content/pending
 * POST /v2/content/{campaign_id}/impression      -> relays Movira's POST /app/content/{id}/impression
 * POST /v2/content/{campaign_id}/survey-response -> relays Movira's POST /app/content/{id}/survey-response
 *
 * company_id / app_user_id / role come from this app's own session (JWT),
 * never from the frontend, before being forwarded to Movira.
 */

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/movira_content_client.php';

/**
 * Best-effort role name + plan tier lookup for the current user, to pass
 * along to Movira's targeting. Assumption: the JWT only carries
 * app_role_id (no role name) and there is no explicit "plan tier" concept
 * in Aluria's schema today, so plan_tier is read from the company's
 * active app_subscription (service_id is used as the tier identifier).
 * Both are best-effort: if either lookup fails/returns nothing, we still
 * proceed and simply omit that param from the Movira request.
 */
function resolveContentTargetingContext($conn, string $company_id, ?string $app_role_id): array {
    $role = null;
    if ($app_role_id) {
        $app_role_id_escaped = mysqli_real_escape_string($conn, $app_role_id);
        $result = mysqli_query($conn, "SELECT role_name FROM " . CORE_SCHEMA . ".app_role
                WHERE app_role_id = '$app_role_id_escaped' AND app_id = '" . APP_ID . "' LIMIT 1");
        $row = $result ? mysqli_fetch_assoc($result) : null;
        $role = $row['role_name'] ?? null;
    }

    $plan_tier = null;
    $company_id_escaped = mysqli_real_escape_string($conn, $company_id);
    $result = mysqli_query($conn, "SELECT service_id FROM " . CORE_SCHEMA . ".app_subscription
            WHERE app_company_id = '$company_id_escaped' AND app_id = '" . APP_ID . "'
              AND subscription_status = 'active'
            ORDER BY created_at DESC LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    $plan_tier = $row['service_id'] ?? null;

    return ['role' => $role, 'plan_tier' => $plan_tier];
}

function getPendingContent($conn, string $company_id, string $app_user_id, ?string $app_role_id): void {
    $context = resolveContentTargetingContext($conn, $company_id, $app_role_id);

    $query = array_filter([
        'company_id'   => $company_id,
        'app_user_id'  => $app_user_id,
        'plan_tier'    => $context['plan_tier'],
        'role'         => $context['role'],
    ], fn($v) => $v !== null && $v !== '');

    $campaigns = moviraContentGetPending($query);
    jsonResponse(200, 'Pending content retrieved', $campaigns);
}

function postContentImpression($conn, string $campaign_id, string $company_id, string $app_user_id, array $input): void {
    $event = $input['event'] ?? null;
    if (!in_array($event, ['shown', 'clicked', 'dismissed'], true)) {
        jsonResponse(400, 'event must be one of: shown, clicked, dismissed');
        return;
    }

    $result = moviraContentPostImpression($campaign_id, [
        'company_id'  => $company_id,
        'app_user_id' => $app_user_id,
        'event'       => $event,
    ]);

    jsonResponse(200, 'Impression recorded', $result);
}

function postContentSurveyResponse($conn, string $campaign_id, string $company_id, string $app_user_id, array $input): void {
    $answers = $input['answers'] ?? null;
    if (!is_array($answers) || empty($answers)) {
        jsonResponse(400, 'answers is required and must be a non-empty array');
        return;
    }

    $result = moviraContentPostSurveyResponse($campaign_id, [
        'company_id'  => $company_id,
        'app_user_id' => $app_user_id,
        'answers'     => $answers,
    ]);

    jsonResponse(200, 'Survey response recorded', $result);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_user_id = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id || !$app_user_id) {
    jsonResponse(400, 'company_id and app_user_id are required');
    exit;
}

$campaign_id = !empty(route_action()) ? route_action() : null;
$sub_action  = route_param(4);

try {
    $conn = getConn();

    if ($campaign_id === 'pending' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        getPendingContent($conn, $company_id, $app_user_id, $app_role_id);

    } elseif ($campaign_id && $sub_action === 'impression') {
        if ($method !== 'POST') { methodNotAllowed(['POST']); }
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        postContentImpression($conn, $campaign_id, $company_id, $app_user_id, $input);

    } elseif ($campaign_id && $sub_action === 'survey-response') {
        if ($method !== 'POST') { methodNotAllowed(['POST']); }
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        postContentSurveyResponse($conn, $campaign_id, $company_id, $app_user_id, $input);

    } else {
        jsonResponse(404, 'Route not found');
    }

} catch (Exception $e) {
    handleModuleException($e, 'content');
}
