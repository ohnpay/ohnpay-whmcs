<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Whmcs\Attempts;
use OhnPay\Whmcs\Endpoint;
use WHMCS\Database\Capsule;

final class CheckoutTest extends WhmcsTestCase
{
    public function testShowingAnInvoiceMakesNoOrder(): void
    {
        $this->connect();
        $html = $this->link(FakeWhmcs::invoice());

        self::assertStringContainsString('<form method="post"', $html);
        self::assertSame(0, $this->ohnpay->countOf('POST', '/orders'));
    }

    public function testPayOpensAnOrderForTheAmountDue(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice('1500.50');
        Capsule::table('tblaccounts')->insert(['invoiceid' => $invoiceId, 'transid' => 'cash', 'gateway' => 'x', 'amountin' => '500.25']);

        $attempt = $this->open($invoiceId);
        $request = $this->ohnpay->orders[$attempt->transactionId]['request'];

        self::assertSame('1000.25', $request['amount']);
        self::assertMatchesRegularExpression("/^WH-[0-9a-f]{6}-{$invoiceId}-1$/", $request['orderId']);
        self::assertSame(['SLIP', 'CARD'], $request['paymentMethods']);
        self::assertSame(900, $request['expiresIn']);
        self::assertSame(['name' => 'สมชาย ใจดี', 'email' => 'somchai@example.com', 'phone' => '0812345678'], $request['customer']);
        self::assertSame("Invoice #{$invoiceId}, Tom & Co Hosting", $request['description']);
        self::assertSame('https://billing.example/whmcs/modules/gateways/callback/ohnpay.php?action=webhook&mode=live', $request['webhookUrl']);
        self::assertStringNotContainsString('secret-admin', (string) json_encode($request));
    }

    public function testPayingTwiceUsesTheSamePage(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();

        self::assertSame($this->open($invoiceId)->orderId, $this->open($invoiceId)->orderId);
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testAChangedAmountClosesTheOldPage(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $old = $this->open($invoiceId);
        FakeWhmcs::update($invoiceId, ['total' => '600.00']);
        $new = $this->open($invoiceId);

        self::assertSame('CANCELLED', $this->ohnpay->orders[$old->transactionId]['status']);
        self::assertSame('600.00', $this->ohnpay->orders[$new->transactionId]['totalAmount']);
    }

    public function testAnExpiredPageIsReplaced(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $old = $this->open($invoiceId);
        $this->ohnpay->set((string) $old->transactionId, 'EXPIRED');

        self::assertSame(2, $this->open($invoiceId)->number);
    }

    public function testALostAnswerDoesNotMakeASecondOrder(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $this->ohnpay->losesNextCreate = true;
        self::assertNull($this->pay($invoiceId)->location);

        $this->ohnpay->isDown = false;
        $this->open($invoiceId);
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testALostOrderOfAnotherAmountIsClosed(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $this->ohnpay->losesNextCreate = true;
        $this->pay($invoiceId);
        $this->ohnpay->isDown = false;
        FakeWhmcs::update($invoiceId, ['total' => '700.00']);

        self::assertSame('700.00', $this->open($invoiceId)->amount);
        self::assertSame(['CANCELLED', 'PENDING'], array_column($this->ohnpay->orders, 'status'));
    }

    public function testAnInvoicePaidMeanwhileIsShownInsteadOfChargedAgain(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $this->ohnpay->set((string) $this->open($invoiceId)->transactionId, 'PAID');

        self::assertSame("https://billing.example/whmcs/viewinvoice.php?id={$invoiceId}", $this->pay($invoiceId)->location);
        self::assertSame('Paid', FakeWhmcs::status($invoiceId));
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testATransferUnderReviewIsNotPaidAgain(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $this->ohnpay->set((string) $this->open($invoiceId)->transactionId, 'REVIEW');

        self::assertStringContainsString('do not pay again', $this->pay($invoiceId)->body);
        self::assertStringNotContainsString('<form', $this->link($invoiceId));
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testASlipBeingCheckedKeepsItsPageWhenTheAmountChanged(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $attempt = $this->open($invoiceId);
        $this->ohnpay->set((string) $attempt->transactionId, 'VERIFYING');
        FakeWhmcs::update($invoiceId, ['total' => '600.00']);

        self::assertSame($attempt->paymentUrl, $this->pay($invoiceId)->location);
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testCustomersNeverGetTheSandboxButton(): void
    {
        FakeWhmcs::setGateway(['paymentMode' => 'test']);
        $this->connect('test');
        $invoiceId = FakeWhmcs::invoice();
        self::assertStringNotContainsString('<form', $this->link($invoiceId));

        $_SESSION['adminid'] = 1;
        self::assertStringContainsString('<form', $this->link($invoiceId));
    }

    public function testAnUnsetModeIsSandbox(): void
    {
        FakeWhmcs::setGateway(['paymentMode' => '']);
        $this->connect();

        self::assertStringNotContainsString('<form', $this->link(FakeWhmcs::invoice()));
    }

    public function testAWrongTokenOpensNothing(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        foreach (['', 'x', \OhnPay\Whmcs\PayToken::make($invoiceId + 1, 'live'), \OhnPay\Whmcs\PayToken::make($invoiceId, 'test')] as $token) {
            $response = Endpoint::handle(['action' => 'pay'], ['invoice' => (string) $invoiceId, 'token' => $token], ['REQUEST_METHOD' => 'POST'], '');
            self::assertSame(403, $response->status);
        }
        self::assertCount(0, $this->ohnpay->orders);
    }

    /** @dataProvider unpayable */
    public function testNoButtonWhenItCannotBePaid(callable $arrange): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $arrange($this->ohnpay, $invoiceId);
        \OhnPay\Whmcs\Api::forgetCheck('live');

        self::assertStringNotContainsString('<form', $this->link($invoiceId));
    }

    public function unpayable(): array
    {
        return [
            'another currency' => [static function ($ohnpay, int $id): void {
                FakeWhmcs::update($id, ['userid' => 2]);
            }],
            'over the limit' => [static function ($ohnpay, int $id): void {
                FakeWhmcs::update($id, ['total' => '50000.00']);
            }],
            'store closed' => [static function ($ohnpay): void {
                $ohnpay->payOptions['acceptingOrders'] = false;
            }],
            'key revoked' => [static function ($ohnpay): void {
                $ohnpay->keys[array_key_first($ohnpay->keys)]['isRevoked'] = true;
            }],
            'a copy at another address' => [static function (): void {
                FakeWhmcs::configure('SystemURL', 'https://staging.example/');
            }],
            'addon off' => [static function (): void {
                Capsule::table('tbladdonmodules')->delete();
            }],
        ];
    }

    public function testAnotherRequestHoldingTheInvoiceAsksToWait(): void
    {
        if (Capsule::connection()->getDriverName() !== 'sqlite') {
            self::markTestSkipped('LockTest covers it with real locks');
        }
        $this->connect();
        FakeWhmcs::$isLockedElsewhere = true;

        self::assertStringContainsString('still updating', $this->pay(FakeWhmcs::invoice())->body);
        self::assertSame(0, Capsule::table('mod_ohnpay_payments')->count());
    }

    public function testThaiCustomersReadThai(): void
    {
        $this->connect();
        $_SESSION['Language'] = 'thai';

        self::assertStringContainsString('พร้อมเพย์', $this->link(FakeWhmcs::invoice()));
    }
}
