<?php

declare (strict_types=1);
namespace Worldline\Vendor\Worldline\WorldlineForWoocommerce\Webhooks;

use Exception;
use Worldline\Vendor\OnlinePayments\Sdk\Domain\WebhooksEvent;
use Worldline\Vendor\OnlinePayments\Sdk\Webhooks\InMemorySecretKeyStore;
use Worldline\Vendor\OnlinePayments\Sdk\Webhooks\SignatureValidationException;
use Worldline\Vendor\OnlinePayments\Sdk\Webhooks\WebhooksHelper;
class WebhookEventFactory
{
    private string $webhookId;
    private string $webhookSecretKey;
    public function __construct(string $webhookId, string $webhookSecretKey)
    {
        $this->webhookId = $webhookId;
        $this->webhookSecretKey = $webhookSecretKey;
    }
    /**
     * Verified the signature and return parsed webhook event object.
     *
     * @throws SignatureValidationException
     * @throws Exception
     */
    public function fromRequest(string $body, array $headers) : WebhooksEvent
    {
        /*
         * Without both credentials there is nothing to verify the request against:
         * an empty secret would make the HMAC computable by anyone (empty key), so
         * such requests are rejected before any signature check takes place.
         */
        if (\trim($this->webhookId) === '' || \trim($this->webhookSecretKey) === '') {
            throw new SignatureValidationException('Webhook ID or webhook secret key is not configured, the webhook request was rejected.');
        }
        /*
         * storeSecretKey() validates its input (unlike the constructor of
         * InMemorySecretKeyStore), so empty credentials can never end up in the store.
         */
        $secretKeyStore = new InMemorySecretKeyStore();
        $secretKeyStore->storeSecretKey($this->webhookId, $this->webhookSecretKey);
        $helper = new WebhooksHelper($secretKeyStore);
        $headersWithoutArrays = [];
        foreach ($headers as $key => $value) {
            $originalKey = \str_replace('_', '-', $key);
            \assert(\is_string($originalKey));
            $headersWithoutArrays[$originalKey] = \is_array($value) ? $value[0] : $value;
        }
        return $helper->unmarshal($body, $headersWithoutArrays);
    }
}
