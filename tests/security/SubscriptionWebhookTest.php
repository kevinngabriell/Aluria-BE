<?php

/**
 * Scenario 8 (BE-CORE-24): SumoPod payment webhook rules, run against the DB through
 * processSumoPodWebhookEvent(). The signature is covered by WebhookSignatureTest.
 *
 * Rules under test: a subscription is activated only for the exact amount we asked for, each
 * delivery is processed once, a finished payment is never processed again, a payment never
 * reopens a company that is not 'inactive', and a failed activation rolls everything back.
 */
class SubscriptionWebhookTest extends DbTestCase {

    private const ORDER  = 'ORD-1';
    private const AMOUNT = 150000;

    protected function setUp(): void {
        parent::setUp();
        $this->seedCompany('comp-1', 'inactive');
        $this->seedUser('owner-1', 'comp-1', ['account_status' => 'waiting_payment']);
        $this->seedPayment('pay-1', 'comp-1', self::ORDER, self::AMOUNT);
    }

    private function seedPayment(string $id, string $companyId, string $orderId, int $amount, string $status = 'pending'): void {
        $service = 'svc-aluria';
        $stmt = self::$db->prepare(
            "INSERT INTO aluria_test.subscription_payment (id, company_id, service_id, order_id, amount, billing_cycle, status)
             VALUES (?, ?, ?, ?, ?, 'monthly', ?)"
        );
        $stmt->bind_param('ssssis', $id, $companyId, $service, $orderId, $amount, $status);
        $stmt->execute();
        $stmt->close();
    }

    private function deliver(string $svixId, string $eventType, int $amount = self::AMOUNT, string $orderId = self::ORDER): array {
        return processSumoPodWebhookEvent(self::$db, $svixId, [
            'event_type' => $eventType,
            'data' => [
                'order_id'   => $orderId,
                'amount'     => $amount,
                'fee'        => 2000,
                'net_amount' => $amount - 2000,
                'paid_at'    => '2026-12-23T10:00:00+07:00',
            ],
        ], date('Y-m-d H:i:s'));
    }

    private function scalar(string $sql): ?string {
        $row = self::$db->query($sql)->fetch_row();
        return $row[0] ?? null;
    }

    private function paymentStatus(string $id = 'pay-1'): string {
        return $this->scalar("SELECT status FROM aluria_test.subscription_payment WHERE id = '$id'");
    }

    private function subscriptionCount(): int {
        return (int)$this->scalar("SELECT COUNT(*) FROM movira_core_test.app_subscription WHERE app_company_id = 'comp-1'");
    }

    public function testCompletedPaymentActivatesSubscriptionAndOpensTheCompany(): void {
        $result = $this->deliver('msg-1', 'payment.completed');

        $this->assertSame(['code' => 200, 'message' => 'Payment completed and subscription activated'], $result);
        $this->assertSame('completed', $this->paymentStatus());
        $this->assertSame('active', $this->scalar("SELECT subscription_status FROM movira_core_test.app_subscription WHERE app_company_id = 'comp-1'"));
        $this->assertSame('active', $this->scalar("SELECT status FROM movira_core_test.app_company WHERE company_id = 'comp-1'"));
        $this->assertSame('verified', $this->scalar("SELECT account_status FROM movira_core_test.app_user WHERE user_id = 'owner-1'"));
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM aluria_test.audit_log WHERE action = 'payment_completed'"));
    }

    public function testAmountMismatchNeverActivatesAndSvixRetryCanStillSucceed(): void {
        // Underpaid link: the payment must not buy a period.
        $mismatch = $this->deliver('msg-1', 'payment.completed', 1);

        $this->assertSame(['code' => 409, 'message' => 'Amount mismatch'], $mismatch);
        $this->assertSame('pending', $this->paymentStatus());
        $this->assertSame(0, $this->subscriptionCount());
        $this->assertSame('inactive', $this->scalar("SELECT status FROM movira_core_test.app_company WHERE company_id = 'comp-1'"));
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM aluria_test.payment_webhook_event"),
            'The dedupe row must be rolled back, so a later correct delivery is processed');

        $retry = $this->deliver('msg-1', 'payment.completed');
        $this->assertSame(200, $retry['code']);
        $this->assertSame('completed', $this->paymentStatus());
    }

    public function testDuplicateDeliveryIsNotProcessedTwice(): void {
        $this->deliver('msg-1', 'payment.completed');
        $second = $this->deliver('msg-1', 'payment.completed');

        $this->assertSame(['code' => 200, 'message' => 'Event already processed'], $second);
        $this->assertSame(1, $this->subscriptionCount());
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM aluria_test.audit_log WHERE action = 'payment_completed'"));
    }

    public function testFinishedPaymentIsNotActivatedAgain(): void {
        self::$db->query("UPDATE aluria_test.subscription_payment SET status = 'failed' WHERE id = 'pay-1'");

        $result = $this->deliver('msg-1', 'payment.completed');

        $this->assertSame(['code' => 200, 'message' => 'Payment already failed'], $result);
        $this->assertSame(0, $this->subscriptionCount());
        $this->assertSame('inactive', $this->scalar("SELECT status FROM movira_core_test.app_company WHERE company_id = 'comp-1'"));
    }

    public function testFailedEventMarksThePaymentWithoutActivating(): void {
        $result = $this->deliver('msg-1', 'payment.failed');

        $this->assertSame(['code' => 200, 'message' => 'Payment marked failed'], $result);
        $this->assertSame('failed', $this->paymentStatus());
        $this->assertSame(0, $this->subscriptionCount());
    }

    public function testUnknownOrderIsIgnored(): void {
        $result = $this->deliver('msg-1', 'payment.completed', self::AMOUNT, 'ORD-UNKNOWN');

        $this->assertSame(['code' => 200, 'message' => 'Unknown order, ignored'], $result);
        $this->assertSame('pending', $this->paymentStatus());
        $this->assertSame(0, $this->subscriptionCount());
    }

    public function testPaymentDoesNotReopenACompanyThatIsNotInactive(): void {
        // Movira suspended this company on purpose. A payment must not re-activate it.
        self::$db->query("UPDATE movira_core_test.app_company SET status = 'suspended' WHERE company_id = 'comp-1'");

        $this->deliver('msg-1', 'payment.completed');

        $this->assertSame('suspended', $this->scalar("SELECT status FROM movira_core_test.app_company WHERE company_id = 'comp-1'"));
    }

    public function testActivationFailureRollsEverythingBack(): void {
        // The payment points at a company that does not exist, so activation throws.
        $this->seedPayment('pay-2', 'ghost-company', 'ORD-2', self::AMOUNT);

        $result = $this->deliver('msg-1', 'payment.completed', self::AMOUNT, 'ORD-2');

        $this->assertSame(['code' => 500, 'message' => 'Webhook processing failed'], $result);
        $this->assertSame('pending', $this->paymentStatus('pay-2'));
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM aluria_test.payment_webhook_event"));
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM aluria_test.audit_log"));
    }
}
