<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Payment;

use Worldline\Vendor\OnlinePayments\Sdk\Domain\OperationOutput;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentDetailsResponse;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentOutput;
use WC_Order;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Helper\MoneyAmountConverter;
/**
 * The one financial check every path applies before it marks an order as paid:
 * the payment must be in the order's currency and the amount actually captured
 * must cover the order total.
 *
 * Neither amountOfMoney nor acquiredAmount says what was captured: both keep the
 * authorised amount, before and after a (partial) capture. Every capture is an
 * operation of its own on the payment, so the captured amount is the sum of the
 * operations Worldline reports as captured.
 *
 * A credit card surcharge is added to the order total as a fee, while the
 * payment is made for the net amount, so the surcharge is added to the captured
 * amount - but only when the payment has one in its own currency.
 */
class PaymentSettlementValidator
{
    private const STATUS_CODE_CAPTURED = 9;
    private MoneyAmountConverter $moneyAmountConverter;
    public function __construct(MoneyAmountConverter $moneyAmountConverter)
    {
        $this->moneyAmountConverter = $moneyAmountConverter;
    }
    public function validate(WC_Order $order, PaymentDetailsResponse $paymentDetails) : PaymentSettlement
    {
        $orderCurrency = (string) $order->get_currency();
        $orderCents = $this->moneyAmountConverter->decimalValueToCentValue((float) $order->get_total(), $orderCurrency);
        $paymentOutput = $paymentDetails->getPaymentOutput() ?? new PaymentOutput();
        $paymentAmount = $paymentOutput->getAmountOfMoney();
        $paymentCurrency = $paymentAmount ? (string) $paymentAmount->getCurrencyCode() : '';
        if ($paymentAmount === null || $paymentCurrency !== $orderCurrency) {
            return new PaymentSettlement(PaymentSettlement::CURRENCY_MISMATCH, $paymentAmount ? (int) $paymentAmount->getAmount() : 0, $orderCents, $paymentCurrency, $orderCurrency);
        }
        $capturedCents = $this->capturedCents($paymentDetails, $orderCurrency) + $this->surchargeCents($paymentOutput, $paymentCurrency);
        $outcome = $capturedCents < $orderCents ? PaymentSettlement::SHORTFALL : PaymentSettlement::SETTLED;
        return new PaymentSettlement($outcome, $capturedCents, $orderCents, $paymentCurrency, $orderCurrency);
    }
    /**
     * Each operation is counted once, by its ID, so a capture listed twice does
     * not count twice.
     */
    private function capturedCents(PaymentDetailsResponse $paymentDetails, string $currency) : int
    {
        $operations = $paymentDetails->getOperations() ?? [];
        if ($operations === []) {
            return $this->capturedCentsWithoutOperations($paymentDetails, $currency);
        }
        $captured = [];
        foreach ($operations as $operation) {
            $operationId = (string) $operation->getId();
            if (isset($captured[$operationId])) {
                continue;
            }
            $captured[$operationId] = $this->operationCapturedCents($operation, $currency);
        }
        return \array_sum($captured);
    }
    private function operationCapturedCents(OperationOutput $operation, string $currency) : int
    {
        $statusOutput = $operation->getStatusOutput();
        $statusCode = $statusOutput ? (int) $statusOutput->getStatusCode() : null;
        if ($statusCode !== self::STATUS_CODE_CAPTURED) {
            return 0;
        }
        $amount = $operation->getAmountOfMoney();
        if ($amount === null || (string) $amount->getCurrencyCode() !== $currency) {
            return 0;
        }
        return \max(0, (int) $amount->getAmount());
    }
    /**
     * Without operations there is a single payment: when it is captured, what it
     * acquired is what was captured.
     */
    private function capturedCentsWithoutOperations(PaymentDetailsResponse $paymentDetails, string $currency) : int
    {
        $statusOutput = $paymentDetails->getStatusOutput();
        $statusCode = $statusOutput ? (int) $statusOutput->getStatusCode() : null;
        if ($statusCode !== self::STATUS_CODE_CAPTURED) {
            return 0;
        }
        $paymentOutput = $paymentDetails->getPaymentOutput();
        $acquired = $paymentOutput ? $paymentOutput->getAcquiredAmount() : null;
        if ($acquired === null || (string) $acquired->getCurrencyCode() !== $currency) {
            return 0;
        }
        return \max(0, (int) $acquired->getAmount());
    }
    private function surchargeCents(PaymentOutput $paymentOutput, string $paymentCurrency) : int
    {
        $surchargeOutput = $paymentOutput->getSurchargeSpecificOutput();
        if ($surchargeOutput === null) {
            return 0;
        }
        $surchargeAmount = $surchargeOutput->getSurchargeAmount();
        if ($surchargeAmount === null || (string) $surchargeAmount->getCurrencyCode() !== $paymentCurrency) {
            return 0;
        }
        return \max(0, (int) $surchargeAmount->getAmount());
    }
}
