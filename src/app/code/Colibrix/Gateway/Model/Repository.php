<?php

namespace Colibrix\Gateway\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Repository
{
    public const TABLE_PAYMENT_ATTEMPT = 'colibrix_gateway_payment_attempt';
    public const TABLE_NONCE_TOKEN = 'colibrix_gateway_nonce_token';
    public const TABLE_WEBHOOK_EVENT = 'colibrix_gateway_webhook_event';
    public const TABLE_REFUND_ATTEMPT = 'colibrix_gateway_refund_attempt';

    private ResourceConnection $resourceConnection;

    public function __construct(ResourceConnection $resourceConnection)
    {
        $this->resourceConnection = $resourceConnection;
    }

    public function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    public function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }

    public function savePaymentAttempt(array $data): int
    {
        $connection = $this->getConnection();
        $table = $this->getTable(self::TABLE_PAYMENT_ATTEMPT);
        $record = $this->preparePaymentAttemptRecord($data);

        if (empty($record['order_id'])) {
            $connection->insert($table, $record);

            return (int) $connection->lastInsertId($table);
        }

        $updateColumns = array_diff(array_keys($record), ['order_id']);
        $connection->insertOnDuplicate($table, $record, $updateColumns);

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($table, ['entity_id'])
                ->where('order_id = ?', (int) $record['order_id'])
                ->limit(1)
        );
    }

    public function getPaymentAttemptByOrderId(int $orderId): array
    {
        return $this->fetchRow(self::TABLE_PAYMENT_ATTEMPT, ['order_id = ?' => $orderId]);
    }

    public function getPaymentAttemptByTrackingId(string $trackingId): array
    {
        return $this->fetchRow(self::TABLE_PAYMENT_ATTEMPT, ['tracking_id = ?' => $trackingId]);
    }

    public function getPaymentAttemptByUid(string $uid): array
    {
        return $this->fetchRow(self::TABLE_PAYMENT_ATTEMPT, ['payment_uid = ?' => $uid]);
    }

    public function createToken(array $data): void
    {
        $this->getConnection()->insert($this->getTable(self::TABLE_NONCE_TOKEN), [
            'purpose' => $this->truncate((string) $data['purpose'], 32),
            'token_hash' => hash('sha256', (string) $data['token']),
            'order_id' => (int) $data['order_id'],
            'quote_id' => (int) $data['quote_id'],
            'method' => $this->truncate((string) $data['method'], 32),
            'expires_at' => (string) $data['expires_at'],
        ]);
    }

    public function consumeToken(string $purpose, string $token): bool
    {
        $connection = $this->getConnection();
        $table = $this->getTable(self::TABLE_NONCE_TOKEN);
        $sql = sprintf(
            'UPDATE %s SET consumed_at = UTC_TIMESTAMP() WHERE %s AND %s AND consumed_at IS NULL AND %s',
            $table,
            $connection->quoteInto('purpose = ?', $purpose),
            $connection->quoteInto('token_hash = ?', hash('sha256', $token)),
            $connection->quoteInto('expires_at >= ?', gmdate('Y-m-d H:i:s'))
        );

        return (int) $connection->query($sql)->rowCount() > 0;
    }

    public function isWebhookEventIdProcessed(string $eventId): bool
    {
        if ($eventId === '') {
            return false;
        }

        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getTable(self::TABLE_WEBHOOK_EVENT), ['result'])
            ->where('event_id = ?', $eventId)
            ->where('result = ?', 'processed')
            ->limit(1);

        return (bool) $connection->fetchOne($select);
    }

    public function registerWebhookEvent(array $data): bool
    {
        try {
            $this->getConnection()->insert($this->getTable(self::TABLE_WEBHOOK_EVENT), [
                'event_id' => $this->nullable($data, 'event_id', 191),
                'body_digest' => $this->truncate((string) $data['body_digest'], 64),
                'tracking_id' => $this->nullable($data, 'tracking_id', 191),
                'payment_uid' => $this->nullable($data, 'payment_uid', 191),
                'status' => $this->nullable($data, 'status', 64),
                'occurred_at' => $this->nullable($data, 'occurred_at', 64),
                'result' => 'received',
            ]);
        } catch (\Exception $exception) {
            return false;
        }

        return true;
    }

    public function markWebhookEventProcessed(string $bodyDigest, string $result, ?int $orderId = null): void
    {
        $this->getConnection()->update(
            $this->getTable(self::TABLE_WEBHOOK_EVENT),
            [
                'result' => $this->truncate($result, 64),
                'order_id' => $orderId,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['body_digest = ?' => $bodyDigest]
        );
    }

    public function getRefundAttemptByIdempotencyKey(string $idempotencyKey): array
    {
        return $this->fetchRow(self::TABLE_REFUND_ATTEMPT, ['idempotency_key = ?' => $idempotencyKey]);
    }

    public function saveRefundAttempt(array $data): int
    {
        $connection = $this->getConnection();
        $table = $this->getTable(self::TABLE_REFUND_ATTEMPT);
        $record = [
            'order_id' => (int) $data['order_id'],
            'creditmemo_id' => isset($data['creditmemo_id']) ? (int) $data['creditmemo_id'] : null,
            'payment_uid' => $this->nullable($data, 'payment_uid', 191),
            'idempotency_key' => $this->truncate((string) $data['idempotency_key'], 64),
            'amount_minor' => (int) $data['amount_minor'],
            'status' => $this->truncate((string) $data['status'], 64),
            'request_json' => $this->nullable($data, 'request_json'),
            'response_json' => $this->nullable($data, 'response_json'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];

        $existing = $this->getRefundAttemptByIdempotencyKey($record['idempotency_key']);
        if ($existing !== []) {
            $connection->update($table, $record, ['entity_id = ?' => (int) $existing['entity_id']]);

            return (int) $existing['entity_id'];
        }

        $connection->insert($table, $record);

        return (int) $connection->lastInsertId($table);
    }

    private function fetchRow(string $tableName, array $where): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()->from($this->getTable($tableName))->order('entity_id DESC')->limit(1);

        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }

        $row = $connection->fetchRow($select);

        return is_array($row) ? $row : [];
    }

    private function preparePaymentAttemptRecord(array $data): array
    {
        return [
            'order_id' => isset($data['order_id']) ? (int) $data['order_id'] : 0,
            'quote_id' => isset($data['quote_id']) ? (int) $data['quote_id'] : 0,
            'payment_method' => $this->nullable($data, 'payment_method', 32),
            'tracking_id' => $this->nullable($data, 'tracking_id', 191),
            'payment_uid' => $this->nullable($data, 'payment_uid', 191),
            'status' => $this->nullable($data, 'status', 64),
            'redirect_url' => $this->nullable($data, 'redirect_url'),
            'redirect_url_host' => $this->nullable($data, 'redirect_url_host', 191),
            'init_idempotency_key' => $this->nullable($data, 'init_idempotency_key', 64),
            'payload_json' => $this->nullable($data, 'payload_json'),
            'response_json' => $this->nullable($data, 'response_json'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    private function nullable(array $data, string $key, ?int $length = null): ?string
    {
        if (!isset($data[$key]) || $data[$key] === null || $data[$key] === '') {
            return null;
        }

        return $this->truncate((string) $data[$key], $length);
    }

    private function truncate(string $value, ?int $length = null): string
    {
        if ($length === null) {
            return $value;
        }

        return substr($value, 0, $length);
    }
}
