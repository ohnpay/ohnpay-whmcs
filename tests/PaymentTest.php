<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Whmcs\AdminPage;
use OhnPay\Whmcs\Attempt;
use OhnPay\Whmcs\Attempts;
use OhnPay\Whmcs\Credentials;
use WHMCS\Database\Capsule;

final class PaymentTest extends WhmcsTestCase
{
    private int $invoiceId;

    private Attempt $attempt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connect();
        $this->invoiceId = FakeWhmcs::invoice();
        $this->attempt = $this->open($this->invoiceId);
    }

    private function set(string $status): void
    {
        $this->ohnpay->set((string) $this->attempt->transactionId, $status);
    }

    private function reason(): ?string
    {
        return Attempts::ofInvoice($this->invoiceId)[0]->attention;
    }

    public function testEveryNewsOfOnePaymentRecordsItOnce(): void
    {
        $this->set('PAID');

        self::assertSame(200, $this->webhook((string) $this->attempt->transactionId)->status);
        self::assertSame(200, $this->webhook((string) $this->attempt->transactionId)->status);
        $this->comeBack($this->attempt);
        $this->runCron();

        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
        $payments = FakeWhmcs::payments($this->invoiceId);
        self::assertCount(1, $payments);
        self::assertSame($this->attempt->transactionId, $payments[0]->transid);
        self::assertSame([], FakeWhmcs::$emails);
        // WHMCS's InvoicePaid hook must not answer our own payment with a cancel.
        self::assertSame(0, $this->ohnpay->countOf('POST', "/orders/{$this->attempt->transactionId}/cancel"));
    }

    public function testComingBackRecordsThePayment(): void
    {
        $this->set('PAID');
        $response = $this->comeBack($this->attempt);

        self::assertSame("https://billing.example/whmcs/viewinvoice.php?id={$this->invoiceId}", $response->location);
        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
    }

    public function testTheCronRecordsAPaymentWhoseWebhookNeverCame(): void
    {
        $this->set('PAID');
        FakeWhmcs::runHook('AfterCronJob');
        self::assertSame('Unpaid', FakeWhmcs::status($this->invoiceId), 'Not due yet');

        $this->runCron();
        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
    }

    public function testAWebhookBodyIsNeverBelieved(): void
    {
        $this->set('PAID');
        $order = $this->ohnpay->orders[$this->attempt->transactionId];
        $this->set('PENDING');
        // A signed body that says PAID, while the API says PENDING.
        $body = (string) json_encode(['eventId' => 'e', 'type' => 'order.paid', 'mode' => 'live', 'data' => ['order' => $order]]);
        $time = time();
        $secret = Credentials::get('live', Credentials::WEBHOOK_SECRET);
        \OhnPay\Whmcs\Endpoint::handle(['action' => 'webhook', 'mode' => 'live'], [], [
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_OHNPAY_SIGNATURE' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", $secret),
        ], $body);

        self::assertSame([], FakeWhmcs::payments($this->invoiceId));
    }

    public function testForgedAndWrongModeWebhooksAreRefused(): void
    {
        $this->set('PAID');

        self::assertSame(400, $this->webhook((string) $this->attempt->transactionId, 'order.paid', ['secret' => 'guess'])->status);
        self::assertSame(400, $this->webhook((string) $this->attempt->transactionId, 'order.paid', ['mode' => 'test'])->status);
        self::assertSame([], FakeWhmcs::payments($this->invoiceId));
        self::assertSame(2, \OhnPay\Whmcs\WebhookHistory::refusals('live')['count']);
    }

    public function testAnUnknownOrderIsAnsweredWithoutAnError(): void
    {
        Capsule::table('mod_ohnpay_payments')->delete();

        self::assertSame(200, $this->webhook((string) $this->attempt->transactionId)->status);
    }

    public function testAWebhookIsSentAgainWhenOhnPayCannotBeRead(): void
    {
        $this->set('PAID');
        $this->ohnpay->isDown = true;
        self::assertSame(503, $this->webhook((string) $this->attempt->transactionId)->status);

        $this->ohnpay->isDown = false;
        self::assertSame(200, $this->webhook((string) $this->attempt->transactionId)->status);
        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
    }

    public function testAPaymentWhmcsDidNotRecordIsTriedAgain(): void
    {
        $this->set('PAID');
        FakeWhmcs::$losesPayments = true;
        self::assertSame(503, $this->webhook((string) $this->attempt->transactionId)->status);

        FakeWhmcs::$losesPayments = false;
        $this->runCron();
        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
    }

    public function testAPaymentRecordedByARequestThatDiedIsNotRecordedAgain(): void
    {
        $this->set('PAID');
        FakeWhmcs::addInvoicePayment($this->invoiceId, (string) $this->attempt->transactionId, '500.00', 'ohnpay');
        $this->runCron();

        self::assertCount(1, FakeWhmcs::payments($this->invoiceId));
        self::assertNull($this->reason());
    }

    /** @dataProvider closedInvoices */
    public function testMoneyForAClosedInvoiceWaitsForAPerson(string $status, string $reason): void
    {
        FakeWhmcs::update($this->invoiceId, ['status' => $status]);
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);
        $this->webhook((string) $this->attempt->transactionId);

        self::assertSame([], FakeWhmcs::payments($this->invoiceId));
        self::assertSame($status, FakeWhmcs::status($this->invoiceId));
        self::assertSame($reason, $this->reason());
        self::assertCount(1, FakeWhmcs::$emails);
    }

    public function closedInvoices(): array
    {
        return [['Paid', 'paid_again'], ['Cancelled', 'not_payable'], ['Refunded', 'not_payable'], ['Draft', 'not_payable']];
    }

    public function testMoneyForADeletedInvoiceWaitsForAPerson(): void
    {
        Capsule::table('tblinvoices')->delete();
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);

        self::assertSame('not_payable', $this->reason());
    }

    public function testAReopenedInvoiceCanBePaidOnceTheShopHasDealtWithTheMoney(): void
    {
        FakeWhmcs::update($this->invoiceId, ['status' => 'Cancelled']);
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);
        FakeWhmcs::update($this->invoiceId, ['status' => 'Unpaid']);

        self::assertStringContainsString('do not pay again', $this->link($this->invoiceId));
        self::assertStringContainsString('do not pay again', $this->pay($this->invoiceId)->body);

        $paid = Attempts::latest($this->invoiceId);
        self::assertNotNull($paid);
        $this->press(AdminPage::SETTLE, 'live', ['payment' => (string) $paid->id]);

        self::assertStringContainsString('<form', $this->link($this->invoiceId));
        $second = $this->open($this->invoiceId);
        self::assertSame(2, $second->number);

        // The first payment stays out of WHMCS; only the new one counts.
        $this->ohnpay->set((string) $second->transactionId, 'PAID');
        $this->webhook((string) $second->transactionId);
        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
        self::assertCount(1, FakeWhmcs::payments($this->invoiceId));
        self::assertSame($second->transactionId, FakeWhmcs::payments($this->invoiceId)[0]->transid);
    }

    public function testALateFeeLeavesTheRestUnpaid(): void
    {
        FakeWhmcs::update($this->invoiceId, ['total' => '550.00']);
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);

        self::assertSame('Unpaid', FakeWhmcs::status($this->invoiceId));
        self::assertCount(1, FakeWhmcs::payments($this->invoiceId));
        self::assertSame('other_balance', $this->reason());
        self::assertSame('50.00', $this->open($this->invoiceId)->amount);
    }

    public function testAnOrderThatDoesNotMatchIsNotRecorded(): void
    {
        $this->ohnpay->orders[$this->attempt->transactionId]['totalAmount'] = '1.00';
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);

        self::assertSame([], FakeWhmcs::payments($this->invoiceId));
        self::assertSame('mismatch', $this->reason());
        self::assertStringContainsString('do not pay again', $this->pay($this->invoiceId)->body);
    }

    public function testAReviewIsReportedOnceAndApprovalPays(): void
    {
        $this->set('REVIEW');
        $this->webhook((string) $this->attempt->transactionId, 'order.review');
        $this->webhook((string) $this->attempt->transactionId, 'order.review');
        self::assertCount(1, FakeWhmcs::$emails);
        self::assertCount(1, Attempts::needingAttention(10));

        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);
        self::assertSame('Paid', FakeWhmcs::status($this->invoiceId));
        self::assertCount(0, Attempts::needingAttention(10));
    }

    public function testARefundIsReportedOnce(): void
    {
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);
        $this->ohnpay->orders[$this->attempt->transactionId]['refundedAmount'] = '200.00';
        $this->webhook((string) $this->attempt->transactionId, 'order.refunded');
        $this->webhook((string) $this->attempt->transactionId, 'order.refunded');

        self::assertSame('refunded', $this->reason());
        self::assertCount(1, FakeWhmcs::$emails);
        self::assertStringContainsString('200.00', FakeWhmcs::$emails[0]['custommessage']);
    }

    public function testAnOrderWhoseAnswerWasLostIsFoundByItsWebhook(): void
    {
        $invoiceId = FakeWhmcs::invoice('90.00');
        $this->ohnpay->losesNextCreate = true;
        $this->pay($invoiceId);
        $this->ohnpay->isDown = false;
        $transactionId = (string) array_key_last($this->ohnpay->orders);
        $this->ohnpay->set($transactionId, 'PAID');
        $this->webhook($transactionId);

        self::assertSame('Paid', FakeWhmcs::status($invoiceId));
    }

    /** @dataProvider otherEndings */
    public function testAnInvoiceSettledInAnotherWayClosesThePage(string $hook, array $vars, string $expected): void
    {
        FakeWhmcs::runHook($hook, ['invoiceid' => $this->invoiceId] + $vars);

        self::assertSame($expected, $this->ohnpay->orders[$this->attempt->transactionId]['status']);
    }

    public function otherEndings(): array
    {
        return [
            ['InvoiceCancelled', [], 'CANCELLED'],
            ['InvoicePaid', [], 'CANCELLED'],
            ['InvoiceChangeGateway', ['paymentmethod' => 'paypal'], 'CANCELLED'],
            ['InvoiceChangeGateway', ['paymentmethod' => 'ohnpay'], 'PENDING'],
        ];
    }

    public function testAHookNeverBreaksWhmcs(): void
    {
        $this->ohnpay->isDown = true;
        FakeWhmcs::runHook('InvoiceCancelled', ['invoiceid' => $this->invoiceId]);
        Capsule::schema()->drop('mod_ohnpay_payments');
        FakeWhmcs::runHook('InvoiceCancelled', ['invoiceid' => $this->invoiceId]);
        FakeWhmcs::runHook('PreCronJob');

        self::assertNotSame([], FakeWhmcs::$log);
    }

    public function testKeysOfAnotherStoreLetGoOfTheOldPayment(): void
    {
        $this->ohnpay->store = 'mer_2';
        $this->connect();
        $this->runCron();

        self::assertSame('out_of_reach', $this->reason());
        self::assertSame(2, $this->open($this->invoiceId)->number);
    }

    public function testNoKeyOrSecretReachesTheLogs(): void
    {
        $this->set('PAID');
        $this->webhook((string) $this->attempt->transactionId);
        $this->ohnpay->isDown = true;
        $this->pay(FakeWhmcs::invoice());
        $text = json_encode([FakeWhmcs::$log, FakeWhmcs::$transactionLog, FakeWhmcs::$emails]);

        foreach ([Credentials::API_KEY, Credentials::SECRET_KEY, Credentials::WEBHOOK_SECRET] as $name) {
            self::assertStringNotContainsString(Credentials::get('live', $name), (string) $text);
            self::assertStringNotContainsString(Credentials::get('live', $name), (string) json_encode(Capsule::table('mod_ohnpay_settings')->get()));
        }
    }
}
