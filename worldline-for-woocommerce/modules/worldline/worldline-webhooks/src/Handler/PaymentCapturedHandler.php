<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Handler;

use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Helper\WebhookHelper;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Helper\MoneyAmountConverter;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\OrderUpdater;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Payment\PaymentSettlement;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Payment\PaymentSettlementValidator;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\WlopWcOrder;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentDetailsResponse;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\WebhooksEvent;
use Worldline\Vendor\OnlinePayments\Sdk\Merchant\MerchantClientInterface;
class PaymentCapturedHandler implements WebhookHandlerInterface
{
    /**
     * Worldline status codes of a payment that can still be paid in full: an
     * authorisation open for (further) captures (5, 56), or a split payment
     * whose voucher part is captured while the shopper pays the rest (55).
     */
    private const OPEN_AUTHORIZATION_STATUS_CODES = [5, 55, 56];
    private MoneyAmountConverter $moneyAmountConverter;
    private OrderUpdater $orderUpdater;
    private MerchantClientInterface $apiClient;
    private PaymentSettlementValidator $settlementValidator;
    public function __construct(MoneyAmountConverter $moneyAmountConverter, OrderUpdater $orderUpdater, MerchantClientInterface $apiClient, PaymentSettlementValidator $settlementValidator)
    {
        $this->moneyAmountConverter = $moneyAmountConverter;
        $this->orderUpdater = $orderUpdater;
        $this->apiClient = $apiClient;
        $this->settlementValidator = $settlementValidator;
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
        $paymentDetails = $this->assertCaptureConfirmedByApi($webhook, $wlopWcOrder);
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
        $handled = $this->orderUpdater->lockOrder($wlopWcOrder, function () use($webhook, $wlopWcOrder, $capturedAmount, $paymentDetails) : void {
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
            /*
             * Checked here, under the lock and against the order as re-read by
             * lockOrder(), so an order total changed after the payment was made
             * is what the payment is measured against.
             */
            $settlement = $this->settlementValidator->validate($order, $paymentDetails);
            if (!$settlement->isSettled()) {
                $this->reportUnsettledCapture($settlement, $paymentDetails, $wlopWcOrder, (string) $webhook->id);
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
    private function assertCaptureConfirmedByApi(WebhooksEvent $webhook, WlopWcOrder $wlopWcOrder) : PaymentDetailsResponse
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
        /*
         * Whether, and how much of, the payment is captured is decided by the
         * settlement check under the order lock, from the captured operations:
         * the payment's status and acquiredAmount do not say it, acquiredAmount
         * already holds the authorised amount before anything is captured.
         */
        return $paymentDetails;
    }
    /**
     * A capture that does not settle the order leaves it unpaid, but it is not a
     * handler error: while the authorisation is open the rest can still be
     * captured, and a closed one below the order total is for the merchant to
     * review, which OrderUpdater has already put on hold with a note.
     */
    private function reportUnsettledCapture(PaymentSettlement $settlement, PaymentDetailsResponse $paymentDetails, WlopWcOrder $wlopWcOrder, string $webhookId) : void
    {
        $statusOutput = $paymentDetails->getStatusOutput();
        $statusCode = $statusOutput ? (int) $statusOutput->getStatusCode() : null;
        $authorizationOpen = \in_array($statusCode, self::OPEN_AUTHORIZATION_STATUS_CODES, \true);
        \do_action($authorizationOpen ? 'wlop.partial_capture_pending' : 'wlop.capture_shortfall', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'webhookId' => $webhookId, 'outcome' => $settlement->outcome(), 'captured' => $this->moneyAmountConverter->centValueToDecimalValue($settlement->paymentCents(), $settlement->paymentCurrency()), 'total' => $this->moneyAmountConverter->centValueToDecimalValue($settlement->orderCents(), $settlement->orderCurrency()), 'paymentCurrency' => $settlement->paymentCurrency(), 'orderCurrency' => $settlement->orderCurrency()]);
    }
}
