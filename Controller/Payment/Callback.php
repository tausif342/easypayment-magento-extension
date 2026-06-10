<?php
/**
 * Easy Payment Gateway — Callback Controller
 *
 * Handles the redirect back from the Easy Payment checkout after
 * the customer completes (or cancels) payment. Verifies the
 * transaction and updates the Magento order accordingly.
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
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use EasyPayment\Gateway\Model\Client as EasyPaymentClient;
use Psr\Log\LoggerInterface;

class Callback implements HttpGetActionInterface
{
    /**
     * @param RequestInterface        $request
     * @param RedirectFactory         $resultRedirectFactory
     * @param MessageManager          $messageManager
     * @param CheckoutSession         $checkoutSession
     * @param OrderRepositoryInterface $orderRepository
     * @param EasyPaymentClient       $apiClient
     * @param LoggerInterface         $logger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly MessageManager $messageManager,
        private readonly CheckoutSession $checkoutSession,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EasyPaymentClient $apiClient,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Execute — verify payment and update order status.
     *
     * Expected query param: trxId (transaction ID from Easy Payment)
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $trxId = (string) $this->request->getParam('trxId', '');

        if (empty($trxId)) {
            $this->messageManager->addErrorMessage(__('Missing transaction reference.'));
            $resultRedirect->setPath('checkout/cart');
            return $resultRedirect;
        }

        try {
            // Verify with Easy Payment API
            $verification = $this->apiClient->verifyPayment($trxId);

            $order = $this->checkoutSession->getLastRealOrder();

            if (!$order || !$order->getId()) {
                $this->messageManager->addErrorMessage(__('Order not found.'));
                $resultRedirect->setPath('checkout/cart');
                return $resultRedirect;
            }

            $status = $verification['status'] ?? 'failed';

            switch ($status) {
                case 'completed':
                    $order->setState(Order::STATE_PROCESSING);
                    $order->setStatus(Order::STATE_PROCESSING);
                    $order->addCommentToStatusHistory(
                        __('Payment confirmed via Easy Payment. trxId: %1', $trxId)
                    );
                    $this->messageManager->addSuccessMessage(
                        __('Your payment was successful!')
                    );
                    $resultRedirect->setPath('checkout/onepage/success');
                    break;

                case 'pending':
                    $order->setState(Order::STATE_PENDING_PAYMENT);
                    $order->setStatus(Order::STATE_PENDING_PAYMENT);
                    $order->addCommentToStatusHistory(
                        __('Payment is pending. trxId: %1', $trxId)
                    );
                    $this->messageManager->addWarningMessage(
                        __('Your payment is still being processed.')
                    );
                    $resultRedirect->setPath('checkout/onepage/success');
                    break;

                case 'failed':
                default:
                    $order->setState(Order::STATE_CANCELED);
                    $order->setStatus(Order::STATE_CANCELED);
                    $order->addCommentToStatusHistory(
                        __('Payment failed or was declined. trxId: %1', $trxId)
                    );
                    // Restore cart so customer can retry
                    $this->checkoutSession->restoreQuote();
                    $this->messageManager->addErrorMessage(
                        __('Payment was not successful. Please try again.')
                    );
                    $resultRedirect->setPath('checkout/cart');
                    break;
            }

            $this->orderRepository->save($order);
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Callback error: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('Unable to verify payment. Please contact support.')
            );
            $resultRedirect->setPath('checkout/cart');
        }

        return $resultRedirect;
    }
}
