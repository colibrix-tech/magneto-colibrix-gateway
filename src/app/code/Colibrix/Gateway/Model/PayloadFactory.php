<?php

namespace Colibrix\Gateway\Model;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Model\StoreManagerInterface;

class PayloadFactory
{
    private Data $helper;
    private TokenManager $tokenManager;
    private StoreManagerInterface $storeManager;
    private ResolverInterface $localeResolver;

    public function __construct(
        Data $helper,
        TokenManager $tokenManager,
        StoreManagerInterface $storeManager,
        ResolverInterface $localeResolver
    ) {
        $this->helper = $helper;
        $this->tokenManager = $tokenManager;
        $this->storeManager = $storeManager;
        $this->localeResolver = $localeResolver;
    }

    public function buildPaymentPayload(OrderInterface $order, string $method): array
    {
        $billing = $order->getBillingAddress() ?: $order->getShippingAddress();
        $trackingId = $this->helper->buildTrackingId($order);
        $storeId = (int) $order->getStoreId();
        $currency = (string) $order->getOrderCurrencyCode();
        $amountMinor = $this->helper->toMinorUnits((float) $order->getGrandTotal(), $currency);
        $language = substr((string) $this->localeResolver->getLocale(), 0, 2);

        $customerPayload = $this->buildCustomerPayload($order, $billing);
        $projectId = $this->helper->getMethodCredentials($method, $storeId)['project_id'];

        if ($method === 'card') {
            return $this->helper->filterEmpty([
                'project_id' => $projectId,
                'transaction_type' => 'payment',
                'test' => $this->helper->isTestMode($storeId),
                'notification_url' => $this->storeManager->getStore($storeId)->getUrl('colibrix/payment/webhook', ['_secure' => true]),
                'payment_method' => [
                    'main_type' => 'bank_card',
                ],
                'order' => [
                    'amount' => $amountMinor,
                    'currency' => $currency,
                    'description' => sprintf('Order #%s', $order->getIncrementId()),
                    'tracking_id' => $trackingId,
                ],
                'settings' => [
                    'success_url' => $this->tokenManager->buildReturnUrl($order, 'card', 'success'),
                    'fail_url' => $this->tokenManager->buildReturnUrl($order, 'card', 'failed'),
                    'cancel_url' => $this->tokenManager->buildReturnUrl($order, 'card', 'cancel'),
                    'language' => $language ?: 'en',
                ],
                'customer' => $customerPayload,
            ]);
        }

        return $this->helper->filterEmpty([
            'project_id' => $projectId,
            'transaction_type' => 'payment',
            'test' => $this->helper->isTestMode($storeId),
            'notification_url' => $this->storeManager->getStore($storeId)->getUrl('colibrix/payment/webhook', ['_secure' => true]),
            'method' => [
                'type' => 'bank_transfer',
            ],
            'amount' => $amountMinor,
            'currency' => $currency,
            'description' => sprintf('Order #%s', $order->getIncrementId()),
            'tracking_id' => $trackingId,
            'return_url' => $this->tokenManager->buildReturnUrl($order, 'apm', 'success'),
            'customer' => $customerPayload,
        ]);
    }

    public function normalizeGatewayResponse(array $body, string $method): array
    {
        if ($method === 'card') {
            return [
                'redirect_url' => (string) ($body['redirect_url'] ?? ''),
                'uid' => (string) ($body['uid'] ?? ''),
                'status' => $this->helper->normalizePaymentStatus((string) ($body['status'] ?? '')),
                'message' => (string) ($body['message'] ?? ''),
            ];
        }

        return [
            'redirect_url' => (string) ($body['transaction']['form']['redirect_url'] ?? ''),
            'uid' => (string) ($body['transaction']['uid'] ?? ''),
            'status' => $this->helper->normalizePaymentStatus((string) ($body['transaction']['status'] ?? '')),
            'message' => (string) ($body['message'] ?? ''),
        ];
    }

    private function buildCustomerPayload(OrderInterface $order, ?OrderAddressInterface $address): array
    {
        $street = $address ? $address->getStreet() : [];

        return [
            'email' => (string) $order->getCustomerEmail(),
            'first_name' => $address ? (string) $address->getFirstname() : '',
            'last_name' => $address ? (string) $address->getLastname() : '',
            'country' => $address ? (string) $address->getCountryId() : '',
            'city' => $address ? (string) $address->getCity() : '',
            'state' => $address ? (string) $address->getRegionCode() : '',
            'zip' => $address ? (string) $address->getPostcode() : '',
            'address' => trim(implode(' ', is_array($street) ? $street : [])),
            'phone' => $address ? (string) $address->getTelephone() : '',
        ];
    }
}
