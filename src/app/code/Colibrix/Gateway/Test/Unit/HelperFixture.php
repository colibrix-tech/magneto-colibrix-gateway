<?php

namespace Colibrix\Gateway\Test\Unit;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

trait HelperFixture
{
    private const GENERAL = [
        'payment/colibrix_gateway/api_base_url' => 'https://mapi.example',
    ];

    private const CARD = [
        'payment/colibrix_gateway/project_id' => '101',
        'payment/colibrix_gateway/api_key' => 'card-api-key',
        'payment/colibrix_gateway/signature_key' => 'card-sig-key',
    ];

    private const APM = [
        'payment/colibrix_apm/project_id' => '202',
        'payment/colibrix_apm/api_key' => 'apm-api-key',
        'payment/colibrix_apm/signature_key' => 'apm-sig-key',
    ];

    private function createHelper(array $defaultValues, array $storeValues = []): Data
    {
        $value = static function (string $path, ?int $storeId) use ($defaultValues, $storeValues) {
            if ($storeId !== null && array_key_exists($path, $storeValues[$storeId] ?? [])) {
                return $storeValues[$storeId][$path];
            }

            return $defaultValues[$path] ?? null;
        };

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path, string $scope = 'default', $storeId = null) => $value($path, $storeId === null ? null : (int) $storeId)
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path, string $scope = 'default', $storeId = null) => (bool) $value($path, $storeId === null ? null : (int) $storeId)
        );

        $context = $this->createMock(Context::class);
        $context->method('getScopeConfig')->willReturn($scopeConfig);

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnArgument(0);

        return new Data($context, new Json(), $this->createMock(LoggerInterface::class), $encryptor);
    }
}
