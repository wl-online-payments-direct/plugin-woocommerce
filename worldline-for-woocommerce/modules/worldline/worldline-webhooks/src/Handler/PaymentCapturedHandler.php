<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Handler;

use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Helper\WebhookHelper;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Helper\MoneyAmountConverter;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\OrderUpdater;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\WlopWcOrder;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentOutput;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\WebhooksEvent;
use Worldline\Vendor\OnlinePayments\Sdk\Merchant\MerchantClientInterface;
class PaymentCapturedHandler implements WebhookHandlerInterface
{
    /**
     * Worldline status code of a captured payment.
     */
    private const STATUS_CODE_CAPTURED = 9;
    private MoneyAmountConverter $moneyAmountConverter;
    private OrderUpdater $orderUpdater;
    private MerchantClientInterface $apiClient;
    public function __construct(MoneyAmountConverter $moneyAmountConverter, OrderUpdater $orderUpdater, MerchantClientInterface $apiClient)
    {
        $this->moneyAmountConverter = $moneyAmountConverter;
        $this->orderUpdater = $orderUpdater;
        $this->apiClient = $apiClient;
    }
    public function accepts(WebhooksEvent $webhook) : bool
    {
        return $webhook->type === 'payment.captured';
    }
    /**
     * @throws \Exception
     */
    public function handle(WebhooksEvent $webhook, WlopWcOrder $wlopWcOrder) : void
    {
        $capturedAmount = WebhookHelper::paymentCapturedAmount($webhook);
        if ($capturedAmount === null) {
            throw new \Exception("Can't retrieve captured amount. Webhook: {$webhook->id}");
        }
        /*
         * The webhook only notifies about the capture, it is not a proof of it.
         * Done before taking the order lock to keep the API call out of it.
         */
        $this->assertCaptureConfirmedByApi($webhook, $wlopWcOrder);
        /*
         * The per-order lock, which is a different lock from the webhook one this
         * handler already runs under - separate namespaces, on purpose. The
         * shopper's return page writes under the per-order lock, and by the time
         * this handler runs the inner update in WebhookReceivedHandler has already
         * released it, so without this the return page could be mid-update while
         * this side completes the order: two writers, and a status transition the
         * other one had already committed applied a second time. That is another
         * "New order" and "Processing order" mail for the same payment.
         *
         * Taking the lock through lockOrder() also re-reads the order once it is
         * held, so the status guards below compare against what is in the
         * database rather than against the snapshot loaded earlier in this
         * request.
         */
        $handled = $this->orderUpdater->lockOrder($wlopWcOrder, function () use($webhook, $wlopWcOrder, $capturedAmount) : void {
            $order = $wlopWcOrder->order();
            /**
             * Explicit guard, not relying on WooCommerce core to no-op a
             * redundant payment_complete()/update_status('completed') call:
             * a concurrent/duplicate payment.captured delivery for an order
             * that's already completed must not re-trigger completion side
             * effects (e.g. a merchant's woocommerce_order_status_completed
             * hook).
             */
            if ($order->get_status() === 'completed') {
                return;
            }
            $wlopWcOrder->addWorldlineOrderNote(\sprintf(
                /* translators: %s refers to the capture amount */
                \__('Payment of %s successfully captured.', 'worldline-for-woocommerce'),
                $this->moneyAmountConverter->amountOfMoneyAsString($capturedAmount)
            ));
            $transactionId = WebhookHelper::transactionId($webhook);
            $order->payment_complete($transactionId);
            if ($order->get_status() === 'processing' && !$order->needs_processing()) {
                $order->update_status('completed');
            }
            $order->save();
        }, OrderUpdater::WEBHOOK_LOCK_WAIT_SECONDS);
        if (!$handled) {
            /*
             * Thrown rather than swallowed: the executor turns this into
             * `wlop.webhook_handler_error`, so a capture that never reached the
             * order is visible instead of silently missing.
             */
            throw new \Exception("Could not acquire the order lock, capture not applied. Webhook: {$webhook->id}");
        }
    }
    /**
     * Retrieves the payment from the Worldline API and makes sure it is captured
     * and that it belongs to the order the webhook refers to. Anything else,
     * including the API not being reachable, throws, so the order is never
     * completed based on the webhook payload alone.
     *
     * @throws \Exception
     */
    private function assertCaptureConfirmedByApi(WebhooksEvent $webhook, WlopWcOrder $wlopWcOrder) : void
    {
        $paymentId = (string) WebhookHelper::transactionId($webhook);
        if ($paymentId === '') {
            throw new \Exception("Payment ID missing, capture not applied. Webhook: {$webhook->id}");
        }
        try {
            $paymentDetails = $this->apiClient->payments()->getPaymentDetails(WlopWcOrder::basePaymentId($paymentId));
        } catch (\Throwable $exception) {
            throw new \Exception(\sprintf('Could not retrieve payment %s from the Worldline API, capture not applied. Webhook: %s', $paymentId, $webhook->id), 0, $exception);
        }
        $paymentOutput = $paymentDetails->getPaymentOutput();
        if ($paymentOutput === null) {
            throw new \Exception("Payment {$paymentId} has no payment output, capture not applied. Webhook: {$webhook->id}");
        }
        $references = $paymentOutput->getReferences();
        $merchantReference = $references ? (string) $references->getMerchantReference() : '';
        $orderId = (string) $wlopWcOrder->order()->get_id();
        if ($merchantReference !== $orderId) {
            throw new \Exception(\sprintf("Payment %s belongs to merchant reference '%s', not to WC order %s, capture not applied. Webhook: %s", $paymentId, $merchantReference, $orderId, $webhook->id));
        }
        $this->assertPaymentCoversOrder($paymentId, $paymentOutput, $wlopWcOrder, (string) $webhook->id);
        $statusOutput = $paymentDetails->getStatusOutput();
        $statusCode = $statusOutput ? $statusOutput->getStatusCode() : null;
        $acquiredAmount = $paymentOutput->getAcquiredAmount();
        $isCaptured = $statusCode === self::STATUS_CODE_CAPTURED || $acquiredAmount !== null && (int) $acquiredAmount->getAmount() > 0;
        if (!$isCaptured) {
            throw new \Exception(\sprintf('Payment %s is not captured according to the API (status code %s), capture not applied. Webhook: %s', $paymentId, $statusCode ?? 'unknown', $webhook->id));
        }
    }
    /**
     * The payment must be in the order's currency and its amount must cover the
     * order total.
     *
     * The payment's amountOfMoney does not include a credit card surcharge, while
     * the order total does once the surcharge has been added to it as a fee, so
     * the surcharge is added to the payment amount - but only when the payment
     * has one.
     *
     * @throws \Exception
     */
    private function assertPaymentCoversOrder(string $paymentId, PaymentOutput $paymentOutput, WlopWcOrder $wlopWcOrder, string $webhookId) : void
    {
        $order = $wlopWcOrder->order();
        $orderCurrency = (string) $order->get_currency();
        $paymentAmount = $paymentOutput->getAmountOfMoney();
        $paymentCurrency = $paymentAmount ? (string) $paymentAmount->getCurrencyCode() : '';
        if ($paymentAmount === null || $paymentCurrency !== $orderCurrency) {
            throw new \Exception(\sprintf("Payment %s is in currency '%s', WC order %s in '%s', capture not applied. Webhook: %s", $paymentId, $paymentCurrency, (string) $order->get_id(), $orderCurrency, $webhookId));
        }
        $orderTotal = $this->moneyAmountConverter->decimalValueToCentValue((float) $order->get_total(), $orderCurrency);
        $paymentTotal = (int) $paymentAmount->getAmount() + $this->surchargeAmount($paymentOutput, $paymentCurrency);
        if ($paymentTotal < $orderTotal) {
            throw new \Exception(\sprintf('Payment %s amount %d is lower than WC order %s total %d, capture not applied. Webhook: %s', $paymentId, $paymentTotal, (string) $order->get_id(), $orderTotal, $webhookId));
        }
    }
    /**
     * The credit card surcharge of the payment in cents, 0 when there is none.
     */
    private function surchargeAmount(PaymentOutput $paymentOutput, string $paymentCurrency) : int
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
