<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/** Another request is working on the same invoice's payment. */
final class BusyException extends \RuntimeException
{
}
