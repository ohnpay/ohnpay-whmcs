<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** A WHMCS invoice as the database has it now, read only. */
final class Invoice
{
    /** The statuses in which WHMCS waits for money. */
    private const PAYABLE_STATUSES = ['Unpaid', 'Payment Pending', 'Collections'];

    public int $id;

    public int $clientId;

    /** The number the customer sees. */
    public string $number;

    public string $status;

    /** The client's currency: WHMCS keeps every amount of an invoice in it. */
    public string $currency;

    /** What is left to pay, in satang. Negative when too much was paid. */
    public int $balance;

    private function __construct()
    {
    }

    public static function find(int $id): ?self
    {
        $row = Capsule::table('tblinvoices')
            ->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblinvoices.id', $id)
            ->first(['tblinvoices.userid', 'tblinvoices.invoicenum', 'tblinvoices.status', 'tblinvoices.total', 'tblcurrencies.code']);
        if ($row === null) {
            return null;
        }

        $invoice = new self();
        $invoice->id = $id;
        $invoice->clientId = (int) $row->userid;
        $invoice->number = (string) $row->invoicenum !== '' ? (string) $row->invoicenum : (string) $id;
        $invoice->status = (string) $row->status;
        $invoice->currency = (string) $row->code;
        $invoice->balance = Money::toSatang((string) $row->total) - Ledger::received($id);

        return $invoice;
    }

    public function isPayable(): bool
    {
        return in_array($this->status, self::PAYABLE_STATUSES, true) && $this->balance > 0;
    }

    public function isPaid(): bool
    {
        return $this->status === 'Paid';
    }
}
