<?php

namespace Colibrix\Gateway\Helper;

use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;

class Data extends AbstractHelper
{
    public const XML_PATH_GATEWAY = 'payment/colibrix_gateway/';
    public const METHOD_CARD = 'card';
    public const METHOD_APM = 'apm';
    public const CHECKOUT_TOKEN_TTL = 900;
    public const RETURN_TOKEN_TTL = 86400;
    public const ERROR_TOKEN_TTL = 300;

    private const CREDENTIAL_PATHS = [
        self::METHOD_CARD => self::XML_PATH_GATEWAY,
        self::METHOD_APM => 'payment/colibrix_apm/',
    ];
    private const METHOD_CODES = [
        'colibrix_card' => self::METHOD_CARD,
        'colibrix_apm' => self::METHOD_APM,
    ];

    private Json $json;
    private LoggerInterface $logger;
    private EncryptorInterface $encryptor;

    public function __construct(
        Context $context,
        Json $json,
        LoggerInterface $logger,
        EncryptorInterface $encryptor
    ) {
        parent::__construct($context);
        $this->json = $json;
        $this->logger = $logger;
        $this->encryptor = $encryptor;
    }

    public function getGatewayConfig(string $field, ?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_GATEWAY . $field, 'store', $storeId);
    }

    public function getApiBaseUrl(?int $storeId = null): string
    {
        return rtrim($this->getGatewayConfig('api_base_url', $storeId), '/');
    }

    public function getMethodCredentials(string $method, ?int $storeId = null): array
    {
        $path = self::CREDENTIAL_PATHS[$method] ?? null;
        if ($path === null) {
            return ['project_id' => 0, 'api_key' => '', 'signature_key' => ''];
        }

        return [
            'project_id' => (int) trim((string) $this->scopeConfig->getValue($path . 'project_id', 'store', $storeId)),
            'api_key' => $this->getSecret($path . 'api_key', $storeId),
            'signature_key' => $this->getSecret($path . 'signature_key', $storeId),
        ];
    }

    public function hasMethodCredentials(string $method, ?int $storeId = null): bool
    {
        $credentials = $this->getMethodCredentials($method, $storeId);

        return $credentials['project_id'] > 0
            && $credentials['api_key'] !== ''
            && $credentials['signature_key'] !== ''
            && $this->getApiBaseUrl($storeId) !== '';
    }

    public function isMethodActive(string $method, ?int $storeId = null): bool
    {
        $code = array_search($method, self::METHOD_CODES, true);

        return $code !== false && $this->scopeConfig->isSetFlag('payment/' . $code . '/active', 'store', $storeId);
    }

    public function getMethodByPaymentCode(string $code): string
    {
        return self::METHOD_CODES[$code] ?? '';
    }

    public function isTestMode(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_GATEWAY . 'test_mode', 'store', $storeId);
    }

    public function isDebugMode(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_GATEWAY . 'debug_mode', 'store', $storeId);
    }

    public function buildTrackingId(OrderInterface $order): string
    {
        return 'mg2-order-' . $order->getIncrementId();
    }

    public function extractOrderIncrementIdFromTrackingId(string $trackingId): string
    {
        $trackingId = trim($trackingId);
        if ($trackingId === '') {
            return '';
        }

        if (preg_match('/^mg2-order-([A-Za-z0-9_-]+)$/', $trackingId, $matches)) {
            return (string) $matches[1];
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $trackingId)) {
            return $trackingId;
        }

        return '';
    }

    public function normalizePaymentStatus(string $status): string
    {
        $normalized = strtolower(trim($status));

        if ($normalized === 'settlement_in_progress') {
            return 'settlement in progress';
        }

        return $normalized;
    }

    public function normalizeWebhookPayload(array $payload): array
    {
        return [
            'tracking_id' => trim((string) ($payload['tracking_id'] ?? $payload['order']['tracking_id'] ?? $payload['transaction']['tracking_id'] ?? '')),
            'uid' => trim((string) ($payload['uid'] ?? $payload['transaction']['uid'] ?? '')),
            'status' => $this->normalizePaymentStatus((string) ($payload['status'] ?? $payload['transaction']['status'] ?? $payload['payment']['status'] ?? '')),
            'event_type' => trim((string) ($payload['event_type'] ?? $payload['event'] ?? '')),
            'event_id' => trim((string) ($payload['event_id'] ?? $payload['id'] ?? '')),
            'occurred_at' => trim((string) ($payload['occurred_at'] ?? $payload['timestamp'] ?? '')),
        ];
    }

    public function sanitizePaymentPayloadForStorage(array $payload): array
    {
        $result = [
            'project_id' => isset($payload['project_id']) ? (int) $payload['project_id'] : null,
            'transaction_type' => isset($payload['transaction_type']) ? (string) $payload['transaction_type'] : null,
            'test' => isset($payload['test']) ? (bool) $payload['test'] : null,
        ];

        if (!empty($payload['payment_method']['main_type'])) {
            $result['payment_method'] = ['main_type' => (string) $payload['payment_method']['main_type']];
        }

        if (!empty($payload['method']['type'])) {
            $result['method'] = ['type' => (string) $payload['method']['type']];
        }

        if (!empty($payload['order']) && is_array($payload['order'])) {
            $result['order'] = [
                'amount' => isset($payload['order']['amount']) ? (int) $payload['order']['amount'] : null,
                'currency' => isset($payload['order']['currency']) ? (string) $payload['order']['currency'] : null,
                'description' => isset($payload['order']['description']) ? (string) $payload['order']['description'] : null,
                'tracking_id' => isset($payload['order']['tracking_id']) ? (string) $payload['order']['tracking_id'] : null,
            ];
        } else {
            $result['amount'] = isset($payload['amount']) ? (int) $payload['amount'] : null;
            $result['currency'] = isset($payload['currency']) ? (string) $payload['currency'] : null;
            $result['description'] = isset($payload['description']) ? (string) $payload['description'] : null;
            $result['tracking_id'] = isset($payload['tracking_id']) ? (string) $payload['tracking_id'] : null;
        }

        return $this->filterEmpty($result);
    }

    public function sanitizeGatewayResponseForStorage(array $body): array
    {
        $redirectUrl = (string) ($body['redirect_url'] ?? $body['transaction']['form']['redirect_url'] ?? '');

        return $this->filterEmpty([
            'uid' => (string) ($body['uid'] ?? $body['transaction']['uid'] ?? ''),
            'status' => $this->normalizePaymentStatus((string) ($body['status'] ?? $body['transaction']['status'] ?? '')),
            'tracking_id' => (string) ($body['tracking_id'] ?? $body['order']['tracking_id'] ?? $body['transaction']['tracking_id'] ?? ''),
            'message' => (string) ($body['message'] ?? ''),
            'redirect_url_host' => $redirectUrl !== '' ? (string) parse_url($redirectUrl, PHP_URL_HOST) : '',
        ]);
    }

    public function sanitizeWebhookPayloadForStorage(array $payload): array
    {
        $normalized = $this->normalizeWebhookPayload($payload);

        return $this->filterEmpty([
            'tracking_id' => $normalized['tracking_id'],
            'uid' => $normalized['uid'],
            'status' => $normalized['status'],
            'event_type' => $normalized['event_type'],
            'event_id' => $normalized['event_id'],
            'occurred_at' => $normalized['occurred_at'],
            'message' => (string) ($payload['message'] ?? ''),
        ]);
    }

    public function encodeStorageJson(array $data): string
    {
        try {
            return $this->json->serialize($data);
        } catch (\InvalidArgumentException $exception) {
            return '';
        }
    }

    public function generateNonce(int $length = 32): string
    {
        return substr(bin2hex(random_bytes((int) ceil(max(1, $length) / 2))), 0, $length);
    }

    public function secureCompare(string $expected, string $actual): bool
    {
        return hash_equals($expected, $actual);
    }

    public function toMinorUnits(float $amount, string $currencyCode): int
    {
        $currencyCode = strtoupper($currencyCode);
        $zeroDecimalCurrencies = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
        $precision = in_array($currencyCode, $zeroDecimalCurrencies, true) ? 0 : 2;

        return (int) round($amount * (10 ** $precision));
    }

    public function validateRedirectUrl(string $url, ?int $storeId = null): bool
    {
        if ($url === '') {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        if (!$this->isTestMode($storeId) && $scheme !== 'https') {
            return false;
        }

        return true;
    }

    private const LOG_FORBIDDEN_KEYS = [
        'pan', 'card_number', 'cvv', 'cvc', 'cvn', 'card_cvv',
        'expiry', 'expiration', 'expiration_date', 'expiration_month', 'expiration_year',
        'card_holder', 'cardholder', 'card_holder_name',
        'pin', 'password', 'secret', 'api_key', 'apikey', 'signature_key',
    ];

    private function scrubLogContext(array $context): array
    {
        foreach ($context as $key => $value) {
            $lower = strtolower((string) $key);
            if (is_string($value) && in_array($lower, self::LOG_FORBIDDEN_KEYS, true)) {
                $context[$key] = '[redacted]';
                continue;
            }
            if (is_array($value)) {
                $context[$key] = $this->scrubLogContext($value);
            }
        }

        return $context;
    }

    private function getSecret(string $path, ?int $storeId): string
    {
        $value = (string) $this->scopeConfig->getValue($path, 'store', $storeId);

        return $value === '' ? '' : trim((string) $this->encryptor->decrypt($value));
    }

    public function maskSecret(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (strlen($value) <= 8) {
            return str_repeat('*', strlen($value));
        }

        return substr($value, 0, 4) . str_repeat('*', max(4, strlen($value) - 8)) . substr($value, -4);
    }

    public function filterEmpty(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->filterEmpty($value);
                if ($data[$key] === []) {
                    unset($data[$key]);
                }
                continue;
            }

            if ($value === null || $value === '') {
                unset($data[$key]);
            }
        }

        return $data;
    }

    public function log(string $level, string $message, array $context = [], ?int $storeId = null): void
    {
        if ($level === 'debug' && !$this->isDebugMode($storeId)) {
            return;
        }

        $line = '[Colibrix Gateway] ' . $message;
        if ($context !== []) {
            $line .= ' ' . $this->encodeStorageJson($this->scrubLogContext($context));
        }

        switch ($level) {
            case 'error':
                $this->logger->error($line);
                break;
            case 'warning':
                $this->logger->warning($line);
                break;
            case 'info':
                $this->logger->info($line);
                break;
            default:
                $this->logger->debug($line);
        }
    }
}
