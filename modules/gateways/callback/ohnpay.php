<?php

/** Every public request of the OhnPay gateway. `OhnPay\Whmcs\Endpoint` decides what to do with it. */

declare(strict_types=1);

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../ohnpay/autoload.php';

OhnPay\Whmcs\Text::useCustomerLanguage($_SESSION['Language'] ?? null);

OhnPay\Whmcs\Endpoint::handle($_GET, $_POST, $_SERVER, (string) file_get_contents('php://input'))->send();
