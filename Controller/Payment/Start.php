<?php
/**
 * Easy Payment Gateway — Start Payment Controller
 *
 * Redirects the customer to the Easy Payment checkout page
 * after creating a payment via the API.
 *
 * @package EasyPayment\Gateway\Controller\Payment
 */

declare(strict_types=1);

namespace EasyPayment\Gateway\Controller\Payment;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Checkout\Model\Session as CheckoutSession;
use EasyPayment\Gateway\Model\Client as EasyPaymentClient;
use Psr\Log\LoggerInterface;

class Start implements HttpGetActionInterface
{
    /**
     * @param RequestInterface   $request
     * @param RedirectFactory    $resultRedirectFactory
     * @param MessageManager     $messageManager
     * @param CheckoutSession    $checkoutSession
     * @param EasyPaymentClient  $apiClient
     * @param LoggerInterface    $logger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly MessageManager $messageManager,
        private readonly CheckoutSession $checkoutSession,
        private readonly EasyPaymentClient $apiClient,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Execute — create payment and redirect to payment page.
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();

        try {
            $order = $this->checkoutSession->getLastRealOrder();

            if (!$order || !$order->getId()) {
                $this->messageManager->addErrorMessage(__('Order not found.'));
                $resultRedirect->setPath('checkout/cart');
                return $resultRedirect;
            }

            $billingAddress = $order->getBillingAddress();

            $result = $this->apiClient->createPayment(
                (float) $order->getGrandTotal(),
                'card',
                $billingAddress ? $billingAddress->getName() : 'Guest',
                $order->getCustomerEmail() ?? '',
                $billingAddress ? $billingAddress->getTelephone() : '',
                $order->getIncrementId()
            );

            // Store trxId on the order payment
            $payment = $order->getPayment();
            if ($payment && !empty($result['trxId'])) {
                $payment->setTransactionId($result['trxId']);
                $payment->setLastTransId($result['trxId']);
                $payment->setAdditionalInformation('easy_payment_trx_id', $result['trxId']);
                $payment->save();
            }

            // Redirect to Easy Payment checkout page
            $paymentUrl = $result['paymentUrl'] ?? '';
            if (!empty($paymentUrl)) {
                $resultRedirect->setUrl($paymentUrl);
            } else {
                $this->messageManager->addErrorMessage(
                    __('Payment URL not received from Easy Payment.')
                );
                $resultRedirect->setPath('checkout/cart');
            }
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Start controller error: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('Unable to initiate payment. Please try again later.')
            );
            $resultRedirect->setPath('checkout/cart');
        }

        return $resultRedirect;
    }
}
