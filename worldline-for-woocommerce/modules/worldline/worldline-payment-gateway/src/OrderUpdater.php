<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway;

use Exception;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Utils\LockerFactoryInterface;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\Utils\LockerInterface;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Fee\FeeFactory;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Helper\MoneyAmountConverter;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Payment\PaymentSettlement;
use Worldline\Vendor\Worldline\WorldlineForWoocommerce\WorldlinePaymentGateway\Payment\PaymentSettlementValidator;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentDetailsResponse;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentOutput;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentResponse;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\PaymentStatusOutput;
use Worldline\Vendor\OnlinePayments\Sdk\Merchant\MerchantClientInterface;
use Worldline\Vendor\OnlinePayments\Sdk\Merchant\Products\GetPaymentProductParams;
class OrderUpdater
{
    /**
     * How long an interactive caller should wait for a concurrent writer.
     *
     * Sized against what the webhook actually takes end to end, roughly a second.
     *
     * Only for callers that are not themselves a page load - in practice the
     * return page's AJAX poll. A page load wants PAGE_LOAD_LOCK_WAIT_SECONDS.
     */
    public const INTERACTIVE_LOCK_WAIT_SECONDS = 3.0;
    /**
     * How long a caller running inside a page load should wait for a concurrent writer.
     *
     * Short on purpose, and not for the sake of the shopper's patience. This runs on
     * `wp` @5, which is before `wc_clear_cart_after_payment()` on `template_redirect`
     * @20 - so every second spent here is a second the request holds a session
     * snapshot taken while the cart was still full, before it has emptied and
     * persisted it. `WC_Session_Handler::save_data()` rewrites the session as one
     * blob with no version check, so any request from the same shopper that is in
     * flight across that write puts the full cart back and the shopper finds the cart
     * still there after paying. Keeping this phase under a second leaves a window too
     * narrow for a second request to land in.
     *
     * Losing the race here does not lose the write. The return page ships a polling
     * script whose whole job is to settle the status asynchronously, and its
     * forceUpdate call still gets the full INTERACTIVE_LOCK_WAIT_SECONDS budget - by
     * which point the empty cart is already durable, so waiting there is free.
     */
    public const PAGE_LOAD_LOCK_WAIT_SECONDS = 0.3;
    /**
     * How long a webhook delivery should wait for a concurrent writer.
     *
     * Nobody is looking at a webhook request, so there is no page to keep
     * responsive, and skipping is not an option the way it is for a caller that
     * only refreshes state: a dropped `payment.captured` loses the capture note
     * and the completion that goes with it. So this waits well past the time an
     * interactive writer can hold the lock - one API call plus a save - rather
     * than the short interactive budget.
     */
    public const WEBHOOK_LOCK_WAIT_SECONDS = 10.0;
    protected const LOCK_POLL_MICROSECONDS = 150000;
    protected MerchantClientInterface $apiClient;
    protected LockerFactoryInterface $lockerFactory;
    protected MoneyAmountConverter $moneyAmountConverter;
    private FeeFactory $feeFactory;
    private PaymentSettlementValidator $settlementValidator;
    public function __construct(MerchantClientInterface $apiClient, LockerFactoryInterface $lockerFactory, MoneyAmountConverter $moneyAmountConverter, FeeFactory $feeFactory, PaymentSettlementValidator $settlementValidator)
    {
        $this->apiClient = $apiClient;
        $this->lockerFactory = $lockerFactory;
        $this->moneyAmountConverter = $moneyAmountConverter;
        $this->feeFactory = $feeFactory;
        $this->settlementValidator = $settlementValidator;
    }
    /**
     * Runs the callback while holding this order's lock.
     *
     * lock() is atomic: if another request already holds it, it returns false
     * immediately instead of racing on a separate isLocked() check.
     *
     * Skipping is an optimisation only while the other writer is putting in the
     * same or newer information. That does not hold for the return page, which
     * has the most authoritative view of the attempt in progress - it was handed
     * the hostedCheckoutId and has just fetched that exact checkout. Such callers
     * pass $waitSeconds so the write happens instead of being dropped.
     *
     * @return bool Whether the callback actually ran.
     */
    public function lockOrder(WlopWcOrder $wlopWcOrder, callable $callback, float $waitSeconds = 0.0) : bool
    {
        $locker = $this->lockerFactory->create($wlopWcOrder->order()->get_id());
        if (!$this->acquire($locker, $waitSeconds)) {
            /*
             * A dropped write used to be invisible: callers could not tell
             * "updated, this status is final" from "did nothing", and rendered a
             * stale status as final.
             */
            \do_action('wlop.order_update_skipped', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'waitSeconds' => $waitSeconds]);
            return \false;
        }
        try {
            $wlopWcOrder->refresh();
        } catch (\Throwable $exception) {
            $locker->unlock();
            \do_action('wlop.order_update_skipped', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'waitSeconds' => $waitSeconds, 'exception' => $exception]);
            return \false;
        }
        try {
            $callback();
        } finally {
            $locker->unlock();
        }
        return \true;
    }
    /**
     * Takes the lock, optionally waiting a bounded time for the current holder.
     *
     * Deliberately not LockerInterface::lockBlocking(): that uses
     * `utils.locker.timeout`, which is at least 30 seconds - a sane ceiling for a
     * background job and far too long for a page the shopper is looking at.
     */
    protected function acquire(LockerInterface $locker, float $waitSeconds) : bool
    {
        if ($locker->lock()) {
            return \true;
        }
        if ($waitSeconds <= 0.0) {
            return \false;
        }
        $deadline = \microtime(\true) + $waitSeconds;
        while (\microtime(\true) < $deadline) {
            \usleep(self::LOCK_POLL_MICROSECONDS);
            if ($locker->lock()) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * Retrieves and saves the current status from the API,
     * updates WC status/notes if needed.
     *
     * When $candidateTransactionId is given (e.g. the payment a webhook refers
     * to), that payment is retrieved instead of the stored one, and it becomes
     * the order's transaction ID only once the API confirms it belongs to the order.
     */
    public function update(WlopWcOrder $wlopWcOrder, float $waitSeconds = 0.0, ?string $candidateTransactionId = null) : bool
    {
        return $this->lockOrder($wlopWcOrder, function () use($wlopWcOrder, $candidateTransactionId) : void {
            if ($this->paidWithOtherGateway($wlopWcOrder)) {
                return;
            }
            if ($candidateTransactionId !== null && $wlopWcOrder->isLockedToOtherPayment($candidateTransactionId)) {
                \do_action('wlop.order_update_ignored_locked_payment', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'id' => $candidateTransactionId, 'lockedId' => $wlopWcOrder->lockedPaymentId()]);
                $candidateTransactionId = null;
            }
            $paymentDetails = $this->refreshWlopData($wlopWcOrder, $candidateTransactionId);
            if ($paymentDetails) {
                $this->addSurchargeIfPossible($wlopWcOrder, $paymentDetails->getPaymentOutput());
                $this->adjustWcStatus($wlopWcOrder, $paymentDetails);
                $this->checkExemptionInfo($wlopWcOrder, $paymentDetails->getPaymentOutput(), $paymentDetails->getStatusOutput());
                $this->updateOrderDetailsMeta($wlopWcOrder, $paymentDetails);
                $this->rebuildPaymentsFromOperations($wlopWcOrder, $paymentDetails);
                $this->lockIfFullyPaid($wlopWcOrder, $paymentDetails);
                $wlopWcOrder->order()->save();
            }
        }, $waitSeconds);
    }
    /**
     * Saves the current status from the given API response,
     * updates WC status/notes if needed.
     */
    public function updateFromResponse(WlopWcOrder $wlopWcOrder, PaymentResponse $paymentResponse, float $waitSeconds = 0.0) : bool
    {
        return $this->lockOrder($wlopWcOrder, function () use($wlopWcOrder, $paymentResponse) : void {
            if ($this->paidWithOtherGateway($wlopWcOrder)) {
                return;
            }
            $paymentId = (string) $paymentResponse->getId();
            if ($wlopWcOrder->isLockedToOtherPayment($paymentId)) {
                \do_action('wlop.order_update_ignored_locked_payment', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'id' => $paymentId, 'lockedId' => $wlopWcOrder->lockedPaymentId()]);
                return;
            }
            $this->updateStatusMeta($wlopWcOrder, $paymentResponse->getStatusOutput());
            $this->addSurchargeIfPossible($wlopWcOrder, $paymentResponse->getPaymentOutput());
            $this->adjustWcStatus($wlopWcOrder, $paymentResponse);
            $this->checkExemptionInfo($wlopWcOrder, $paymentResponse->getPaymentOutput(), $paymentResponse->getStatusOutput());
            $this->updateOrderDetailsMeta($wlopWcOrder, $paymentResponse);
            $this->rebuildPaymentsFromOperations($wlopWcOrder, $paymentResponse);
            $this->lockIfFullyPaid($wlopWcOrder, $paymentResponse);
            $wlopWcOrder->order()->save();
        }, $waitSeconds);
    }
    private function lockIfFullyPaid(WlopWcOrder $wlopWcOrder, $response) : void
    {
        $transactionId = $wlopWcOrder->transactionId();
        $paymentId = (string) $response->getId();
        if ($transactionId === '' || $paymentId === '' || !WlopWcOrder::samePayment($transactionId, $paymentId)) {
            return;
        }
        $statusOutput = $response->getStatusOutput();
        if (!$statusOutput || !\in_array((int) $statusOutput->getStatusCode(), WlopWcOrder::PAID_STATUS_CODES, \true)) {
            return;
        }
        $paymentOutput = $response->getPaymentOutput();
        if (!$paymentOutput instanceof PaymentOutput || !$this->isFullAmountAcquired($paymentOutput)) {
            return;
        }
        $wlopWcOrder->lockToPayment($transactionId);
    }
    private function isFullAmountAcquired(PaymentOutput $paymentOutput) : bool
    {
        $amountOfMoney = $paymentOutput->getAmountOfMoney();
        $acquiredAmount = $paymentOutput->getAcquiredAmount();
        if (!$amountOfMoney || !$acquiredAmount) {
            return \true;
        }
        return (int) $acquiredAmount->getAmount() >= (int) $amountOfMoney->getAmount();
    }
    private function paidWithOtherGateway(WlopWcOrder $wlopWcOrder) : bool
    {
        if ($wlopWcOrder->isWorldlinePayment()) {
            return \false;
        }
        \do_action('wlop.order_update_ignored_other_gateway', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'paymentMethod' => $wlopWcOrder->order()->get_payment_method()]);
        return \true;
    }
    /**
     * Rebuilds the per-tender list from PaymentDetailsResponse->getOperations().
     *
     * @param PaymentDetailsResponse|PaymentResponse $response
     */
    private function rebuildPaymentsFromOperations(WlopWcOrder $wlopWcOrder, $response) : void
    {
        if (!\method_exists($response, 'getOperations')) {
            $paymentId = (string) $response->getId();
            if ($paymentId === '') {
                return;
            }
            try {
                $response = $this->apiClient->payments()->getPaymentDetails($this->basePaymentId($paymentId));
            } catch (\Throwable $e) {
                return;
            }
        }
        $operations = $response->getOperations() ?? [];
        if (empty($operations)) {
            return;
        }
        $methodTotals = $this->aggregateOperationTotalsByMethod($operations);
        $methodCaptures = $this->aggregateCapturesByMethod($response);
        $entries = [];
        foreach ($operations as $op) {
            $statusOutput = $op->getStatusOutput();
            $statusCode = $statusOutput ? (int) $statusOutput->getStatusCode() : null;
            if (!$this->isTenderOperationStatus($statusCode)) {
                continue;
            }
            $opId = (string) $op->getId();
            if ($opId === '') {
                continue;
            }
            try {
                $payment = $this->apiClient->payments()->getPayment($opId);
            } catch (\Throwable $e) {
                continue;
            }
            $paymentOutput = $payment->getPaymentOutput();
            if (!$paymentOutput) {
                continue;
            }
            $productId = $this->getPaymentMethodProductId($paymentOutput);
            $methodName = $this->getPaymentMethodName($wlopWcOrder, $productId, $paymentOutput);
            $fraudResult = $this->getPaymentMethodFraudResult($paymentOutput);
            $money = $op->getAmountOfMoney();
            $cardOutput = $paymentOutput->getCardPaymentMethodSpecificOutput();
            $card = $cardOutput ? $cardOutput->getCard() : null;
            $methodOutput = $cardOutput;
            if (!$methodOutput) {
                $methodOutput = $paymentOutput->getMobilePaymentMethodSpecificOutput();
            }
            $threeds = $methodOutput ? $methodOutput->getThreeDSecureResults() : null;
            $sepaOutput = $paymentOutput->getSepaDirectDebitPaymentMethodSpecificOutput();
            $sepaMandateRef = '';
            if ($sepaOutput && $sepaOutput->getPaymentProduct771SpecificOutput()) {
                $sepaMandateRef = (string) $sepaOutput->getPaymentProduct771SpecificOutput()->getMandateReference();
            }
            $tenderAmount = $money ? (int) $money->getAmount() : 0;
            $method = (string) $op->getPaymentMethod();
            $refundedCents = (int) ($methodTotals[$method]['refunded'] ?? 0);
            $pendingRefundCents = (int) ($methodTotals[$method]['pending_refund'] ?? 0);
            $cancelledCents = (int) ($methodTotals[$method]['cancelled'] ?? 0);
            $methodCapturedCents = (int) ($methodCaptures[$method] ?? 0);
            $displayStatus = (string) $op->getStatus();
            $displayStatusCode = $statusCode;
            if ($tenderAmount > 0 && $cancelledCents >= $tenderAmount) {
                $displayStatus = 'CANCELLED';
                $displayStatusCode = 6;
            } elseif ($tenderAmount > 0 && $refundedCents >= $tenderAmount) {
                $displayStatus = 'REFUNDED';
                $displayStatusCode = 8;
            } elseif ($pendingRefundCents > 0) {
                $displayStatus = 'PENDING_REFUND';
                $displayStatusCode = 81;
            } elseif ($tenderAmount > 0 && $methodCapturedCents >= $tenderAmount && \in_array($statusCode, [5, 52, 56, 91, 92, 99], \true)) {
                $displayStatus = 'CAPTURED';
                $displayStatusCode = 9;
            }
            $entries[] = ['paymentId' => $opId, 'productId' => $productId, 'methodName' => (string) ($methodName ?? ''), 'amountCents' => $tenderAmount, 'currency' => $money ? (string) $money->getCurrencyCode() : '', 'statusCode' => $displayStatusCode, 'status' => $displayStatus, 'card' => ['bin' => $card ? (string) $card->getBin() : '', 'number' => $card ? (string) $card->getCardNumber() : ''], 'fraudResult' => (string) ($fraudResult ?? ''), 'threeDS' => ['liability' => $threeds ? (string) $threeds->getLiability() : '', 'appliedExemption' => $threeds ? (string) $threeds->getAppliedExemption() : '', 'authenticationStatus' => $threeds ? $this->getThreeDSAuthenticationStatus($threeds->getAuthenticationStatus()) : ''], 'sepaMandateReference' => $sepaMandateRef, 'capturedAmountCents' => $tenderAmount, 'cancelledAmountCents' => $cancelledCents, 'pendingCaptureAmountCents' => 0, 'refundedAmountCents' => $refundedCents, 'pendingRefundAmountCents' => $pendingRefundCents, 'updatedAt' => \time()];
        }
        if ($entries === []) {
            return;
        }
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENTS, (string) \wp_json_encode($entries));
    }
    /**
     * Walk operations[] and bucket amounts by Worldline paymentMethod string
     * ("redirect", "card", ...) so each tender can be matched to its refunds.
     *
     * @param array $operations
     * @return array<string, array{captured: int, refunded: int, pending_refund: int}>
     */
    private function aggregateOperationTotalsByMethod(array $operations) : array
    {
        $totals = [];
        foreach ($operations as $op) {
            $method = (string) $op->getPaymentMethod();
            if ($method === '') {
                continue;
            }
            $statusOutput = $op->getStatusOutput();
            $statusCode = $statusOutput ? (int) $statusOutput->getStatusCode() : null;
            $bucket = $this->statusBucket($statusCode);
            if ($bucket === null) {
                continue;
            }
            $money = $op->getAmountOfMoney();
            $amount = $money ? (int) $money->getAmount() : 0;
            if (!isset($totals[$method])) {
                $totals[$method] = ['captured' => 0, 'refunded' => 0, 'pending_refund' => 0, 'cancelled' => 0];
            }
            $totals[$method][$bucket] += $amount;
        }
        return $totals;
    }
    private function statusBucket(?int $statusCode) : ?string
    {
        if ($statusCode === 9) {
            return 'captured';
        }
        if ($statusCode === 8) {
            return 'refunded';
        }
        if ($statusCode === 81) {
            return 'pending_refund';
        }
        if (\in_array($statusCode, [6, 62, 75], \true)) {
            return 'cancelled';
        }
        return null;
    }
    /**
     * Tender operations are the original payment captures/authorizations.
     * Refund and cancel operations (status codes 8, 81, 1, 6, 61, 62, 64, 75)
     * are sibling entries in operations[] that fold into a tender via paymentMethod.
     */
    /**
     * @param mixed $response
     * @return array<string, int>
     */
    private function aggregateCapturesByMethod($response) : array
    {
        $byMethod = [];
        if (!\is_object($response) || !\method_exists($response, 'getId')) {
            return $byMethod;
        }
        $paymentId = (string) $response->getId();
        if ($paymentId === '') {
            return $byMethod;
        }
        try {
            $capturesResponse = $this->apiClient->captures()->getCaptures($this->basePaymentId($paymentId));
            foreach ((array) $capturesResponse->getCaptures() as $capture) {
                if (\strtoupper((string) $capture->getStatus()) !== 'CAPTURED') {
                    continue;
                }
                $captureOutput = $capture->getCaptureOutput();
                if (!$captureOutput) {
                    continue;
                }
                $method = (string) $captureOutput->getPaymentMethod();
                if ($method === '') {
                    continue;
                }
                $money = $captureOutput->getAmountOfMoney();
                $amount = $money ? (int) $money->getAmount() : 0;
                if ($amount <= 0) {
                    continue;
                }
                $byMethod[$method] = ($byMethod[$method] ?? 0) + $amount;
            }
        } catch (\Throwable $e) {
        }
        return $byMethod;
    }
    private function basePaymentId(?string $id) : string
    {
        if ($id === null || $id === '') {
            return (string) $id;
        }
        if (\str_contains($id, '_')) {
            return $id;
        }
        return \substr($id, 0, -3) . '000';
    }
    private function isTenderOperationStatus(?int $statusCode) : bool
    {
        if ($statusCode === null) {
            return \false;
        }
        $nonTender = [8, 81, 85, 1, 6, 61, 62, 64, 75, 2, 57, 59, 73, 83, 93];
        return !\in_array($statusCode, $nonTender, \true);
    }
    /**
     * @param WlopWcOrder $wlopWcOrder
     * @param string|null $candidateTransactionId A payment to use instead of the stored one,
     *                                            stored only if it belongs to the order.
     * @return PaymentDetailsResponse|PaymentResponse|null
     * @throws Exception
     * phpcs:disable Worldline.CodeQuality.ReturnTypeDeclaration.NoReturnType
     */
    protected function refreshWlopData(WlopWcOrder $wlopWcOrder, ?string $candidateTransactionId = null)
    {
        $transactionId = $candidateTransactionId !== null && $candidateTransactionId !== '' ? WlopWcOrder::basePaymentId($candidateTransactionId) : $wlopWcOrder->transactionId();
        // phpcs:disable Worldline.CodeQuality.NoElse.ElseFound
        if ($transactionId) {
            $paymentDetails = $this->apiClient->payments()->getPaymentDetails($transactionId);
        } else {
            $paymentDetails = $this->paymentDetailsFromHostedCheckout($wlopWcOrder);
            $transactionId = $paymentDetails ? (string) $paymentDetails->getId() : '';
        }
        if (!$paymentDetails) {
            return null;
        }
        /*
         * Nothing of a payment of another order may be applied to this one: not its
         * status, and not its ID as this order's transaction ID.
         */
        $this->assertPaymentBelongsToOrder($wlopWcOrder, $paymentDetails->getPaymentOutput(), $transactionId);
        // A no-op when it is the stored transaction ID already.
        $wlopWcOrder->setTransactionId($transactionId);
        $statusOutput = $paymentDetails->getStatusOutput();
        if ($statusOutput) {
            $this->updateStatusMeta($wlopWcOrder, $statusOutput);
        }
        return $paymentDetails;
    }
    /**
     * The merchant reference of every payment the plugin creates is the WC order ID.
     *
     * @throws Exception
     */
    protected function assertPaymentBelongsToOrder(WlopWcOrder $wlopWcOrder, ?PaymentOutput $paymentOutput, string $paymentId) : void
    {
        $references = $paymentOutput ? $paymentOutput->getReferences() : null;
        $merchantReference = $references ? (string) $references->getMerchantReference() : '';
        $orderId = (string) $wlopWcOrder->order()->get_id();
        if ($merchantReference !== $orderId) {
            throw new Exception(\sprintf("Payment %s belongs to merchant reference '%s', not to WC order %s, order not updated.", $paymentId, $merchantReference, $orderId));
        }
    }
    /**
     * @throws Exception
     */
    protected function paymentDetailsFromHostedCheckout(WlopWcOrder $wlopWcOrder) : ?PaymentResponse
    {
        $hostedCheckoutId = $wlopWcOrder->hostedCheckoutId();
        if (!$hostedCheckoutId) {
            return null;
        }
        $hostedCheckout = $this->apiClient->hostedCheckout()->getHostedCheckout($hostedCheckoutId);
        $createdPaymentOutput = $hostedCheckout->getCreatedPaymentOutput();
        if (!$createdPaymentOutput) {
            return null;
        }
        return $createdPaymentOutput->getPayment();
    }
    protected function checkExemptionInfo(WlopWcOrder $wlopWcOrder, PaymentOutput $paymentOutput, PaymentStatusOutput $statusOutput) : void
    {
        // skip failed/cancelled
        if (!\in_array($statusOutput->getStatusCategory(), ['PENDING_PAYMENT', 'PENDING_MERCHANT', 'PENDING_CONNECT_OR_3RD_PARTY', 'COMPLETED'], \true)) {
            return;
        }
        //skip changing 3DS related data
        if ($statusOutput->getStatusCategory() === 'PENDING_CONNECT_OR_3RD_PARTY' && \in_array($statusOutput->getStatusCode(), [46, 71, 72, 81, 82])) {
            return;
        }
        $methodOutput = $paymentOutput->getCardPaymentMethodSpecificOutput();
        if (!$methodOutput) {
            $methodOutput = $paymentOutput->getMobilePaymentMethodSpecificOutput();
        }
        if (!$methodOutput) {
            return;
        }
        $threedsResults = $methodOutput->getThreeDSecureResults();
        if (!$threedsResults) {
            return;
        }
        $appliedExemption = $threedsResults->getAppliedExemption();
        $liability = $threedsResults->getLiability();
        if ($wlopWcOrder->order()->get_meta(OrderMetaKeys::THREE_D_SECURE_LIABILITY) !== ($liability ?? '') || $wlopWcOrder->order()->get_meta(OrderMetaKeys::THREE_D_SECURE_APPLIED_EXEMPTION) !== ($appliedExemption ?? '')) {
            $wlopWcOrder->addWorldlineOrderNote(\sprintf(
                /* translators: %1$s - newline, %2$s, %3$s - values from the API like 'low-value',  'issuer' */
                \__('3DS results%1$sApplied exemption: %2$s%1$sLiability: %3$s', 'worldline-for-woocommerce'),
                '<br/>',
                $appliedExemption ?: 'na',
                $liability ?: 'na'
            ));
        }
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::THREE_D_SECURE_APPLIED_EXEMPTION, $appliedExemption);
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::THREE_D_SECURE_LIABILITY, $liability);
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::THREE_D_SECURE_AUTHENTICATION_STATUS, $this->getThreeDSAuthenticationStatus($threedsResults->getAuthenticationStatus()));
    }
    private function getThreeDSAuthenticationStatus(?string $key) : string
    {
        $statusMap = ['Y' => 'Authentication succeeded', 'A' => 'Authentication attempted', 'I' => 'Information only, liability shifted to the merchant', 'N' => 'Authentication failed', 'R' => 'Authentication rejected', 'U' => 'Authentication unavailable', 'C' => 'Authentication required'];
        if ($key === null) {
            return '';
        }
        return $statusMap[$key] ?? '';
    }
    /**
     * @param WlopWcOrder $wlopWcOrder
     * @param PaymentDetailsResponse|PaymentResponse|null $paymentResponse
     * @return void
     */
    protected function updateOrderDetailsMeta(WlopWcOrder $wlopWcOrder, $paymentResponse = null) : void
    {
        $paymentOutput = $paymentResponse->getPaymentOutput();
        $productId = $this->getPaymentMethodProductId($paymentOutput);
        $methodName = $this->getPaymentMethodName($wlopWcOrder, $productId, $paymentOutput);
        $fraudResult = $this->getPaymentMethodFraudResult($paymentOutput);
        $totals = $this->calculateCapturedAndCancelledAmounts($paymentResponse);
        // Cancelled/rejected payments have no acquired amount; fall back to the order amount.
        $acquired = $paymentOutput->getAcquiredAmount() ?? $paymentOutput->getAmountOfMoney();
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_METHOD_PRODUCT_ID, $productId);
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_METHOD_NAME, $methodName);
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_STATUS, $paymentResponse->getStatus());
        if ($acquired) {
            $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_TOTAL_AMOUNT, $acquired->getAmount());
            $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_CURRENCY_CODE, $acquired->getCurrencyCode());
        }
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_FRAUD_RESULT, $fraudResult);
        $cardOutput = $paymentOutput->getCardPaymentMethodSpecificOutput();
        $card = $cardOutput ? $cardOutput->getCard() : null;
        if ($card) {
            $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_CARD_BIN, $card->getBin());
            $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_CARD_NUMBER, $card->getCardNumber());
        }
        $sepaOutput = $paymentOutput->getSepaDirectDebitPaymentMethodSpecificOutput();
        if ($sepaOutput && $sepaOutput->getPaymentProduct771SpecificOutput()) {
            $mandateReference = $sepaOutput->getPaymentProduct771SpecificOutput()->getMandateReference();
            if (!empty($mandateReference)) {
                $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::SEPA_MANDATE_REFERENCE, $mandateReference);
            }
        }
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_CAPTURED_AMOUNT, $totals['captured']);
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_CANCELED_AMOUNT, $totals['cancelled']);
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::PAYMENT_PENDING_CAPTURE_AMOUNT, $totals['pending_capture']);
        $this->upsertPaymentEntry($wlopWcOrder, $paymentResponse, $productId, $methodName, $fraudResult, $totals);
    }
    /**
     * @param PaymentDetailsResponse|PaymentResponse $paymentResponse
     * @param array{captured: int, cancelled: int, pending_capture: int, pending_cancel: int} $totals
     */
    private function upsertPaymentEntry(WlopWcOrder $wlopWcOrder, $paymentResponse, ?int $productId, ?string $methodName, ?string $fraudResult, array $totals) : void
    {
        $paymentId = (string) $paymentResponse->getId();
        if ($paymentId === '') {
            return;
        }
        $entry = $this->buildPaymentEntry($paymentResponse, $productId, $methodName, $fraudResult, $totals);
        $order = $wlopWcOrder->order();
        $raw = (string) $order->get_meta(OrderMetaKeys::PAYMENTS);
        $decoded = $raw !== '' ? \json_decode($raw, \true) : [];
        $list = \is_array($decoded) ? $decoded : [];
        $matched = \false;
        foreach ($list as $i => $existing) {
            if (\is_array($existing) && isset($existing['paymentId']) && $existing['paymentId'] === $paymentId) {
                $list[$i] = $entry;
                $matched = \true;
                break;
            }
        }
        if (!$matched) {
            $list[] = $entry;
        }
        $order->update_meta_data(OrderMetaKeys::PAYMENTS, (string) \wp_json_encode(\array_values($list)));
    }
    /**
     * @param PaymentDetailsResponse|PaymentResponse $paymentResponse
     * @param array{captured: int, cancelled: int, pending_capture: int, pending_cancel: int} $totals
     * @return array<string, mixed>
     */
    private function buildPaymentEntry($paymentResponse, ?int $productId, ?string $methodName, ?string $fraudResult, array $totals) : array
    {
        $paymentOutput = $paymentResponse->getPaymentOutput();
        $statusOutput = $paymentResponse->getStatusOutput();
        $acquired = $paymentOutput ? $paymentOutput->getAcquiredAmount() : null;
        $cardOutput = $paymentOutput ? $paymentOutput->getCardPaymentMethodSpecificOutput() : null;
        $card = $cardOutput ? $cardOutput->getCard() : null;
        $methodOutput = $cardOutput;
        if (!$methodOutput && $paymentOutput) {
            $methodOutput = $paymentOutput->getMobilePaymentMethodSpecificOutput();
        }
        $threeds = $methodOutput ? $methodOutput->getThreeDSecureResults() : null;
        $sepaOutput = $paymentOutput ? $paymentOutput->getSepaDirectDebitPaymentMethodSpecificOutput() : null;
        $sepaMandateReference = '';
        if ($sepaOutput && $sepaOutput->getPaymentProduct771SpecificOutput()) {
            $sepaMandateReference = (string) $sepaOutput->getPaymentProduct771SpecificOutput()->getMandateReference();
        }
        return ['paymentId' => (string) $paymentResponse->getId(), 'productId' => $productId, 'methodName' => (string) ($methodName ?? ''), 'amountCents' => $acquired ? (int) $acquired->getAmount() : 0, 'currency' => $acquired ? (string) $acquired->getCurrencyCode() : '', 'statusCode' => $statusOutput ? (int) $statusOutput->getStatusCode() : null, 'status' => (string) $paymentResponse->getStatus(), 'card' => ['bin' => $card ? (string) $card->getBin() : '', 'number' => $card ? (string) $card->getCardNumber() : ''], 'fraudResult' => (string) ($fraudResult ?? ''), 'threeDS' => ['liability' => $threeds ? (string) $threeds->getLiability() : '', 'appliedExemption' => $threeds ? (string) $threeds->getAppliedExemption() : '', 'authenticationStatus' => $threeds ? $this->getThreeDSAuthenticationStatus($threeds->getAuthenticationStatus()) : ''], 'sepaMandateReference' => $sepaMandateReference, 'capturedAmountCents' => (int) ($totals['captured'] ?? 0), 'cancelledAmountCents' => (int) ($totals['cancelled'] ?? 0), 'pendingCaptureAmountCents' => (int) ($totals['pending_capture'] ?? 0), 'updatedAt' => \time()];
    }
    private function getPaymentMethodProductId(PaymentOutput $paymentOutput) : ?int
    {
        $paymentMethod = $paymentOutput->getCardPaymentMethodSpecificOutput() ?? $paymentOutput->getRedirectPaymentMethodSpecificOutput() ?? $paymentOutput->getMobilePaymentMethodSpecificOutput() ?? $paymentOutput->getSepaDirectDebitPaymentMethodSpecificOutput();
        return $paymentMethod !== null ? $paymentMethod->getPaymentProductId() : null;
    }
    private function getPaymentMethodName(WlopWcOrder $wlopWcOrder, ?int $paymentProductId, ?PaymentOutput $paymentOutput) : ?string
    {
        if ($paymentProductId === null) {
            return null;
        }
        $query = new GetPaymentProductParams();
        $query->setCountryCode($this->getCountryCode($wlopWcOrder));
        $query->setCurrencyCode($this->getCurrencyCode($wlopWcOrder));
        $query->setHide(['fields', 'accountsOnFile', 'translations']);
        $product = $this->apiClient->products()->getPaymentProduct($paymentProductId, $query);
        $mobileOutput = $paymentOutput ? $paymentOutput->getMobilePaymentMethodSpecificOutput() : null;
        $network = $mobileOutput ? $mobileOutput->getNetwork() : null;
        $mobileSubbrand = $network ? ' (' . $network . ')' : '';
        return $product !== null ? $product->getDisplayHints()->getLabel() . $mobileSubbrand : null;
    }
    private function getPaymentMethodFraudResult(PaymentOutput $paymentOutput) : ?string
    {
        $paymentMethod = $paymentOutput->getCardPaymentMethodSpecificOutput() ?? $paymentOutput->getRedirectPaymentMethodSpecificOutput() ?? $paymentOutput->getMobilePaymentMethodSpecificOutput() ?? $paymentOutput->getSepaDirectDebitPaymentMethodSpecificOutput();
        if ($paymentMethod === null) {
            return null;
        }
        $fraudResults = $paymentMethod->getFraudResults();
        if ($fraudResults === null) {
            return null;
        }
        return $fraudResults->getFraudServiceResult();
    }
    private function getCountryCode(WlopWcOrder $wlopWcOrder) : ?string
    {
        $country = $wlopWcOrder->order()->get_billing_country();
        if ($country) {
            return $country;
        }
        if (!\is_null(\WC()->customer)) {
            return \WC()->customer->get_billing_country();
        }
        return \WC()->countries->get_base_country();
    }
    private function getCurrencyCode(WlopWcOrder $wlopWcOrder) : ?string
    {
        return $wlopWcOrder->order()->get_currency() ?: \get_woocommerce_currency();
    }
    protected function updateStatusMeta(WlopWcOrder $wlopWcOrder, PaymentStatusOutput $statusOutput) : void
    {
        $statusCode = $statusOutput->getStatusCode();
        $wlopWcOrder->order()->update_meta_data(OrderMetaKeys::TRANSACTION_STATUS_CODE, (string) $statusCode);
    }
    /**
     * @param PaymentDetailsResponse|PaymentResponse $paymentResponse
     *
     * @throws Exception When the payment details needed for the settlement check cannot be retrieved.
     */
    protected function adjustWcStatus(WlopWcOrder $wlopWcOrder, $paymentResponse) : void
    {
        $paymentOutput = $paymentResponse->getPaymentOutput();
        $currentStatus = $wlopWcOrder->order()->get_status();
        // update only between early statuses,
        // do not update after manually set (cancelled, completed, ...) or refunded
        if (!\in_array($currentStatus, ['pending', 'on-hold', 'processing', 'failed'], \true)) {
            return;
        }
        $newStatus = $this->determineWcStatus($wlopWcOrder);
        if ($newStatus === null || $currentStatus === $newStatus) {
            return;
        }
        if ($newStatus === 'processing') {
            $this->moveToProcessingIfSettled($wlopWcOrder, $paymentResponse);
            return;
        }
        $wlopWcOrder->order()->set_status($newStatus);
        $this->addStatusChangeNote($wlopWcOrder);
        $this->announceStatusChange($wlopWcOrder, $paymentOutput);
    }
    /**
     * WooCommerce treats processing as paid: stock, e-mails and fulfilment react to
     * it. So the order only gets there once the payment covers the order as it is
     * now - this runs under the order lock, after the order was re-read - and every
     * path that syncs the order with Worldline goes through here.
     *
     * @param PaymentDetailsResponse|PaymentResponse $paymentResponse
     *
     * @throws Exception
     */
    private function moveToProcessingIfSettled(WlopWcOrder $wlopWcOrder, $paymentResponse) : void
    {
        $order = $wlopWcOrder->order();
        $paymentOutput = $paymentResponse->getPaymentOutput();
        $settlement = $this->settlementValidator->validate($order, $this->settlementDetails($paymentResponse));
        if (!$settlement->isSettled()) {
            $this->holdForSettlementReview($wlopWcOrder, $settlement, $paymentOutput);
            return;
        }
        if ($order->get_meta(OrderMetaKeys::SETTLEMENT_SHORTFALL) !== '') {
            $order->delete_meta_data(OrderMetaKeys::SETTLEMENT_SHORTFALL);
        }
        $order->set_status('processing');
        $this->announceStatusChange($wlopWcOrder, $paymentOutput);
    }
    /**
     * The captured amount is only in the operations of the payment details. The
     * payment of a hosted checkout, as the return page gets it, has none, so the
     * details are retrieved for it; when that fails the order is left as it is.
     *
     * @param PaymentDetailsResponse|PaymentResponse $paymentResponse
     *
     * @throws Exception
     */
    private function settlementDetails($paymentResponse) : PaymentDetailsResponse
    {
        if ($paymentResponse instanceof PaymentDetailsResponse) {
            return $paymentResponse;
        }
        return $this->apiClient->payments()->getPaymentDetails($this->basePaymentId((string) $paymentResponse->getId()));
    }
    /**
     * On-hold rather than pending: a pending order still needs payment, so the
     * shopper could pay it a second time on the pay-for-order page.
     */
    private function holdForSettlementReview(WlopWcOrder $wlopWcOrder, PaymentSettlement $settlement, ?PaymentOutput $paymentOutput) : void
    {
        $order = $wlopWcOrder->order();
        $alreadyHeld = $order->get_status() === 'on-hold';
        if ($alreadyHeld && $order->get_meta(OrderMetaKeys::SETTLEMENT_SHORTFALL) === 'yes') {
            return;
        }
        $order->update_meta_data(OrderMetaKeys::SETTLEMENT_SHORTFALL, 'yes');
        $wlopWcOrder->addWorldlineOrderNote($this->settlementShortfallNote($settlement));
        \do_action('wlop.payment_settlement_failed', ['wcOrderId' => $order->get_id(), 'outcome' => $settlement->outcome(), 'paymentCents' => $settlement->paymentCents(), 'orderCents' => $settlement->orderCents(), 'paymentCurrency' => $settlement->paymentCurrency(), 'orderCurrency' => $settlement->orderCurrency()]);
        if ($alreadyHeld) {
            return;
        }
        $order->set_status('on-hold');
        $this->announceStatusChange($wlopWcOrder, $paymentOutput);
    }
    private function settlementShortfallNote(PaymentSettlement $settlement) : string
    {
        if ($settlement->outcome() === PaymentSettlement::CURRENCY_MISMATCH) {
            return (string) \sprintf(
                /* translators: 1: payment currency code, 2: order currency code */
                \__('The payment is in %1$s, but the order is in %2$s, so the order was not marked as paid. Review the payment before fulfilling the order.', 'worldline-for-woocommerce'),
                $settlement->paymentCurrency(),
                $settlement->orderCurrency()
            );
        }
        return (string) \sprintf(
            /* translators: 1: paid amount, 2: order total */
            \__('The payment of %1$s does not cover the order total of %2$s, so the order was not marked as paid. Review the payment before fulfilling the order.', 'worldline-for-woocommerce'),
            $this->formatCents($settlement->paymentCents(), $settlement->paymentCurrency()),
            $this->formatCents($settlement->orderCents(), $settlement->orderCurrency())
        );
    }
    private function formatCents(int $cents, string $currency) : string
    {
        return (string) \wc_price($this->moneyAmountConverter->centValueToDecimalValue($cents, $currency), ['currency' => $currency]);
    }
    private function announceStatusChange(WlopWcOrder $wlopWcOrder, ?PaymentOutput $paymentOutput) : void
    {
        \do_action('wlop.wc_order_status_updated', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'wcOrder' => $wlopWcOrder->order(), 'status' => $wlopWcOrder->order()->get_status(), 'statusCode' => $wlopWcOrder->statusCode(), 'paymentOutput' => $paymentOutput]);
    }
    // phpcs:disable Generic.Metrics.CyclomaticComplexity.TooHigh
    protected function determineWcStatus(WlopWcOrder $wlopWcOrder) : ?string
    {
        $statusCode = $wlopWcOrder->statusCode();
        if ($statusCode < 0) {
            return null;
        }
        switch ($statusCode) {
            case 4:
            case 46:
            case 51:
                return 'pending';
            // authorized
            case 5:
            case 56:
            case 91:
            case 92:
            case 99:
            case 52:
                return 'on-hold';
            // captured
            case 9:
                return 'processing';
            // authorization cancelled / voided
            case 6:
            case 62:
            case 75:
            case 96:
                return 'cancelled';
            case 1:
            case 2:
            case 57:
            case 59:
            case 73:
            case 83:
            case 93:
                return 'failed';
            // 55 (pending completion) is a normal waiting state for a split payment; the order
            // status is decided by the final payment, not by this one.
            case 55:
                return null;
            // no status update
            // refund status is automatically updated by WC
            case 61:
            case 7:
            case 71:
            case 8:
            case 81:
            case 85:
                return null;
        }
        \do_action('wlop.unexpected_status_code', ['wcOrderId' => $wlopWcOrder->order()->get_id(), 'statusCode' => $statusCode]);
        return null;
    }
    protected function addStatusChangeNote(WlopWcOrder $wlopWcOrder) : void
    {
        switch ($wlopWcOrder->order()->get_status()) {
            case 'on-hold':
                $wlopWcOrder->addWorldlineOrderNote(\__('Payment authorization accepted, funds can be captured.', 'worldline-for-woocommerce'));
                break;
            case 'cancelled':
                $wlopWcOrder->addWorldlineOrderNote(\__('Payment authorization cancelled at Worldline.', 'worldline-for-woocommerce'));
                break;
            case 'failed':
                $wlopWcOrder->addWorldlineOrderNote(\__('Payment was not completed at Worldline. The order stays payable, so the customer can try again.', 'worldline-for-woocommerce'));
                break;
        }
    }
    protected function addSurchargeIfPossible(WlopWcOrder $wlopWcOrder, PaymentOutput $paymentOutput) : void
    {
        if ($this->creditCardSurchargeExists($wlopWcOrder)) {
            return;
        }
        $surchargeSpecificOutput = $paymentOutput->getSurchargeSpecificOutput();
        if (!$surchargeSpecificOutput) {
            return;
        }
        $surchargeAmountOfMoney = $surchargeSpecificOutput->getSurchargeAmount();
        $centSurcharge = $surchargeAmountOfMoney->getAmount();
        $centSurchargeCurrency = $surchargeAmountOfMoney->getCurrencyCode();
        if ($centSurcharge <= 0) {
            return;
        }
        $decimalSurcharge = $this->moneyAmountConverter->centValueToDecimalValue($centSurcharge, $centSurchargeCurrency);
        if ($decimalSurcharge <= 0) {
            return;
        }
        $fee = $this->feeFactory->create(\__('Surcharge', 'worldline-for-woocommerce'), $decimalSurcharge);
        $order = $wlopWcOrder->order();
        $order->add_item($fee);
        $order->calculate_totals();
    }
    protected function creditCardSurchargeExists(WlopWcOrder $wlopWcOrder) : bool
    {
        $order = $wlopWcOrder->order();
        $orderItems = $order->get_items('fee');
        foreach ($orderItems as $item) {
            $isWlopCreditCardSurcharge = $item->get_meta(FeeFactory::CREDIT_CARD_SURCHARGE_META_KEY);
            if ($isWlopCreditCardSurcharge === '1') {
                return \true;
            }
        }
        return \false;
    }
    private function calculateCapturedAndCancelledAmounts($paymentDetailsResponse) : array
    {
        $totals = ['captured' => 0, 'cancelled' => 0, 'pending_capture' => 0, 'pending_cancel' => 0];
        if (!\is_object($paymentDetailsResponse) || !\method_exists($paymentDetailsResponse, 'getId')) {
            return $totals;
        }
        $paymentId = (string) $paymentDetailsResponse->getId();
        if ($paymentId === '') {
            return $totals;
        }
        try {
            $capturesResponse = $this->apiClient->captures()->getCaptures($paymentId);
            foreach ((array) $capturesResponse->getCaptures() as $capture) {
                $status = \strtoupper((string) $capture->getStatus());
                $money = $capture->getCaptureOutput()->getAmountOfMoney();
                $amount = (int) $money->getAmount();
                if ($amount <= 0) {
                    continue;
                }
                if ($status === 'CAPTURE_REQUESTED') {
                    $totals['pending_capture'] += $amount;
                } elseif ($status === 'CAPTURED') {
                    $totals['captured'] += $amount;
                }
            }
        } catch (\Throwable $e) {
        }
        if (\method_exists($paymentDetailsResponse, 'getOperations')) {
            foreach ((array) $paymentDetailsResponse->getOperations() as $op) {
                $status = \strtoupper((string) $op->getStatus());
                $money = $op->getAmountOfMoney();
                if (!$money) {
                    continue;
                }
                $amount = (int) $money->getAmount();
                if ($amount <= 0) {
                    continue;
                }
                if ($status === 'CANCELLED') {
                    $totals['cancelled'] += $amount;
                } elseif ($status === 'CANCEL_REQUESTED') {
                    $totals['pending_cancel'] += $amount;
                }
            }
        }
        return $totals;
    }
}
