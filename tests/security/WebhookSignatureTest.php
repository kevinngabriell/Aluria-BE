<?php

/**
 * Scenario 5 (BE-CORE-24): the SumoPod (Svix) webhook signature check. Only the signature is
 * tested here. The handler in subscription/webhook.php calls exit() through jsonResponse(), so
 * activation rules (amount mismatch, dedupe) cannot be tested without refactoring it first.
 */
class WebhookSignatureTest extends PHPUnit\Framework\TestCase {

    private string $secret;

    protected function setUp(): void {
        $this->secret = 'whsec_' . base64_encode(random_bytes(24));
    }

    private function sign(string $secret, string $svixId, string $timestamp, string $body): string {
        $key = base64_decode(str_replace('whsec_', '', $secret), true);
        return 'v1,' . base64_encode(hash_hmac('sha256', "$svixId.$timestamp.$body", $key, true));
    }

    public function testCorrectSignatureIsAccepted(): void {
        $body = '{"event_type":"payment.completed","data":{"order_id":"ORD-1","amount":150000}}';
        $ts = (string)time();
        $sig = $this->sign($this->secret, 'msg_1', $ts, $body);

        $this->assertTrue(verifySumoPodWebhookSignature($this->secret, 'msg_1', $ts, $sig, $body));
    }

    public function testChangedBodyIsRejected(): void {
        // An attacker keeps a real signature and raises the amount in the body.
        $ts = (string)time();
        $sig = $this->sign($this->secret, 'msg_1', $ts, '{"data":{"amount":150000}}');

        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, 'msg_1', $ts, $sig,
            '{"data":{"amount":1}}'));
    }

    public function testSignatureFromAnotherSecretIsRejected(): void {
        $body = '{"event_type":"payment.completed"}';
        $ts = (string)time();
        $forged = $this->sign('whsec_' . base64_encode(random_bytes(24)), 'msg_1', $ts, $body);

        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, 'msg_1', $ts, $forged, $body));
    }

    public function testReplayOutsideToleranceIsRejected(): void {
        $body = '{"event_type":"payment.completed"}';
        $old = (string)(time() - 301);
        $sig = $this->sign($this->secret, 'msg_1', $old, $body);

        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, 'msg_1', $old, $sig, $body));
    }

    public function testSignatureIsBoundToTheMessageId(): void {
        $body = '{"event_type":"payment.completed"}';
        $ts = (string)time();
        $sig = $this->sign($this->secret, 'msg_1', $ts, $body);

        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, 'msg_2', $ts, $sig, $body),
            'Re-labelling a signed body with another svix-id must fail');
    }

    public function testAnyValidSignatureInTheListIsAccepted(): void {
        // Svix sends several space-separated signatures while a secret is being rotated.
        $body = '{"event_type":"payment.completed"}';
        $ts = (string)time();
        $valid = $this->sign($this->secret, 'msg_1', $ts, $body);
        $stale = 'v1,' . base64_encode('not-a-real-signature');

        $this->assertTrue(verifySumoPodWebhookSignature($this->secret, 'msg_1', $ts, "$stale $valid", $body));
    }

    public function testMissingSecretOrHeadersAreRejected(): void {
        $body = '{}';
        $ts = (string)time();
        $sig = $this->sign($this->secret, 'msg_1', $ts, $body);

        $this->assertFalse(verifySumoPodWebhookSignature('', 'msg_1', $ts, $sig, $body), 'empty secret');
        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, '', $ts, $sig, $body), 'empty svix-id');
        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, 'msg_1', 'abc', $sig, $body), 'non-numeric timestamp');
        $this->assertFalse(verifySumoPodWebhookSignature($this->secret, 'msg_1', $ts, '', $body), 'empty signature header');
    }
}
