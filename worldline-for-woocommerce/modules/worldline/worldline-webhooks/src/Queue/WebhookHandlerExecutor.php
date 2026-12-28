<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Queue;

use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Handler\WebhookHandlerInterface;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks\Helper\WebhookHelper;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Api\WlopWcOrderFactory;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\GatewayIds;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\OrderMetaKeys;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\WlopWcOrder;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Utils\LockerFactoryInterface;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\WebhooksEvent;
use Exception;
use WC_Meta_Data;
class WebhookHandlerExecutor implements WebhookHandlerExecutorInterface
{
    // 5412 (direct CVCO) belongs here too: a voucher leg that is captured while the residual is
    // never paid still reports acquired < ordered, exactly as 5403 did.
    const VOUCHER_IDS = [3112, 5402, 5403, 5412];
    const VOUCHER_SKIP_EVENTS = ['payment.authorization_requested', 'payment.pending_approval', 'payment.pending_completion', 'payment.pending_capture', 'payment.captured', 'payment.cancelled', 'payment.rejected'];
    /**
     * @var WebhookHandlerInterface[]
     */
    private array $handlers;
    private LockerFactoryInterface $lockerFactory;
    /**
     * @param WebhookHandlerInterface[] $handlers
     */
    public function __construct(array $handlers, LockerFactoryInterface $lockerFactory)
    {
        $this->handlers = $handlers;
        $this->lockerFactory = $lockerFactory;
    }
    public function handle(WebhooksEvent $webhook) : void
    {
        $ref = WebhookHelper::reference($webhook);
        if ($ref === null) {
            throw new Exception('Merchant reference not found.');
        }
        $locker = $this->lockerFactory->create((int) $ref);
        if (!$locker->lockBlocking()) {
            \do_action('wlop.webhook_lock_timeout', ['id' => $webhook->id, 'type' => $webhook->type, 'ref' => $ref]);
            return;
        }
        try {
            $this->handleLocked($webhook, $ref);
        } finally {
            $locker->unlock();
        }
    }
    /**
     * Runs while the per-order lock is held. The order is loaded here, not
     * before locking, so a request that just finished waiting for the lock
     * always sees the other request's already-committed changes instead of
     * a stale pre-lock snapshot.
     */
    private function handleLocked(WebhooksEvent $webhook, string $ref) : void
    {
        $wlopWcOrderFactory = new WlopWcOrderFactory();
        $wlopWcOrder = $wlopWcOrderFactory->create($webhook);
        $eventData = ['id' => $webhook->id, 'type' => $webhook->type, 'ref' => $ref, 'object' => $webhook];
        /*
         * The merchant reference only says which order the webhook is about. An order
         * that was not placed with one of our gateways has no Worldline payment, so
         * nothing a webhook says may change it.
         */
        if (!\in_array($wlopWcOrder->order()->get_payment_method(), GatewayIds::ALL, \true)) {
            \do_action('wlop.webhook_order_not_worldline', \array_merge($eventData, ['paymentMethod' => $wlopWcOrder->order()->get_payment_method()]));
            $this->warnAboutPossibleDoubleCharge($webhook, $wlopWcOrder);
            return;
        }
        if ($this->webhookProcessed($wlopWcOrder, $webhook)) {
            return;
        }
        if ($this->belongsToOtherPayment($webhook, $wlopWcOrder)) {
            $this->ignoreOtherPaymentWebhook($webhook, $wlopWcOrder, $ref);
            return;
        }
        \do_action('wlop.webhook_handling_start', $eventData);
        foreach ($this->handlers as $handler) {
            if (!$handler->accepts($webhook)) {
                continue;
            }
            if ($this->shouldSkipVoucherWebhook($webhook)) {
                continue;
            }
            $handlerEventData = \array_merge($eventData, ['handler' => (new \ReflectionClass($handler))->getShortName()]);
            \do_action('wlop.webhook_handler_found', $handlerEventData);
            try {
                $handler->handle($webhook, $wlopWcOrder);
            } catch (\Throwable $exception) {
                \do_action('wlop.webhook_handler_error', ['exception' => $exception]);
                /*
                 * Fail closed: the handlers after this one must not act on a webhook
                 * whose earlier processing (e.g. the sync with the API) failed, and the
                 * webhook is not marked as processed, so it is applied in full if it is
                 * delivered again. Stopping here also keeps the handlers that are not
                 * idempotent (refunds) from running twice on such a redelivery.
                 */
                \do_action('wlop.webhook_handling_aborted', $handlerEventData);
                return;
            }
            \do_action('wlop.webhook_handled', $handlerEventData);
        }
        $this->addProcessedWebhook($wlopWcOrder, $webhook);
        \do_action('wlop.webhook_handling_end', $eventData);
    }
    private function belongsToOtherPayment(WebhooksEvent $webhook, WlopWcOrder $wlopWcOrder) : bool
    {
        if (\strpos((string) $webhook->type, 'payment.') !== 0) {
            return \false;
        }
        $transactionId = WebhookHelper::transactionId($webhook);
        if ($transactionId === null || $transactionId === '') {
            return \false;
        }
        return $wlopWcOrder->isLockedToOtherPayment($transactionId);
    }
    private function ignoreOtherPaymentWebhook(WebhooksEvent $webhook, WlopWcOrder $wlopWcOrder, string $ref) : void
    {
        $transactionId = (string) WebhookHelper::transactionId($webhook);
        $statusCode = WebhookHelper::statusCode($webhook);
        \do_action('wlop.webhook_ignored_locked_payment', ['id' => $webhook->id, 'type' => $webhook->type, 'ref' => $ref, 'transactionId' => $transactionId, 'statusCode' => $statusCode, 'lockedId' => $wlopWcOrder->lockedPaymentId()]);
        if ($this->holdsFunds($webhook)) {
            $wlopWcOrder->addWorldlineOrderNote(\sprintf(
                /* translators: %1$s - other Worldline payment ID, %2$s - its Worldline status code, %3$s - Worldline payment ID the order is paid with */
                \__('Payment %1$s (status %2$s) was reported for this order, but the order is already paid with payment %3$s, so it was not changed. Check whether the customer was charged twice.', 'worldline-for-woocommerce'),
                $transactionId,
                (string) $statusCode,
                $wlopWcOrder->lockedPaymentId()
            ));
        }
        $this->addProcessedWebhook($wlopWcOrder, $webhook);
    }
    /**
     * The shopper opened the Worldline payment page, paid the order with another
     * gateway, and the Worldline payment went through as well. The order stays as it
     * is, but only the merchant can decide which of the payments to give back.
     *
     * The merchant reference is only an order number, which another shop on the same
     * Worldline account can use too, so the note is added only to an order that a
     * Worldline payment was really started for.
     */
    private function warnAboutPossibleDoubleCharge(WebhooksEvent $webhook, WlopWcOrder $wlopWcOrder) : void
    {
        $order = $wlopWcOrder->order();
        if (!$this->holdsFunds($webhook) || (string) $order->get_meta(OrderMetaKeys::CREATION_TIME) === '' || $this->webhookProcessed($wlopWcOrder, $webhook)) {
            return;
        }
        $wlopWcOrder->addWorldlineOrderNote(\sprintf(
            /* translators: %1$s - Worldline payment ID, %2$s - its Worldline status code, %3$s - name of the payment method of the order */
            \__('Payment %1$s (status %2$s) was reported for this order, but the payment method of the order is %3$s, so the order was not changed. Check whether the customer was charged twice.', 'worldline-for-woocommerce'),
            (string) WebhookHelper::transactionId($webhook),
            (string) WebhookHelper::statusCode($webhook),
            $order->get_payment_method_title() ?: $order->get_payment_method()
        ));
        $this->addProcessedWebhook($wlopWcOrder, $webhook);
    }
    /**
     * Whether the payment of the webhook is authorised or captured.
     */
    private function holdsFunds(WebhooksEvent $webhook) : bool
    {
        $payment = $webhook->getPayment();
        $statusOutput = $payment ? $payment->getStatusOutput() : null;
        $statusCategory = $statusOutput ? $statusOutput->getStatusCategory() : null;
        return \in_array($statusCategory, ['PENDING_MERCHANT', 'COMPLETED'], \true);
    }
    protected function wlopWebhookId(WebhooksEvent $webhook) : string
    {
        $transactionId = WebhookHelper::transactionId($webhook);
        $statusCode = (string) WebhookHelper::statusCode($webhook);
        return $webhook->type . '_' . $transactionId . '_' . $statusCode;
    }
    protected function addProcessedWebhook(WlopWcOrder $wlopWcOrder, WebhooksEvent $webhook) : void
    {
        $wlopWcOrder->order()->add_meta_data(OrderMetaKeys::PROCESSED_WEBHOOKS, $this->wlopWebhookId($webhook));
        $wlopWcOrder->order()->save();
    }
    public function webhookProcessed(WlopWcOrder $wlopWcOrder, WebhooksEvent $webhook) : bool
    {
        /** @var $webhookIdsMeta */
        $webhookIdsMeta = $wlopWcOrder->order()->get_meta(OrderMetaKeys::PROCESSED_WEBHOOKS, \false);
        if (!\is_array($webhookIdsMeta)) {
            return \false;
        }
        $processedWebhooks = \array_map(static function (WC_Meta_Data $webhookIdMeta) : string {
            return (string) $webhookIdMeta->get_data()['value'];
        }, $webhookIdsMeta);
        return \in_array($this->wlopWebhookId($webhook), $processedWebhooks, \true);
    }
    /**
     * @param WebhooksEvent $webhook
     *
     * @return bool
     */
    private function shouldSkipVoucherWebhook(WebhooksEvent $webhook) : bool
    {
        $type = $webhook->type;
        if (!\in_array($type, self::VOUCHER_SKIP_EVENTS, \true)) {
            return \false;
        }
        $paymentOutput = $webhook->getPayment()->getPaymentOutput();
        $redirectOutput = $paymentOutput->getRedirectPaymentMethodSpecificOutput();
        $productId = $redirectOutput ? $redirectOutput->getPaymentProductId() : null;
        if (!\in_array((int) $productId, self::VOUCHER_IDS, \true)) {
            return \false;
        }
        $amount = $paymentOutput->getAmountOfMoney()->getAmount();
        $acquired = $paymentOutput->getAcquiredAmount() ? $paymentOutput->getAcquiredAmount()->getAmount() : 0;
        return $amount !== $acquired;
    }
}
