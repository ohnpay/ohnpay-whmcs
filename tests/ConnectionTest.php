<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Whmcs\AdminPage;
use OhnPay\Whmcs\Attempts;
use OhnPay\Whmcs\Credentials;

final class ConnectionTest extends WhmcsTestCase
{
    private function page(string $pageUrl = self::PAGE): string
    {
        return AdminPage::html($this->session, $pageUrl);
    }

    private static function states(string $html, string $mode): array
    {
        $section = explode('</section>', explode("data-mode=\"{$mode}\"", $html)[1])[0];
        preg_match_all('/data-row="(\w+)" data-state="(\w+)"/', $section, $matches);

        return array_combine($matches[1], $matches[2]);
    }

    public function testConnectAndSeeThatItWorks(): void
    {
        $this->connect();
        $html = $this->page();

        self::assertStringContainsString('Connected to OhnPay (Live)', $html);
        self::assertSame(['connection' => 'working', 'payments' => 'open', 'webhook' => 'webhook_none'], self::states($html, 'live'));
        self::assertSame(['connection' => 'not_connected'], self::states($html, 'test'));
        self::assertStringNotContainsString(Credentials::get('live', Credentials::SECRET_KEY), $html);
        self::assertStringNotContainsString('Connected to OhnPay (Live)', $this->page(), 'A notice shows once');
    }

    public function testACodeIsUsedOnce(): void
    {
        $url = (string) $this->press(AdminPage::CONNECT);
        $answer = $this->ohnpay->allow($url);
        AdminPage::act($answer, [], $this->session, self::PAGE);
        AdminPage::act($answer, [], $this->session, self::PAGE);

        self::assertSame(1, $this->ohnpay->countOf('POST', '/site-connections/exchange'));
        self::assertTrue(Credentials::isConnected('live'));
    }

    public function testAnAnswerThisAdminDidNotAskForConnectsNothing(): void
    {
        $url = (string) $this->press(AdminPage::CONNECT);
        $answer = $this->ohnpay->allow($url);
        $this->session = [];
        AdminPage::act($answer, [], $this->session, self::PAGE);

        self::assertFalse(Credentials::has('live'));
        self::assertStringContainsString('did not start this connection', $this->page());
    }

    public function testARefusalChangesNothing(): void
    {
        $this->connect();
        $key = Credentials::get('live', Credentials::API_KEY);
        $url = (string) $this->press(AdminPage::CONNECT);
        AdminPage::act($this->ohnpay->refuse($url), [], $this->session, self::PAGE);

        self::assertSame($key, Credentials::get('live', Credentials::API_KEY));
        self::assertStringContainsString('not allowed', $this->page());
    }

    public function testAButtonWithoutTheFormTokenDoesNothing(): void
    {
        $this->connect();
        foreach ([[], ['ohnpay_token' => 'x'], ['ohnpay_token' => ['x']]] as $token) {
            AdminPage::act([], $token + ['button' => AdminPage::DISCONNECT, 'mode' => 'live'], $this->session, self::PAGE);
        }

        self::assertTrue(Credentials::isConnected('live'));
    }

    /** @dataProvider unconnectable */
    public function testSitesOhnPayWouldRefuseAreNotSentThere(string $systemUrl, string $pageUrl, string $hint): void
    {
        FakeWhmcs::configure('SystemURL', $systemUrl);
        $html = $this->page($pageUrl);

        self::assertStringContainsString($hint, explode('data-mode="test"', $html)[0]);
        self::assertStringNotContainsString('value="connect"', explode('data-mode="test"', $html)[0]);
        $token = $this->session['ohnpay_connect']['token'];
        self::assertSame($pageUrl, AdminPage::act([], ['ohnpay_token' => $token, 'button' => 'connect', 'mode' => 'live'], $this->session, $pageUrl));
    }

    public function unconnectable(): array
    {
        return [
            'http' => ['http://billing.example/', 'http://billing.example/admin/addonmodules.php?module=ohnpay_connect', 'https://'],
            'an address' => ['https://203.0.113.5/', 'https://203.0.113.5/admin/addonmodules.php?module=ohnpay_connect', 'domain name'],
            'admin elsewhere' => ['https://billing.example/', 'https://www.billing.example/admin/addonmodules.php?module=ohnpay_connect', 'Open the admin area at https://billing.example'],
        ];
    }

    public function testDisconnectRevokesAndForgetsTheKey(): void
    {
        $this->connect();
        $key = Credentials::get('live', Credentials::API_KEY);
        $this->press(AdminPage::DISCONNECT);

        self::assertTrue($this->ohnpay->keys[$key]['isRevoked']);
        self::assertFalse(Credentials::has('live'));
    }

    public function testDisconnectKeepsTheKeyWhenOhnPayDoesNotAnswer(): void
    {
        $this->connect();
        $this->ohnpay->isDown = true;
        $this->press(AdminPage::DISCONNECT);

        self::assertTrue(Credentials::isConnected('live'));
        self::assertStringContainsString('Not disconnected', $this->page());
    }

    public function testACopyDoesNotTouchTheRealSite(): void
    {
        $this->connect();
        $key = Credentials::get('live', Credentials::API_KEY);
        FakeWhmcs::configure('SystemURL', 'https://billing.example/staging/');

        self::assertSame(['connection' => 'copy'], self::states($this->page(), 'live'));
        $this->press(AdminPage::DISCONNECT);
        self::assertFalse(Credentials::has('live'));
        self::assertFalse($this->ohnpay->keys[$key]['isRevoked']);
    }

    public function testConnectingAnotherStoreGivesTheOldKeyUp(): void
    {
        $this->connect();
        $key = Credentials::get('live', Credentials::API_KEY);
        $this->ohnpay->store = 'mer_2';
        $this->connect();

        self::assertTrue($this->ohnpay->keys[$key]['isRevoked']);
        self::assertStringContainsString('Connected to OhnPay', $this->page());
    }

    public function testARevokedKeyAndASilentOhnPayReadDifferently(): void
    {
        $this->connect();
        $this->ohnpay->isDown = true;
        $this->press(AdminPage::CHECK);
        self::assertSame('cannot_check', self::states($this->page(), 'live')['connection']);

        $this->ohnpay->isDown = false;
        $this->ohnpay->keys[Credentials::get('live', Credentials::API_KEY)]['isRevoked'] = true;
        $this->press(AdminPage::CHECK);
        self::assertSame('key_refused', self::states($this->page(), 'live')['connection']);
    }

    public function testTypedKeysMustBeOfTheirMode(): void
    {
        $this->press(AdminPage::PASTE, 'live', ['apiKey' => 'test_abc', 'secretKey' => 's']);
        self::assertFalse(Credentials::has('live'));

        $this->press(AdminPage::PASTE, 'live', ['apiKey' => 'live_abc', 'secretKey' => 'first']);
        $this->press(AdminPage::PASTE, 'live', ['secretKey' => 'second']);
        self::assertSame('live_abc', Credentials::get('live', Credentials::API_KEY));
        self::assertSame('second', Credentials::get('live', Credentials::SECRET_KEY));
    }

    public function testThePageListsWhatNeedsAPersonUntilItIsSettled(): void
    {
        $this->connect();
        $invoiceId = FakeWhmcs::invoice();
        $attempt = $this->open($invoiceId);
        FakeWhmcs::update($invoiceId, ['status' => 'Cancelled']);
        $this->ohnpay->set((string) $attempt->transactionId, 'PAID');
        $this->webhook((string) $attempt->transactionId);
        self::assertStringContainsString('no longer takes payments', $this->page());

        $this->press(AdminPage::SETTLE, 'live', ['payment' => (string) $attempt->id]);
        self::assertCount(0, Attempts::needingAttention(10));
    }

    public function testActivatingAgainKeepsWhatIsThere(): void
    {
        $this->connect();

        self::assertSame('success', ohnpay_connect_activate()['status']);
        self::assertTrue(Credentials::isConnected('live'));
    }

    public function testBothLanguagesHaveTheSameTexts(): void
    {
        $folder = __DIR__ . '/../modules/gateways/ohnpay/lang/';
        $english = require $folder . 'english.php';
        $thai = require $folder . 'thai.php';

        self::assertSame(array_keys($english), array_keys($thai));
        foreach ($english as $key => $text) {
            preg_match_all('/%\d\$s/', $text, $wanted);
            preg_match_all('/%\d\$s/', $thai[$key], $found);
            self::assertEqualsCanonicalizing(array_unique($wanted[0]), array_unique($found[0]), $key);
            // Also catches a percent sign that sprintf would read.
            self::assertIsString(vsprintf($text, [1, 2, 3]));
            self::assertIsString(vsprintf($thai[$key], [1, 2, 3]));
        }
    }
}
