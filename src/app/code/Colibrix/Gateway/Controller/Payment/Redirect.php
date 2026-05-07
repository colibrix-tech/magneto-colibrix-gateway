<?php

namespace Colibrix\Gateway\Controller\Payment;

use Colibrix\Gateway\Helper\Data;
use Colibrix\Gateway\Model\Api\Client;
use Colibrix\Gateway\Model\OrderStateManager;
use Colibrix\Gateway\Model\PayloadFactory;
use Colibrix\Gateway\Model\Repository;
use Colibrix\Gateway\Model\TokenManager;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect as RedirectResult;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

class Redirect extends Action
{
    private OrderRepositoryInterface $orderRepository;
    private TokenManager $tokenManager;
    private Repository $repository;
    private PayloadFactory $payloadFactory;
    private Client $apiClient;
    private Data $helper;
    private UrlInterface $urlBuilder;

    public function __construct(
        Context $context,
        OrderRepositoryInterface $orderRepository,
        RedirectFactory $resultRedirectFactory,
        TokenManager $tokenManager,
        Repository $repository,
        PayloadFactory $payloadFactory,
        Client $apiClient,
        Data $helper,
        UrlInterface $urlBuilder
    ) {
        parent::__construct($context);
        $this->orderRepository = $orderRepository;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->tokenManager = $tokenManager;
        $this->repository = $repository;
        $this->payloadFactory = $payloadFactory;
        $this->apiClient = $apiClient;
        $this->helper = $helper;
        $this->urlBuilder = $urlBuilder;
    }

    public function execute(): RedirectResult
    {
        $method = (string) $this->getRequest()->getParam('method');
        $incrementId = (string) $this->getRequest()->getParam('order');
        $expires = (int) $this->getRequest()->getParam('expires');
        $nonce = (string) $this->getRequest()->getParam('nonce');
        $token = (string) $this->getRequest()->getParam('token');

        if (!$this->isAllowedMethod($method) || $incrementId === '') {
            return $this->redirectToCart((string) __('Unable to initialize payment.'));
        }

        $order = $this->loadOrderByIncrementId($incrementId);
        if ($order === null || !$this->helper->hasRequiredConfiguration((int) $order->getStoreId())) {
            return $this->redirectToCart((string) __('Unable to initialize payment.'));
        }

        if (!$this->tokenManager->isValidCheckoutRequest($order, $method, $expires, $token, $nonce)) {
            $this->helper->log('error', 'Checkout token verification failed.', [
                'order_id' => (int) $order->getEntityId(),
                'method' => $method,
            ]);

            return $this->redirectToPaymentError($order->getIncrementId(), $method, 'failed', (string) __('Unable to initialize payment.'));
        }

        $existing = $this->repository->getPaymentAttemptByOrderId((int) $order->getEntityId());
        $existingStatus = $this->helper->normalizePaymentStatus((string) ($existing['status'] ?? ''));
        $reusableStatuses = ['', 'new', 'pending'];
        if (
            !empty($existing['redirect_url'])
            && in_array($existingStatus, $reusableStatuses, true)
            && $this->helper->validateRedirectUrl((string) $existing['redirect_url'], (int) $order->getStoreId())
        ) {
            return $this->externalRedirect((string) $existing['redirect_url']);
        }

        $payload = $this->payloadFactory->buildPaymentPayload($order, $method);
        $apiResponse = $this->apiClient->post($method === 'card' ? '/payment_page' : '/apm/payment', $payload, (int) $order->getStoreId());

        if (empty($apiResponse['success'])) {
            $this->helper->log('error', 'Payment initialization failed.', [
                'order_id' => (int) $order->getEntityId(),
                'method' => $method,
                'message' => (string) ($apiResponse['message'] ?? 'Unknown error'),
            ]);

            return $this->redirectToPaymentError($order->getIncrementId(), $method, 'failed', (string) __('Unable to initialize payment.'));
        }

        $gatewayData = $this->payloadFactory->normalizeGatewayResponse((array) ($apiResponse['body'] ?? []), $method);
        if (empty($gatewayData['redirect_url']) || !$this->helper->validateRedirectUrl((string) $gatewayData['redirect_url'], (int) $order->getStoreId())) {
            $this->helper->log('error', 'Gateway response does not contain a valid redirect URL.', [
                'order_id' => (int) $order->getEntityId(),
                'method' => $method,
            ]);

            return $this->redirectToPaymentError($order->getIncrementId(), $method, 'failed', (string) __('Unable to continue to the payment page.'));
        }

        $sanitizedResponse = $this->helper->sanitizeGatewayResponseForStorage((array) ($apiResponse['body'] ?? []));
        $this->repository->savePaymentAttempt([
            'order_id' => (int) $order->getEntityId(),
            'quote_id' => (int) $order->getQuoteId(),
            'payment_method' => $method,
            'tracking_id' => $this->helper->buildTrackingId($order),
            'payment_uid' => (string) ($gatewayData['uid'] ?? ''),
            'status' => !empty($gatewayData['status']) ? (string) $gatewayData['status'] : 'new',
            'redirect_url' => (string) $gatewayData['redirect_url'],
            'redirect_url_host' => (string) ($sanitizedResponse['redirect_url_host'] ?? ''),
            'init_idempotency_key' => hash(
                'sha256',
                implode('|', [
                    $order->getIncrementId(),
                    $method,
                    (string) $order->getGrandTotal(),
                    (string) $order->getOrderCurrencyCode(),
                ])
            ),
            'payload_json' => $this->helper->encodeStorageJson($this->helper->sanitizePaymentPayloadForStorage($payload)),
            'response_json' => $this->helper->encodeStorageJson($sanitizedResponse),
        ]);

        $payment = $order->getPayment();
        $payment->setAdditionalInformation('colibrix_tracking_id', $this->helper->buildTrackingId($order));
        $payment->setAdditionalInformation('colibrix_method', $method);
        if (!empty($gatewayData['uid'])) {
            $payment->setLastTransId((string) $gatewayData['uid']);
            $payment->setTransactionId((string) $gatewayData['uid']);
            $payment->setAdditionalInformation('colibrix_payment_uid', (string) $gatewayData['uid']);
        }

        $state = \Magento\Sales\Model\Order::STATE_PENDING_PAYMENT;
        $order->setState($state);
        $defaultStatus = $order instanceof \Magento\Sales\Model\Order
            ? (string) $order->getConfig()->getStateDefaultStatus($state)
            : '';
        $order->setStatus($defaultStatus !== '' ? $defaultStatus : $state);
        $order->addCommentToStatusHistory(__('Customer redirected to Colibrix Gateway.'));
        $this->orderRepository->save($order);

        return $this->externalRedirect((string) $gatewayData['redirect_url']);
    }

    private function loadOrderByIncrementId(string $incrementId): ?\Magento\Sales\Api\Data\OrderInterface
    {
        $connection = $this->repository->getConnection();
        $select = $connection->select()
            ->from($this->repository->getTable('sales_order'), ['entity_id'])
            ->where('increment_id = ?', $incrementId)
            ->limit(1);
        $orderId = (int) $connection->fetchOne($select);

        if ($orderId <= 0) {
            return null;
        }

        try {
            return $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $exception) {
            return null;
        }
    }

    private function redirectToCart(string $message): RedirectResult
    {
        $this->messageManager->addErrorMessage($message);
        $result = $this->resultRedirectFactory->create();
        $result->setPath('checkout/cart');

        return $result;
    }

    private function redirectToPaymentError(string $incrementId, string $method, string $resultState, string $message): RedirectResult
    {
        $params = $this->tokenManager->buildSignedErrorMessageParams($message);
        $params['order'] = $incrementId;
        $params['method'] = $method;
        $params['result'] = $resultState;

        $result = $this->resultRedirectFactory->create();
        $result->setUrl($this->urlBuilder->getUrl('colibrix/payment/complete', ['_secure' => true] + $params));

        return $result;
    }

    private function externalRedirect(string $url): RedirectResult
    {
        $result = $this->resultRedirectFactory->create();
        $result->setUrl($url);

        return $result;
    }

    private function isAllowedMethod(string $method): bool
    {
        return in_array($method, ['card', 'apm'], true);
    }
}
