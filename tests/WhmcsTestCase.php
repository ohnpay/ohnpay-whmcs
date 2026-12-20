<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Whmcs\AdminPage;
use OhnPay\Whmcs\Api;
use OhnPay\Whmcs\Attempt;
use OhnPay\Whmcs\Attempts;
use OhnPay\Whmcs\Credentials;
use OhnPay\Whmcs\Endpoint;
use OhnPay\Whmcs\PayToken;
use OhnPay\Whmcs\Response;
use OhnPay\Whmcs\Settings;
use OhnPay\Whmcs\Text;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** A fresh WHMCS for each test, and the steps a customer, an admin and OhnPay take in it. */
abstract class WhmcsTestCase extends TestCase
{
    protected const PAGE = 'https://billing.example/whmcs/secret-admin/addonmodules.php?module=ohnpay_connect';

    protected FakeOhnPay $ohnpay;

    /** @var array<mixed> The admin's session. */
    protected array $session = [];

    protected function setUp(): void
    {
        FakeWhmcs::reset();
        $this->ohnpay = new FakeOhnPay();
        $this->session = [];
        Api::$transport = $this->ohnpay;
        Text::useCustomerLanguage(null);
        $_SESSION = [];
    }

    /** Press a button of the addon's page. Returns where the browser goes. */
    protected function press(string $button, string $mode = 'live', array $fields = []): ?string
    {
        AdminPage::html($this->session, static::PAGE);
        $token = $this->session['ohnpay_connect']['token'];

        return AdminPage::act([], ['ohnpay_token' => $token, 'button' => $button, 'mode' => $mode] + $fields, $this->session, static::PAGE);
    }

    protected function connect(string $mode = 'live'): void
    {
        $url = (string) $this->press(AdminPage::CONNECT, $mode);
        AdminPage::act($this->ohnpay->allow($url), [], $this->session, static::PAGE);
        self::assertTrue(Credentials::isConnected($mode));
    }

    protected function pay(int $invoiceId): Response
    {
        return Endpoint::handle(
            ['action' => 'pay'],
            ['invoice' => (string) $invoiceId, 'token' => PayToken::make($invoiceId, Settings::mode())],
            ['REQUEST_METHOD' => 'POST'],
            ''
        );
    }

    /** Open the payment page and return its attempt. */
    protected function open(int $invoiceId): Attempt
    {
        $response = $this->pay($invoiceId);
        $attempt = Attempts::latest($invoiceId);
        self::assertNotNull($attempt, $response->body);
        self::assertSame($attempt->paymentUrl, $response->location, $response->body);

        return $attempt;
    }

    /** The customer comes back by the URL OhnPay was given. */
    protected function comeBack(Attempt $attempt): Response
    {
        parse_str((string) parse_url($this->ohnpay->orders[$attempt->transactionId]['request']['redirectUrl'], PHP_URL_QUERY), $query);

        return Endpoint::handle($query, [], ['REQUEST_METHOD' => 'GET'], '');
    }

    /** OhnPay sends the webhook of an Order as it is now. */
    protected function webhook(string $transactionId, string $type = 'order.paid', array $change = []): Response
    {
        $order = $this->ohnpay->orders[$transactionId];
        $secret = '';
        $mode = 'live';
        foreach ($this->ohnpay->keys as $key => $site) {
            if ($site['connection'] === $order['connection'] && !$site['isRevoked']) {
                $secret = $site['webhookSecret'];
                $mode = strtok($key, '_');
            }
        }
        $secret = $change['secret'] ?? $secret;
        $body = (string) json_encode(['eventId' => 'evt_1', 'type' => $type, 'mode' => $change['mode'] ?? $mode, 'data' => ['order' => $order]]);
        $time = time();

        return Endpoint::handle(['action' => 'webhook', 'mode' => $mode], [], [
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_OHNPAY_SIGNATURE' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", $secret),
        ], $body);
    }

    /** Let the cron read every open payment now. */
    protected function runCron(): void
    {
        Capsule::table('mod_ohnpay_payments')->whereNotNull('next_check_at')->update(['next_check_at' => time() - 1]);
        FakeWhmcs::runHook('AfterCronJob');
    }

    protected function link(int $invoiceId): string
    {
        return ohnpay_link(['invoiceid' => $invoiceId]);
    }
}
