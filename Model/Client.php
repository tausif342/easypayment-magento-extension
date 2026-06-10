<?php
/**
 * Easy Payment Gateway — API Client
 *
 * Handles all HTTP communication with the Easy Payment REST API.
 *
 * @package EasyPayment\Gateway\Model
 */

declare(strict_types=1);

namespace EasyPayment\Gateway\Model;

use Psr\Log\LoggerInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Client
{
    private const XML_PATH_ACTIVE      = 'payment/easy_payment/active';
    private const XML_PATH_MERCHANT_ID = 'payment/easy_payment/merchant_id';
    private const XML_PATH_API_KEY     = 'payment/easy_payment/api_key';
    private const XML_PATH_BASE_URL    = 'payment/easy_payment/base_url';
    private const XML_PATH_DEBUG       = 'payment/easy_payment/debug';

    private const DEFAULT_BASE_URL = 'https://api.easypayment.io';
    private const TIMEOUT          = 30;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Curl                 $curl
     * @param LoggerInterface      $logger
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Curl $curl,
        private readonly LoggerInterface $logger
    ) {
    }

    /* ------------------------------------------------------------------
     *  Configuration helpers
     * ------------------------------------------------------------------ */

    private function getMerchantId(?string $scopeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_MERCHANT_ID,
            ScopeInterface::SCOPE_STORE,
            $scopeId
        );
    }

    private function getApiKey(?string $scopeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_API_KEY,
            ScopeInterface::SCOPE_STORE,
            $scopeId
        );
    }

    private function getBaseUrl(?string $scopeId = null): string
    {
        return rtrim(
            (string) $this->scopeConfig->getValue(
                self::XML_PATH_BASE_URL,
                ScopeInterface::SCOPE_STORE,
                $scopeId
            ) ?: self::DEFAULT_BASE_URL,
            '/'
        );
    }

    private function isDebug(?string $scopeId = null): bool
    {
        return (bool) $this->scopeConfig->getValue(
            self::XML_PATH_DEBUG,
            ScopeInterface::SCOPE_STORE,
            $scopeId
        );
    }

    /* ------------------------------------------------------------------
     *  HTTP helpers
     * ------------------------------------------------------------------ */

    /**
     * Execute a POST request to the Easy Payment API.
     *
     * @param string $path   API path (e.g. /api/pay/create)
     * @param array  $body   Request body
     * @param string|null $scopeId
     * @return array Decoded response
     * @throws \RuntimeException On HTTP or API error
     */
    private function post(string $path, array $body, ?string $scopeId = null): array
    {
        $url = $this->getBaseUrl($scopeId) . $path;

        $this->curl->setOption(CURLOPT_TIMEOUT, self::TIMEOUT);
        $this->curl->addHeader('Content-Type', 'application/json');
        $this->curl->addHeader('Authorization', 'Bearer ' . $this->getApiKey($scopeId));
        $this->curl->addHeader('X-Merchant-Slug', $this->getMerchantId($scopeId));

        $payload = json_encode($body);

        if ($this->isDebug($scopeId)) {
            $this->logger->debug('[EasyPayment] POST ' . $url . ' | body: ' . $payload);
        }

        $this->curl->post($url, $body);

        $status  = (int) $this->curl->getStatus();
        $rawBody = $this->curl->getBody();
        $data    = json_decode($rawBody, true) ?? [];

        if ($this->isDebug($scopeId)) {
            $this->logger->debug('[EasyPayment] Response ' . $status . ': ' . $rawBody);
        }

        if ($status < 200 || $status >= 300) {
            $msg = $data['message'] ?? "HTTP $status";
            throw new \RuntimeException(
                "[EasyPayment] API error: $msg (HTTP $status)"
            );
        }

        return $data;
    }

    /**
     * Execute a GET request to the Easy Payment API.
     *
     * @param string $path   API path (e.g. /api/pay/verify/{trxId})
     * @param string|null $scopeId
     * @return array Decoded response
     * @throws \RuntimeException On HTTP or API error
     */
    private function get(string $path, ?string $scopeId = null): array
    {
        $url = $this->getBaseUrl($scopeId) . $path;

        $this->curl->setOption(CURLOPT_TIMEOUT, self::TIMEOUT);
        $this->curl->addHeader('Content-Type', 'application/json');
        $this->curl->addHeader('Authorization', 'Bearer ' . $this->getApiKey($scopeId));
        $this->curl->addHeader('X-Merchant-Slug', $this->getMerchantId($scopeId));

        if ($this->isDebug($scopeId)) {
            $this->logger->debug('[EasyPayment] GET ' . $url);
        }

        $this->curl->get($url);

        $status  = (int) $this->curl->getStatus();
        $rawBody = $this->curl->getBody();
        $data    = json_decode($rawBody, true) ?? [];

        if ($this->isDebug($scopeId)) {
            $this->logger->debug('[EasyPayment] Response ' . $status . ': ' . $rawBody);
        }

        if ($status < 200 || $status >= 300) {
            $msg = $data['message'] ?? "HTTP $status";
            throw new \RuntimeException(
                "[EasyPayment] API error: $msg (HTTP $status)"
            );
        }

        return $data;
    }

    /* ------------------------------------------------------------------
     *  Public API
     * ------------------------------------------------------------------ */

    /**
     * Create a new payment via Easy Payment Gateway.
     *
     * POST /api/pay/create
     *
     * @param float  $amount
     * @param string $method         card | bank_transfer | mobile_money | ussd
     * @param string $customerName
     * @param string $customerEmail
     * @param string $customerPhone
     * @param string $reference      Optional order reference
     * @param string|null $scopeId
     * @return array  API response containing trxId, paymentUrl, etc.
     * @throws \RuntimeException
     */
    public function createPayment(
        float $amount,
        string $method,
        string $customerName,
        string $customerEmail,
        string $customerPhone,
        string $reference = '',
        ?string $scopeId = null
    ): array {
        $body = [
            'slug'          => $this->getMerchantId($scopeId),
            'amount'        => $amount,
            'method'        => $method,
            'customerName'  => $customerName,
            'customerEmail' => $customerEmail,
            'customerPhone' => $customerPhone,
        ];

        if ($reference !== '') {
            $body['reference'] = $reference;
        }

        return $this->post('/api/pay/create', $body, $scopeId);
    }

    /**
     * Verify a payment by transaction ID.
     *
     * GET /api/pay/verify/{trxId}
     *
     * @param string $trxId  Transaction ID returned by createPayment
     * @param string|null $scopeId
     * @return array  API response with status, amount, etc.
     * @throws \RuntimeException
     */
    public function verifyPayment(string $trxId, ?string $scopeId = null): array
    {
        return $this->get(
            '/api/pay/verify/' . rawurlencode($trxId),
            $scopeId
        );
    }

    /**
     * Refund a payment by transaction ID.
     *
     * POST /api/pay/refund
     *
     * @param string $trxId  Transaction ID to refund
     * @param string|null $scopeId
     * @return array  API response with refund status
     * @throws \RuntimeException
     */
    public function refundPayment(string $trxId, ?string $scopeId = null): array
    {
        return $this->post('/api/pay/refund', [
            'trxId' => $trxId,
        ], $scopeId);
    }
}
