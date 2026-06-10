<?php
/**
 * Easy Payment Gateway — Payment Method Model
 *
 * Implements \Magento\Payment\Model\MethodInterface to integrate
 * Easy Payment as a native Magento 2 payment method.
 *
 * @package EasyPayment\Gateway\Model
 */

declare(strict_types=1);

namespace EasyPayment\Gateway\Model;

use Magento\Payment\Model\MethodInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class Gateway implements MethodInterface
{
    private const CODE = 'easy_payment';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Client               $apiClient
     * @param LoggerInterface      $logger
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Client $apiClient,
        private readonly LoggerInterface $logger
    ) {
    }

    /* ------------------------------------------------------------------
     *  MethodInterface — core identity
     * ------------------------------------------------------------------ */

    public function getCode(): string
    {
        return self::CODE;
    }

    public function getTitle(): string
    {
        return (string) $this->scopeConfig->getValue(
            'payment/easy_payment/title',
            ScopeInterface::SCOPE_STORE
        ) ?: 'Easy Payment Gateway';
    }

    /* ------------------------------------------------------------------
     *  MethodInterface — availability
     * ------------------------------------------------------------------ */

    public function isActive($storeId = null): bool
    {
        return (bool) $this->scopeConfig->getValue(
            'payment/easy_payment/active',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isAvailable(?InfoInterface $quote = null): bool
    {
        if (!$this->isActive()) {
            return false;
        }

        $apiKey    = $this->scopeConfig->getValue('payment/easy_payment/api_key', ScopeInterface::SCOPE_STORE);
        $merchant  = $this->scopeConfig->getValue('payment/easy_payment/merchant_id', ScopeInterface::SCOPE_STORE);

        return !empty($apiKey) && !empty($merchant);
    }

    /* ------------------------------------------------------------------
     *  MethodInterface — capability flags
     * ------------------------------------------------------------------ */

    public function canAuthorize(): bool
    {
        return true;
    }

    public function canCapture(): bool
    {
        return true;
    }

    public function canRefund(): bool
    {
        return true;
    }

    public function canVoid(): bool
    {
        return true;
    }

    public function canUseCheckout(): bool
    {
        return true;
    }

    public function canUseInternal(): bool
    {
        return true;
    }

    public function canEdit(): bool
    {
        return false;
    }

    public function canReviewPayment(): bool
    {
        return true;
    }

    public function canUseForCurrency($currencyCode): bool
    {
        // Easy Payment supports multiple currencies — allow all by default
        return true;
    }

    public function isGateway(): bool
    {
        return true;
    }

    public function isInitializeNeeded(): bool
    {
        return true;
    }

    public function isOffline(): bool
    {
        return false;
    }

    /* ------------------------------------------------------------------
     *  MethodInterface — order flow
     * ------------------------------------------------------------------ */

    /**
     * Authorize (reserve) the payment amount.
     */
    public function authorize(InfoInterface $payment, $amount): Gateway
    {
        $order = $payment->getOrder();

        try {
            $result = $this->apiClient->createPayment(
                (float) $amount,
                'card',
                $order->getCustomerName() ?? $order->getBillingAddress()?->getName() ?? 'Guest',
                $order->getCustomerEmail() ?? '',
                $order->getBillingAddress()?->getTelephone() ?? '',
                $order->getIncrementId() ?? ''
            );

            if (!empty($result['trxId'])) {
                $payment->setTransactionId($result['trxId']);
                $payment->setIsTransactionClosed(false);
                $payment->setTransactionAdditionalInfo(
                    'payment_url',
                    $result['paymentUrl'] ?? ''
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Authorize failed: ' . $e->getMessage());
            throw new \Magento\Framework\Exception\LocalizedException(
                __('Easy Payment authorization failed. Please try again.')
            );
        }

        return $this;
    }

    /**
     * Capture a previously authorized payment.
     */
    public function capture(InfoInterface $payment, $amount): Gateway
    {
        $trxId = $payment->getTransactionId();

        if (!$trxId) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __('No Easy Payment transaction ID found for this order.')
            );
        }

        try {
            $result = $this->apiClient->verifyPayment($trxId);

            if (($result['status'] ?? '') === 'completed') {
                $payment->setIsTransactionClosed(true);
            } else {
                throw new \Magento\Framework\Exception\LocalizedException(
                    __('Payment has not been completed yet. Current status: %1', $result['status'] ?? 'unknown')
                );
            }
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Capture failed: ' . $e->getMessage());
            throw new \Magento\Framework\Exception\LocalizedException(
                __('Easy Payment capture failed. Please try again.')
            );
        }

        return $this;
    }

    /**
     * Refund a captured payment.
     */
    public function refund(InfoInterface $payment, $amount): Gateway
    {
        $trxId = $payment->getTransactionId();

        if (!$trxId) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __('No Easy Payment transaction ID found for this order.')
            );
        }

        try {
            $result = $this->apiClient->refundPayment($trxId);

            if (($result['refundStatus'] ?? '') === 'failed') {
                throw new \Magento\Framework\Exception\LocalizedException(
                    __('Refund was rejected by Easy Payment.')
                );
            }

            $payment->setIsTransactionClosed(true);
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Refund failed: ' . $e->getMessage());
            throw new \Magento\Framework\Exception\LocalizedException(
                __('Easy Payment refund failed. Please try again.')
            );
        }

        return $this;
    }

    /**
     * Void (cancel) an authorized payment.
     */
    public function void(InfoInterface $payment): Gateway
    {
        // Void delegates to refund for Easy Payment
        return $this->refund($payment, $payment->getAmountAuthorized());
    }

    /**
     * Cancel an order — delegates to void.
     */
    public function cancel(InfoInterface $payment): Gateway
    {
        return $this->void($payment);
    }

    /* ------------------------------------------------------------------
     *  MethodInterface — remaining interface methods
     * ------------------------------------------------------------------ */

    public function getConfigPaymentAction(): ?string
    {
        return (string) $this->scopeConfig->getValue(
            'payment/easy_payment/payment_action',
            ScopeInterface::SCOPE_STORE
        ) ?: self::ACTION_AUTHORIZE_CAPTURE;
    }

    public function getFormBlockType(): string
    {
        return \Magento\Payment\Block\Form::class;
    }

    public function getInfoBlockType(): string
    {
        return \Magento\Payment\Block\Info::class;
    }

    public function getOrderPlaceRedirectUrl(): string
    {
        return '';
    }

    public function getPaymentMethodFormHtml(): string
    {
        return '';
    }

    public function fetchTransactionInfo(InfoInterface $payment, $transactionId): array
    {
        try {
            $result = $this->apiClient->verifyPayment($transactionId);
            return [
                'status'     => $result['status'] ?? 'unknown',
                'amount'     => $result['amount'] ?? 0,
                'paidAt'     => $result['paidAt'] ?? '',
            ];
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Fetch transaction info failed: ' . $e->getMessage());
            return [];
        }
    }

    public function validate(): Gateway
    {
        return $this;
    }

    public function setInfoInstance(InfoInterface $info): MethodInterface
    {
        return $this;
    }

    public function getInfoInstance(): ?InfoInterface
    {
        return null;
    }

    public function canOrder(): bool
    {
        return true;
    }

    public function canFetchTransactionInfo(): bool
    {
        return true;
    }

    public function canCreateBillingAgreement(): bool
    {
        return false;
    }

    public function initialize($paymentAction, $stateObject): MethodInterface
    {
        $stateObject->setState(\Magento\Sales\Model\Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus(\Magento\Sales\Model\Order::STATE_PENDING_PAYMENT);
        $stateObject->setIsNotified(false);
        return $this;
    }

    public function denyPayment(InfoInterface $payment): bool
    {
        return false;
    }

    public function acceptPayment(InfoInterface $payment): bool
    {
        return true;
    }
}
