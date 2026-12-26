<?php
/**
 * Server-to-server client for Movira Core's "pushed content" API
 * (survey / banner / announcement campaigns).
 *
 * Uses the app-client credentials and request shape of Movira Core's /api/v2 API
 * (see docs/SHARED_AUTH_MOVIRA_CORE_GUIDE.md):
 * SSO_MOVIRA_API_URL as the base, X-Client-Id / X-Client-Secret headers
 * from SSO_CLIENT_ID / SSO_CLIENT_SECRET, and the { success, data, error }
 * response envelope.
 */

require_once __DIR__ . '/error_handler.php';

/**
 * Opsi TLS untuk semua panggilan ke Movira. Verifikasi TLS selalu aktif di environment mana pun (BE-CORE-14):
 * client secret ikut dikirim di header, jadi TLS yang tidak diverifikasi memungkinkan MITM mencurinya.
 * Dev yang memakai sertifikat self-signed mengisi SSO_CA_BUNDLE dengan path CA bundle-nya.
 */
function moviraTlsOptions(): array {
    $opts = [
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    $ca_bundle = trim((string)($_ENV['SSO_CA_BUNDLE'] ?? ''));
    if ($ca_bundle !== '') {
        $opts[CURLOPT_CAINFO] = $ca_bundle;
    }
    return $opts;
}

/**
 * Single transport for every call to Movira's /api/v2/ API (BE-CORE-28): base URL, app-client headers,
 * TLS options, JSON body, and JSON decoding. Used by SSO exchange and the pushed-content client.
 *
 * It does not pick the client-facing message. It returns the status and decoded body, or `error`:
 *   'unreachable'   cURL failed (no response)           -> caller answers 502
 *   'invalid_json'  response body is not a JSON object  -> caller answers 502
 *   null            a JSON object came back; check http_code and decoded['success'] in the caller
 * Upstream details are written to the request log only, never to the client (BE-CORE-14).
 *
 * @param string $method 'GET' or 'POST'
 * @param string $path   Path under Movira's /api/v2/ base, e.g. 'app/content/pending' or 'sso/exchange'
 * @param array  $query  Query string params
 * @param array|null $body JSON body (POST)
 * @return array{http_code:int, decoded:array, error:?string}
 */
function moviraRequest(string $method, string $path, array $query = [], ?array $body = null): array {
    $movira_api_url = $_ENV['SSO_MOVIRA_API_URL'] ?? '';
    $client_id      = $_ENV['SSO_CLIENT_ID'] ?? '';
    $client_secret  = $_ENV['SSO_CLIENT_SECRET'] ?? '';

    if ($movira_api_url === '' || $client_id === '' || $client_secret === '') {
        errorResponse(500, 'Movira integration is not configured. Contact your administrator.', [
            'missing_config' => array_filter([
                !$movira_api_url ? 'SSO_MOVIRA_API_URL' : null,
                !$client_id ? 'SSO_CLIENT_ID' : null,
                !$client_secret ? 'SSO_CLIENT_SECRET' : null,
            ]),
        ]);
    }

    // SSO_MOVIRA_API_URL is the host only (R2-BE-121). The /api/v2 segment is added here. A value that still
    // ends in /api/v2 (older .env files) is accepted, so the segment is not sent twice.
    $base = preg_replace('#/api/v2$#', '', rtrim($movira_api_url, '/'));
    $url  = $base . '/api/v2/' . ltrim($path, '/');
    if (!empty($query)) {
        $url .= '?' . http_build_query($query);
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Client-Id: ' . $client_id,
            'X-Client-Secret: ' . $client_secret,
            'X-Request-ID: ' . requestId(),
        ],
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? []);
    }
    // `+`, not array_merge(): array_merge() renumbers integer keys, and CURLOPT_* constants are integers,
    // which made curl_setopt_array() throw ValueError on every Movira call.
    curl_setopt_array($ch, $opts + moviraTlsOptions());

    $response_body = curl_exec($ch);
    $http_code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error    = curl_error($ch);
    curl_close($ch);

    if ($response_body === false) {
        setRequestException(new Exception("Movira request ($method $path) cURL error: $curl_error"));
        return ['http_code' => 0, 'decoded' => [], 'error' => 'unreachable'];
    }

    $decoded = json_decode($response_body, true);
    if (!is_array($decoded)) {
        setRequestException(new Exception("Movira request ($method $path) returned invalid JSON: " . substr($response_body, 0, 500)));
        return ['http_code' => $http_code, 'decoded' => [], 'error' => 'invalid_json'];
    }

    return ['http_code' => $http_code, 'decoded' => $decoded, 'error' => null];
}

/**
 * Pushed-content call. Every failure becomes a generic 502 for the client (BE-CORE-14): a 401 from
 * Movira means wrong client credentials, and the FE would read that as an expired session.
 *
 * @return array Decoded 'data' from Movira's response
 */
function moviraContentRequest(string $method, string $path, array $query = [], ?array $body = null): array {
    $res = moviraRequest($method, $path, $query, $body);

    if ($res['error'] === 'unreachable') {
        errorResponse(502, 'Unable to reach Movira. Please try again.');
    }
    if ($res['error'] === 'invalid_json') {
        errorResponse(502, 'Movira returned an invalid response. Please try again.');
    }

    $http_code = $res['http_code'];
    $decoded   = $res['decoded'];
    if ($http_code < 200 || $http_code >= 300 || !isset($decoded['success']) || $decoded['success'] !== true) {
        $error_code    = is_string($decoded['error']['code'] ?? null) ? $decoded['error']['code'] : 'ERR_MOVIRA_CONTENT_UNKNOWN';
        $error_message = is_string($decoded['error']['message'] ?? null) ? $decoded['error']['message'] : 'Movira content request failed';

        setRequestException(new Exception("Movira content API ($path) HTTP $http_code, $error_code: $error_message"));
        errorResponse(502, 'Movira is temporarily unavailable. Please try again.');
    }

    return $decoded['data'] ?? [];
}

function moviraContentGetPending(array $query): array {
    return moviraContentRequest('GET', 'app/content/pending', $query);
}

function moviraContentPostImpression(string $campaign_id, array $body): array {
    return moviraContentRequest('POST', 'app/content/' . rawurlencode($campaign_id) . '/impression', [], $body);
}

function moviraContentPostSurveyResponse(string $campaign_id, array $body): array {
    return moviraContentRequest('POST', 'app/content/' . rawurlencode($campaign_id) . '/survey-response', [], $body);
}
