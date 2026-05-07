<?php

namespace Colibrix\Gateway\Model;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\InvoiceService;

class OrderStateManager
{
    private Data $helper;
    private Repository $repository;
    private OrderRepositoryInterface $orderRepository;
    private InvoiceService $invoiceService;
    private Transaction $transaction;

    public function __construct(
        Data $helper,
        Repository $repository,
        OrderRepositoryInterface $orderRepository,
        InvoiceService $invoiceService,
        Transaction $transaction
    ) {
        $this->helper = $helper;
        $this->repository = $repository;
        $this->orderRepository = $orderRepository;
        $this->invoiceService = $invoiceService;
        $this->transaction = $transaction;
    }

    public function buildReturnErrorMessage(string $result): string
    {
        if ($result === 'cancel') {
            return (string) __('Payment was canceled. You can try again from the checkout.');
        }

        if ($result === 'failed') {
            return (string) __('Payment failed. Please try another payment attempt.');
        }

        return (string) __('Unable to confirm the payment return.');
    }

    public function findOrderForWebhook(array $normalized): ?OrderInterface
    {
        if (!empty($normalized['tracking_id'])) {
            $incrementId = $this->helper->extractOrderIncrementIdFromTrackingId((string) $normalized['tracking_id']);
            if ($incrementId !== '') {
                $order = $this->loadOrderByIncrementId($incrementId);
                if ($order !== null) {
                    return $order;
                }
            }

            $attempt = $this->repository->getPaymentAttemptByTrackingId((string) $normalized['tracking_id']);
            if (!empty($attempt['order_id'])) {
                return $this->orderRepository->get((int) $attempt['order_id']);
            }
        }

        if (!empty($normalized['uid'])) {
            $attempt = $this->repository->getPaymentAttemptByUid((string) $normalized['uid']);
            if (!empty($attempt['order_id'])) {
                return $this->orderRepository->get((int) $attempt['order_id']);
            }
        }

        return null;
    }

    public function applyPaymentStatus(OrderInterface $order, array $data): string
    {
        $connection = $this->repository->getConnection();
        $connection->beginTransaction();
        try {
            $connection->fetchOne(
                $connection->select()
                    ->from($this->repository->getTable('sales_order'), ['entity_id'])
                    ->where('entity_id = ?', (int) $order->getEntityId())
                    ->forUpdate(true)
            );
            $order = $this->orderRepository->get((int) $order->getEntityId());

            $result = $this->applyPaymentStatusLocked($order, $data);
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    private function applyPaymentStatusLocked(OrderInterface $order, array $data): string
    {
        $existing = $this->repository->getPaymentAttemptByOrderId((int) $order->getEntityId());
        $currentStatus = !empty($existing['status']) ? $this->helper->normalizePaymentStatus((string) $existing['status']) : '';
        $incomingStatus = $this->helper->normalizePaymentStatus((string) ($data['status'] ?? ''));
        $effectiveStatus = $this->resolvePaymentStatusTransition($currentStatus, $incomingStatus);

        if ($effectiveStatus === '') {
            return $currentStatus;
        }

        if (!empty($data['uid'])) {
            $order->getPayment()->setLastTransId((string) $data['uid']);
            $order->getPayment()->setTransactionId((string) $data['uid']);
            $order->getPayment()->setAdditionalInformation('colibrix_payment_uid', (string) $data['uid']);
        }

        if (in_array($effectiveStatus, ['success', 'settlement in progress'], true)) {
            $this->markOrderAsPaid($order, (string) ($data['uid'] ?? ''));

            return $effectiveStatus;
        }

        if ($effectiveStatus === 'failed') {
            $this->markOrderAsFailed($order);

            return $effectiveStatus;
        }

        if (in_array($effectiveStatus, ['pending', 'new'], true)) {
            $this->markOrderAsPending($order);

            return $effectiveStatus;
        }

        if (in_array($effectiveStatus, ['refunded_partial', 'refunded_full'], true)) {
            $order->addCommentToStatusHistory(
                __('Gateway refund event received with status "%1".', $effectiveStatus)
            );
            $this->orderRepository->save($order);
        }

        return $effectiveStatus;
    }

    private function resolvePaymentStatusTransition(string $currentStatus, string $incomingStatus): string
    {
        if ($incomingStatus === '') {
            return '';
        }

        $ranks = [
            'new' => 10,
            'pending' => 20,
            'failed' => 30,
            'settlement in progress' => 40,
            'success' => 50,
            'refunded_partial' => 60,
            'refunded_full' => 70,
        ];

        $currentRank = $ranks[$currentStatus] ?? 0;
        $incomingRank = $ranks[$incomingStatus] ?? 0;

        if ($incomingRank === 0) {
            $this->helper->log('debug', 'Ignored unknown gateway status.', [
                'current_status' => $currentStatus,
                'incoming_status' => $incomingStatus,
            ]);

            return '';
        }

        if ($incomingRank < $currentRank) {
            $this->helper->log('debug', 'Ignored non-monotonic status transition.', [
                'current_status' => $currentStatus,
                'incoming_status' => $incomingStatus,
            ]);

            return '';
        }

        return $incomingStatus;
    }

    private function markOrderAsPending(OrderInterface $order): void
    {
        if ($this->isOrderPaid($order)) {
            return;
        }

        $this->setOrderState($order, Order::STATE_PENDING_PAYMENT);
        $order->addCommentToStatusHistory(__('Awaiting Colibrix Gateway confirmation.'));
        $this->orderRepository->save($order);
    }

    private function markOrderAsFailed(OrderInterface $order): void
    {
        if ($this->isOrderPaid($order)) {
            return;
        }

        $this->setOrderState($order, Order::STATE_CANCELED);
        $order->addCommentToStatusHistory(__('Colibrix Gateway reported failed payment.'));
        $this->orderRepository->save($order);
    }

    private function markOrderAsPaid(OrderInterface $order, string $transactionId): void
    {
        if ($transactionId !== '') {
            $order->getPayment()->setLastTransId($transactionId);
            $order->getPayment()->setTransactionId($transactionId);
            $order->getPayment()->setAdditionalInformation('colibrix_payment_uid', $transactionId);
        }

        if ($this->isOrderPaid($order)) {
            $order->addCommentToStatusHistory(__('Duplicate paid notification ignored.'));
            $this->orderRepository->save($order);

            return;
        }

        if ($order->canInvoice()) {
            $invoice = $this->invoiceService->prepareInvoice($order);
            $invoice->setRequestedCaptureCase(Invoice::NOT_CAPTURE);
            $invoice->register();
            $invoice->pay();
            if ($transactionId !== '') {
                $invoice->setTransactionId($transactionId);
            }

            $this->setOrderState($order, Order::STATE_PROCESSING);
            $order->addCommentToStatusHistory(__('Payment confirmed by Colibrix Gateway.'));

            $this->transaction->addObject($invoice)->addObject($order)->save();

            return;
        }

        $this->setOrderState($order, Order::STATE_PROCESSING);
        $order->addCommentToStatusHistory(__('Payment confirmed by Colibrix Gateway.'));
        $this->orderRepository->save($order);
    }

    private function setOrderState(OrderInterface $order, string $state): void
    {
        $order->setState($state);
        $status = $order instanceof Order
            ? (string) $order->getConfig()->getStateDefaultStatus($state)
            : $state;
        $order->setStatus($status !== '' ? $status : $state);
    }

    private function isOrderPaid(OrderInterface $order): bool
    {
        if ((float) $order->getTotalPaid() > 0.0001) {
            return true;
        }

        return in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true);
    }

    private function loadOrderByIncrementId(string $incrementId): ?OrderInterface
    {
        $connection = $this->repository->getConnection();
        $select = $connection->select()
            ->from($this->repository->getTable('sales_order'), ['entity_id'])
            ->where('increment_id = ?', $incrementId)
            ->limit(1);
        $orderId = (int) $connection->fetchOne($select);

        return $orderId > 0 ? $this->orderRepository->get($orderId) : null;
    }
}
