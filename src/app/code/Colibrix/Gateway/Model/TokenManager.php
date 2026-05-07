<?php

namespace Colibrix\Gateway\Model;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;

class TokenManager
{
    private Data $helper;
    private Repository $repository;
    private UrlInterface $urlBuilder;

    public function __construct(
        Data $helper,
        Repository $repository,
        UrlInterface $urlBuilder
    ) {
        $this->helper = $helper;
        $this->repository = $repository;
        $this->urlBuilder = $urlBuilder;
    }

    public function createCheckoutRequestData(OrderInterface $order, string $method): array
    {
        $expires = time() + Data::CHECKOUT_TOKEN_TTL;
        $nonce = $this->helper->generateNonce(32);
        $token = $this->generateSignedToken('checkout', [
            $order->getIncrementId(),
            $this->getOrderTokenKey($order),
            $method,
            $expires,
            $nonce,
        ], (int) $order->getStoreId());

        $this->repository->createToken([
            'purpose' => 'checkout',
            'token' => $token,
            'order_id' => (int) $order->getEntityId(),
            'quote_id' => (int) $order->getQuoteId(),
            'method' => $method,
            'expires_at' => gmdate('Y-m-d H:i:s', $expires),
        ]);

        return [
            'expires' => $expires,
            'nonce' => $nonce,
            'token' => $token,
        ];
    }

    public function isValidCheckoutRequest(OrderInterface $order, string $method, int $expires, string $token, string $nonce): bool
    {
        if ($expires < time() || $token === '' || $nonce === '') {
            return false;
        }

        $expected = $this->generateSignedToken('checkout', [
            $order->getIncrementId(),
            $this->getOrderTokenKey($order),
            $method,
            $expires,
            $nonce,
        ], (int) $order->getStoreId());

        if (!$this->helper->secureCompare($expected, $token)) {
            return false;
        }

        return $this->repository->consumeToken('checkout', $token);
    }

    public function buildReturnUrl(OrderInterface $order, string $method, string $result): string
    {
        $expires = time() + Data::RETURN_TOKEN_TTL;
        $token = $this->generateSignedToken('return', [
            $order->getIncrementId(),
            $this->getOrderTokenKey($order),
            $method,
            $expires,
        ], (int) $order->getStoreId());

        $this->repository->createToken([
            'purpose' => 'return',
            'token' => $token,
            'order_id' => (int) $order->getEntityId(),
            'quote_id' => (int) $order->getQuoteId(),
            'method' => $method,
            'expires_at' => gmdate('Y-m-d H:i:s', $expires),
        ]);

        return $this->urlBuilder->getUrl('colibrix/payment/complete', [
            '_secure' => true,
            'order' => $order->getIncrementId(),
            'method' => $method,
            'result' => $result,
            'expires' => $expires,
            'token' => $token,
        ]);
    }

    public function isValidReturnRequest(OrderInterface $order, string $method, int $expires, string $token): bool
    {
        if ($expires < time() || $token === '') {
            return false;
        }

        $expected = $this->generateSignedToken('return', [
            $order->getIncrementId(),
            $this->getOrderTokenKey($order),
            $method,
            $expires,
        ], (int) $order->getStoreId());

        if (!$this->helper->secureCompare($expected, $token)) {
            return false;
        }

        return $this->repository->consumeToken('return', $token);
    }

    public function buildSignedErrorMessageParams(string $message, ?int $storeId = null): array
    {
        $encoded = base64_encode($message);
        $expires = time() + Data::ERROR_TOKEN_TTL;

        return [
            'message' => $encoded,
            'message_expires' => $expires,
            'message_token' => $this->generateSignedToken('error_message', [$encoded, $expires], $storeId),
        ];
    }

    public function isValidSignedErrorMessage(string $message, int $expires, string $token, ?int $storeId = null): bool
    {
        if ($message === '' || $token === '' || $expires < time()) {
            return false;
        }

        $expected = $this->generateSignedToken('error_message', [$message, $expires], $storeId);

        return $this->helper->secureCompare($expected, $token);
    }

    public function generateSignedToken(string $purpose, array $parts, ?int $storeId = null): string
    {
        array_unshift($parts, $purpose);

        return hash_hmac('sha256', implode('|', array_map('strval', $parts)), $this->helper->getSignatureKey($storeId));
    }

    private function getOrderTokenKey(OrderInterface $order): string
    {
        $protectCode = (string) ($order->getProtectCode() ?? '');
        if ($protectCode === '') {
            throw new \LogicException('Order is missing protect_code; refusing to generate a payment token.');
        }

        return $protectCode;
    }
}
