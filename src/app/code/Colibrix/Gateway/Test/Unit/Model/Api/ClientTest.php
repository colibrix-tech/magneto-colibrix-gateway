<?php

namespace Colibrix\Gateway\Test\Unit\Model\Api;

use Colibrix\Gateway\Model\Api\Client;
use Colibrix\Gateway\Model\PayloadFactory;
use Colibrix\Gateway\Model\TokenManager;
use Colibrix\Gateway\Test\Unit\HelperFixture;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    use HelperFixture;

    public function requestCases(): array
    {
        $apmSameAsCard = [
            'payment/colibrix_apm/project_id' => '101',
            'payment/colibrix_apm/api_key' => 'card-api-key',
            'payment/colibrix_apm/signature_key' => 'card-sig-key',
        ];
        $apmWithSpaces = ['payment/colibrix_apm/api_key' => '  apm-api-key  '] + self::APM;

        return [
            'SCN-plugin-method-credentials-008-1 Card payment with both method credentials stored' => [
                self::GENERAL + self::CARD + self::APM, 'card', '/payment_page', 'card-api-key', 101, 'card-sig-key', ['apm-api-key', 'apm-sig-key', '"project_id":202'],
            ],
            'SCN-plugin-method-credentials-008-2 Card payment with the APM method credentials empty' => [
                self::GENERAL + self::CARD, 'card', '/payment_page', 'card-api-key', 101, 'card-sig-key', [],
            ],
            'SCN-plugin-method-credentials-009-1 APM payment with both method credentials stored' => [
                self::GENERAL + self::CARD + self::APM, 'apm', '/apm/payment', 'apm-api-key', 202, 'apm-sig-key', ['card-api-key', 'card-sig-key', '"project_id":101'],
            ],
            'SCN-plugin-method-credentials-009-2 APM payment with the same values in both method credentials' => [
                self::GENERAL + self::CARD + $apmSameAsCard, 'apm', '/apm/payment', 'card-api-key', 101, 'card-sig-key', [],
            ],
            'SCN-plugin-method-credentials-005-4 Save with whitespace around a value' => [
                self::GENERAL + self::CARD + $apmWithSpaces, 'apm', '/apm/payment', 'apm-api-key', 202, 'apm-sig-key', [],
            ],
        ];
    }

    /**
     * @dataProvider requestCases
     */
    public function testRequestUsesTheMethodCredentials(
        array $config,
        string $method,
        string $path,
        string $expectedApiKey,
        int $expectedProjectId,
        string $expectedSignatureKey,
        array $forbidden
    ): void {
        $helper = $this->createHelper($config);
        $sent = [];
        $curl = $this->createMock(Curl::class);
        $curl->method('setHeaders')->willReturnCallback(function (array $headers) use (&$sent) {
            $sent['headers'] = $headers;
        });
        $curl->method('post')->willReturnCallback(function (string $url, $body) use (&$sent) {
            $sent['url'] = $url;
            $sent['body'] = $body;
        });
        $curl->method('getStatus')->willReturn(200);
        $curl->method('getBody')->willReturn('{}');

        $payload = $this->createPayloadFactory($helper)->buildPaymentPayload($this->createOrder(), $method);
        $response = (new Client($curl, $helper))->post($path, $payload, $method, 1);

        $this->assertTrue($response['success']);
        $this->assertSame('https://mapi.example' . $path, $sent['url']);
        $this->assertSame($expectedApiKey, $sent['headers']['X-API-KEY']);
        $this->assertSame(hash('sha256', $sent['body'] . $expectedSignatureKey), $sent['headers']['X-Signature']);
        $this->assertSame($expectedProjectId, json_decode($sent['body'], true)['project_id']);
        foreach ($forbidden as $value) {
            $this->assertStringNotContainsString($value, $sent['body'] . json_encode($sent['headers']));
        }
    }

    public function incompleteCases(): array
    {
        return [
            'APM request with empty APM method credentials' => [self::GENERAL + self::CARD],
        ];
    }

    /**
     * @dataProvider incompleteCases
     */
    public function testNoRequestWithoutSignatureKey(array $config): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->expects($this->never())->method('post');

        $response = (new Client($curl, $this->createHelper($config)))->post('/apm/payment', ['project_id' => 0], 'apm', 1);

        $this->assertFalse($response['success']);
    }

    private function createPayloadFactory($helper): PayloadFactory
    {
        $tokenManager = $this->createMock(TokenManager::class);
        $tokenManager->method('buildReturnUrl')->willReturn('https://shop.example/colibrix/payment/complete');
        $store = $this->createMock(Store::class);
        $store->method('getUrl')->willReturn('https://shop.example/colibrix/payment/webhook');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $locale = $this->createMock(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('en_US');

        return new PayloadFactory($helper, $tokenManager, $storeManager, $locale);
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('1001');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getGrandTotal')->willReturn(25.00);
        $order->method('getCustomerEmail')->willReturn('shopper@example.com');

        return $order;
    }
}
