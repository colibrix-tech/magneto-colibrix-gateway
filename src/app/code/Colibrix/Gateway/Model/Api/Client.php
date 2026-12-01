<?php

namespace Colibrix\Gateway\Model\Api;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\HTTP\Client\Curl;

class Client
{
    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 30;
    private const USER_AGENT = 'ColibrixGatewayMagento2/2.5.0';

    private Curl $curl;
    private Data $helper;

    public function __construct(
        Curl $curl,
        Data $helper
    ) {
        $this->curl = $curl;
        $this->helper = $helper;
    }

    public function post(string $path, array $payload, string $method, ?int $storeId = null): array
    {
        $json = $this->helper->encodeStorageJson($payload);
        if ($json === '') {
            return [
                'success' => false,
                'message' => 'Unable to encode request payload.',
            ];
        }

        $baseUrl = $this->helper->getApiBaseUrl($storeId);
        $url = $baseUrl . '/' . ltrim($path, '/');
        $credentials = $this->helper->getMethodCredentials($method, $storeId);
        $signatureKey = $credentials['signature_key'];
        if ($signatureKey === '') {
            $this->helper->log('error', 'Signature key is not configured; refusing to call gateway.', [], $storeId);

            return [
                'success' => false,
                'message' => 'Gateway signature key is not configured.',
            ];
        }
        $signature = hash('sha256', $json . $signatureKey);
        $this->helper->log('debug', 'API POST request', $this->buildSafeRequestLogContext($url, $payload, $credentials['api_key'], $signature));

        $this->curl->setHeaders([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-API-KEY' => $credentials['api_key'],
            'X-Signature' => $signature,
            'User-Agent' => self::USER_AGENT,
        ]);
        $this->curl->setOptions([
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        try {
            $this->curl->post($url, $json);
        } catch (\Exception $exception) {
            return [
                'success' => false,
                'message' => $exception->getMessage(),
            ];
        }

        $statusCode = (int)$this->curl->getStatus();
        $responseBody = (string)$this->curl->getBody();
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }

        $this->helper->log('debug', 'API POST response', $this->buildSafeResponseLogContext($url, $statusCode, $decoded));

        if ($statusCode < 200 || $statusCode > 299) {
            return [
                'success' => false,
                'message' => !empty($decoded['message']) ? (string)$decoded['message'] : 'Payment API request failed.',
                'status_code' => $statusCode,
                'body' => $decoded,
                'raw_body' => $responseBody,
            ];
        }

        return [
            'success' => true,
            'status_code' => $statusCode,
            'body' => $decoded,
            'raw_body' => $responseBody,
        ];
    }

    private function buildSafeRequestLogContext(string $url, array $payload, string $apiKey, string $signature): array
    {
        $context = [
            'url' => $url,
            'project_id' => isset($payload['project_id']) ? (int)$payload['project_id'] : 0,
            'transaction_type' => isset($payload['transaction_type']) ? (string)$payload['transaction_type'] : '',
            'test' => !empty($payload['test']),
            'headers' => [
                'X-API-KEY' => $this->helper->maskSecret($apiKey),
                'X-Signature' => $this->helper->maskSecret($signature),
            ],
        ];

        if (!empty($payload['payment_method']['main_type'])) {
            $context['payment_method'] = (string)$payload['payment_method']['main_type'];
        } elseif (!empty($payload['method']['type'])) {
            $context['payment_method'] = (string)$payload['method']['type'];
        }

        if (!empty($payload['order']['tracking_id'])) {
            $context['tracking_id'] = (string)$payload['order']['tracking_id'];
            $context['amount'] = isset($payload['order']['amount']) ? (int)$payload['order']['amount'] : 0;
            $context['currency'] = isset($payload['order']['currency']) ? (string)$payload['order']['currency'] : '';
        } else {
            $context['tracking_id'] = isset($payload['tracking_id']) ? (string)$payload['tracking_id'] : '';
            $context['amount'] = isset($payload['amount']) ? (int)$payload['amount'] : 0;
            $context['currency'] = isset($payload['currency']) ? (string)$payload['currency'] : '';
        }

        return $context;
    }

    private function buildSafeResponseLogContext(string $url, int $statusCode, array $body): array
    {
        return $this->helper->filterEmpty([
            'url' => $url,
            'status_code' => $statusCode,
            'uid' => (string)($body['uid'] ?? $body['transaction']['uid'] ?? ''),
            'status' => $this->helper->normalizePaymentStatus((string)($body['status'] ?? $body['transaction']['status'] ?? '')),
            'tracking_id' => (string)($body['tracking_id'] ?? $body['order']['tracking_id'] ?? $body['transaction']['tracking_id'] ?? ''),
            'message' => (string)($body['message'] ?? ''),
        ]);
    }
}
