<?php

namespace Colibrix\Gateway\Controller\Payment;

use Colibrix\Gateway\Helper\Data;
use Colibrix\Gateway\Model\OrderStateManager;
use Colibrix\Gateway\Model\Repository;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

class Webhook extends Action implements CsrfAwareActionInterface
{
    private RawFactory $rawFactory;
    private Data $helper;
    private Repository $repository;
    private OrderStateManager $orderStateManager;

    public function __construct(
        Context $context,
        RawFactory $rawFactory,
        Data $helper,
        Repository $repository,
        OrderStateManager $orderStateManager
    ) {
        parent::__construct($context);
        $this->rawFactory = $rawFactory;
        $this->helper = $helper;
        $this->repository = $repository;
        $this->orderStateManager = $orderStateManager;
    }

    public function execute(): Raw
    {
        $rawBody = (string) $this->getRequest()->getContent();
        $signature = trim((string) $this->getRequest()->getHeader('X-Signature'));

        if ($rawBody === '') {
            return $this->respond(400);
        }

        if ($signature === '') {
            $this->helper->log('error', 'Webhook signature verification failed (missing header).');

            return $this->respond(403);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return $this->respond(400);
        }

        $normalized = $this->helper->normalizeWebhookPayload($payload);
        $order = $this->orderStateManager->findOrderForWebhook($normalized);
        $payment = $order ? $order->getPayment() : null;
        $method = $payment ? $this->helper->getMethodByPaymentCode((string) $payment->getMethod()) : '';
        if ($order === null || $method === '') {
            $this->helper->log('debug', 'Webhook order not found.', [
                'tracking_id' => (string) ($normalized['tracking_id'] ?? ''),
                'uid' => (string) ($normalized['uid'] ?? ''),
            ]);

            return $this->respond(200, 'ok');
        }

        $storeId = (int) $order->getStoreId();
        $signatureKey = $this->helper->getMethodCredentials($method, $storeId)['signature_key'];
        if ($signatureKey === '' || !$this->helper->secureCompare(hash('sha256', $rawBody . $signatureKey), $signature)) {
            $this->helper->log('error', 'Webhook signature verification failed.', [
                'order_id' => (int) $order->getEntityId(),
                'method' => $method,
            ], $storeId);

            return $this->respond(403);
        }

        $eventId = (string) ($normalized['event_id'] ?? '');
        if ($eventId !== '' && $this->repository->isWebhookEventIdProcessed($eventId)) {
            $this->helper->log('debug', 'Webhook event_id already processed.', ['event_id' => $eventId]);

            return $this->respond(200, 'ok');
        }

        $bodyDigest = hash('sha256', $rawBody);
        if (!$this->repository->registerWebhookEvent([
            'event_id' => $eventId,
            'body_digest' => $bodyDigest,
            'tracking_id' => (string) ($normalized['tracking_id'] ?? ''),
            'payment_uid' => (string) ($normalized['uid'] ?? ''),
            'status' => (string) ($normalized['status'] ?? ''),
            'occurred_at' => (string) ($normalized['occurred_at'] ?? ''),
        ])) {
            $this->helper->log('debug', 'Rejected replayed webhook body.', ['body_digest' => $bodyDigest]);

            return $this->respond(200, 'ok');
        }

        $existing = $this->repository->getPaymentAttemptByOrderId((int) $order->getEntityId());
        $effectiveStatus = $this->orderStateManager->applyPaymentStatus($order, [
            'status' => (string) ($normalized['status'] ?? ''),
            'uid' => (string) ($normalized['uid'] ?? ''),
        ]);

        $sanitized = $this->helper->sanitizeWebhookPayloadForStorage($payload);
        $this->repository->savePaymentAttempt([
            'order_id' => (int) $order->getEntityId(),
            'quote_id' => (int) $order->getQuoteId(),
            'payment_method' => (string) ($existing['payment_method'] ?? ''),
            'tracking_id' => (string) ($normalized['tracking_id'] ?: ($existing['tracking_id'] ?? '')),
            'payment_uid' => (string) ($normalized['uid'] ?: ($existing['payment_uid'] ?? '')),
            'status' => $effectiveStatus !== '' ? $effectiveStatus : (string) ($existing['status'] ?? ''),
            'redirect_url' => (string) ($existing['redirect_url'] ?? ''),
            'redirect_url_host' => (string) ($existing['redirect_url_host'] ?? ''),
            'init_idempotency_key' => (string) ($existing['init_idempotency_key'] ?? ''),
            'payload_json' => (string) ($existing['payload_json'] ?? ''),
            'response_json' => $this->helper->encodeStorageJson($sanitized),
        ]);

        $this->repository->markWebhookEventProcessed($bodyDigest, 'processed', (int) $order->getEntityId());

        return $this->respond(200, 'ok');
    }

    private function respond(int $statusCode, string $body = ''): Raw
    {
        /** @var Raw $result */
        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($statusCode);
        $result->setContents($body);

        return $result;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
