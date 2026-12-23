<?php
require_once __DIR__ . '/../config.php';

// Only used by the webhook for payments created before the switch to bank transfer.
// New subscription payments no longer go through SumoPod.
// SumoPod signs webhooks with Svix. $svix_signature can hold several
// space-separated "v1,<sig>" values for ~24h after a secret rotation.
// The timestamp window is replay protection — not in SumoPod's sample, but part of the Svix spec.
function verifySumoPodWebhookSignature(string $secret, string $svix_id, string $svix_timestamp, string $svix_signature, string $raw_body, int $tolerance_seconds = 300): bool {
    if ($secret === '' || $svix_id === '' || $svix_timestamp === '' || $svix_signature === '') {
        return false;
    }
    if (!ctype_digit($svix_timestamp) || abs(time() - (int)$svix_timestamp) > $tolerance_seconds) {
        return false;
    }

    $secret_bytes = base64_decode(str_replace('whsec_', '', $secret), true);
    if ($secret_bytes === false) {
        return false;
    }

    $expected_signature = base64_encode(hash_hmac('sha256', "{$svix_id}.{$svix_timestamp}.{$raw_body}", $secret_bytes, true));

    foreach (explode(' ', $svix_signature) as $part) {
        $pieces = explode(',', $part, 2);
        if (count($pieces) === 2 && hash_equals($expected_signature, $pieces[1])) {
            return true;
        }
    }

    return false;
}
