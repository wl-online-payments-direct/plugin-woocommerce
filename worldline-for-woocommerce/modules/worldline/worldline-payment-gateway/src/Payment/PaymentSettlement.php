<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Payment;

/**
 * The outcome of checking a Worldline payment against the WooCommerce order it
 * belongs to. Amounts are in the smallest currency unit.
 */
class PaymentSettlement
{
    public const SETTLED = 'settled';
    public const SHORTFALL = 'shortfall';
    public const CURRENCY_MISMATCH = 'currency_mismatch';
    private string $outcome;
    private int $paymentCents;
    private int $orderCents;
    private string $paymentCurrency;
    private string $orderCurrency;
    public function __construct(string $outcome, int $paymentCents, int $orderCents, string $paymentCurrency, string $orderCurrency)
    {
        $this->outcome = $outcome;
        $this->paymentCents = $paymentCents;
        $this->orderCents = $orderCents;
        $this->paymentCurrency = $paymentCurrency;
        $this->orderCurrency = $orderCurrency;
    }
    public function isSettled() : bool
    {
        return $this->outcome === self::SETTLED;
    }
    public function outcome() : string
    {
        return $this->outcome;
    }
    public function paymentCents() : int
    {
        return $this->paymentCents;
    }
    public function orderCents() : int
    {
        return $this->orderCents;
    }
    public function paymentCurrency() : string
    {
        return $this->paymentCurrency;
    }
    public function orderCurrency() : string
    {
        return $this->orderCurrency;
    }
}
