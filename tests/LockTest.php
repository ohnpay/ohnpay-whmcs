<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Whmcs\BusyException;
use OhnPay\Whmcs\InvoiceLock;
use OhnPay\Whmcs\Store;
use WHMCS\Database\Capsule;

/** With MySQL's own locks, held by a second connection. Runs with dev/test-mysql.sh only. */
final class LockTest extends WhmcsTestCase
{
    private \PDO $other;

    protected function setUp(): void
    {
        if (Capsule::connection()->getDriverName() !== 'mysql') {
            self::markTestSkipped('Needs MySQL');
        }
        parent::setUp();
        $this->other = new \PDO('mysql:host=' . strtr((string) getenv('TEST_MYSQL'), [':' => ';port=']) . ';dbname=whmcs', 'root', '');
    }

    private function lockElsewhere(int $invoiceId): void
    {
        $name = 'ohnpay_' . md5(Store::secret() . $invoiceId);
        self::assertSame('1', (string) $this->other->query("SELECT GET_LOCK('{$name}', 0)")->fetchColumn());
    }

    public function testAnInvoiceHeldElsewhereIsBusyAndOthersAreNot(): void
    {
        $this->lockElsewhere(1);
        self::assertSame('done', InvoiceLock::run(2, 0, static function (): string {
            return 'done';
        }));

        $this->expectException(BusyException::class);
        InvoiceLock::run(1, 0, static function (): void {
        });
    }

    public function testTheLockIsReleasedAlsoAfterAnError(): void
    {
        try {
            InvoiceLock::run(1, 0, static function (): void {
                throw new \LogicException('failed');
            });
        } catch (\LogicException $error) {
        }

        $this->lockElsewhere(1);
    }
}
