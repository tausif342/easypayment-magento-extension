<?php
/**
 * Easy Payment Gateway — Webhook Controller
 *
 * Receives async webhook notifications from Easy Payment and
 * updates the corresponding Magento order status.
 *
 * @package EasyPayment\Gateway\Controller\Payment
 */

declare(strict_types=1);

namespace EasyPayment\Gateway\Controller\Payment;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\Order;
use EasyPayment\Gateway\Model\Client as EasyPaymentClient;
use Psr\Log\LoggerInterface;

class Webhook implements HttpPostActionInterface
{
    /**
     * @param RequestInterface        $request
     * @param JsonFactory             $resultJsonFactory
     * @param OrderCollectionFactory  $orderCollectionFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param EasyPaymentClient       $apiClient
     * @param LoggerInterface         $logger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $resultJsonFactory,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EasyPaymentClient $apiClient,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Execute — process incoming webhook from Easy Payment.
     *
     * Expected JSON body:
     * {
     *   "event": "payment.completed" | "payment.failed" | "payment.refunded",
     *   "trxId": "EP-abc123",
     *   "status": "completed" | "failed" | "refunded",
     *   "amount": 5000.00,
     *   "reference": "magento-order-000001"
     * }
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute(): Json
    {
        $resultJson = $this->resultJsonFactory->create();

        try {
            $payload = json_decode(
                $this->request->getContent(),
                true
            );

            if (!$payload) {
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Invalid payload',
                ])->setHttpResponseCode(400);
            }

            $trxId    = $payload['trxId'] ?? '';
            $status   = $payload['status'] ?? '';
            $event    = $payload['event'] ?? '';
            $reference = $payload['reference'] ?? '';

            if (empty($trxId)) {
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Missing trxId',
                ])->setHttpResponseCode(400);
            }

            // Re-verify with the API to ensure authenticity
            $verification = $this->apiClient->verifyPayment($trxId);
            $verifiedStatus = $verification['status'] ?? '';

            $this->logger->info(
                sprintf(
                    '[EasyPayment] Webhook received — event: %s, trxId: %s, status: %s, verified: %s',
                    $event,
                    $trxId,
                    $status,
                    $verifiedStatus
                )
            );

            // Find the order by reference or transaction ID
            $order = $this->findOrderByTrxId($trxId, $reference);

            if (!$order) {
                $this->logger->warning(
                    "[EasyPayment] Webhook: order not found for trxId={$trxId}"
                );
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Order not found',
                ])->setHttpResponseCode(404);
            }

            // Update order based on verified status
            switch ($verifiedStatus) {
                case 'completed':
                    if ($order->getState() !== Order::STATE_PROCESSING) {
                        $order->setState(Order::STATE_PROCESSING);
                        $order->setStatus(Order::STATE_PROCESSING);
                        $order->addCommentToStatusHistory(
                            __('Payment confirmed via webhook. trxId: %1', $trxId)
                        );
                    }
                    break;

                case 'failed':
                    if ($order->getState() !== Order::STATE_CANCELED) {
                        $order->setState(Order::STATE_CANCELED);
                        $order->setStatus(Order::STATE_CANCELED);
                        $order->addCommentToStatusHistory(
                            __('Payment failed via webhook. trxId: %1', $trxId)
                        );
                    }
                    break;

                case 'refunded':
                    if ($order->getState() !== Order::STATE_CLOSED) {
                        $order->setState(Order::STATE_CLOSED);
                        $order->setStatus(Order::STATE_CLOSED);
                        $order->addCommentToStatusHistory(
                            __('Payment refunded via webhook. trxId: %1', $trxId)
                        );
                    }
                    break;

                case 'pending':
                default:
                    $order->addCommentToStatusHistory(
                        __('Webhook received — status: %1. trxId: %2', $verifiedStatus, $trxId)
                    );
                    break;
            }

            $this->orderRepository->save($order);

            return $resultJson->setData([
                'success' => true,
                'message' => 'Webhook processed',
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('[EasyPayment] Webhook error: ' . $e->getMessage());
            return $resultJson->setData([
                'success' => false,
                'message' => 'Internal server error',
            ])->setHttpResponseCode(500);
        }
    }

    /**
     * Find a Magento order by transaction ID or order reference.
     *
     * @param string $trxId
     * @param string $reference
     * @return \Magento\Sales\Model\Order|null
     */
    private function findOrderByTrxId(string $trxId, string $reference = ''): ?Order
    {
        // First try to find by order increment ID (reference)
        if (!empty($reference)) {
            $collection = $this->orderCollectionFactory->create()
                ->addFieldToFilter('increment_id', $reference)
                ->setPageSize(1);

            $order = $collection->getFirstItem();
            if ($order && $order->getId()) {
                return $order;
            }
        }

        // Fallback: search by transaction ID in payment additional info
        $collection = $this->orderCollectionFactory->create()
            ->addFieldToFilter(
                'easy_payment_trx_id',
                ['eq' => $trxId]
            )
            ->setPageSize(1);

        $order = $collection->getFirstItem();
        if ($order && $order->getId()) {
            return $order;
        }

        return null;
    }
}
