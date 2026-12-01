<?php

namespace Colibrix\Gateway\Test\Unit\Model;

use Colibrix\Gateway\Helper\Data;
use Colibrix\Gateway\Model\Repository;
use Colibrix\Gateway\Model\TokenManager;
use Colibrix\Gateway\Test\Unit\HelperFixture;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;

final class TokenManagerTest extends TestCase
{
    use HelperFixture;

    private array $urlParams = [];

    public function returnLinkCases(): array
    {
        $cardKeyChanged = ['payment/colibrix_gateway/signature_key' => 'card-sig-key-2'] + self::CARD;

        return [
            'SCN-plugin-method-credentials-013-1 APM return link' => [self::CARD, 'apm', 0, true],
            'SCN-plugin-method-credentials-013-2 Card key change does not break an APM return link' => [$cardKeyChanged, 'apm', 0, true],
            'SCN-plugin-method-credentials-013-3 Link with a changed method' => [self::CARD, 'card', 0, false],
            'SCN-plugin-method-credentials-013-4 Expired link' => [self::CARD, 'apm', -(Data::RETURN_TOKEN_TTL + 1), false],
        ];
    }

    /**
     * @dataProvider returnLinkCases
     */
    public function testReturnLink(array $cardOnOpen, string $openMethod, int $shiftExpires, bool $expectedValid): void
    {
        $order = $this->createOrder();
        $this->createTokenManager(self::GENERAL + self::CARD + self::APM)->buildReturnUrl($order, 'apm', 'success');
        $expires = $this->urlParams['expires'] + $shiftExpires;
        $token = $this->urlParams['token'];
        if ($shiftExpires !== 0) {
            $token = hash_hmac('sha256', "return|1002|protect-1002|apm|$expires", 'apm-sig-key');
        }

        $this->assertSame('apm', $this->urlParams['method']);
        $this->assertSame(hash_hmac('sha256', 'return|1002|protect-1002|apm|' . $this->urlParams['expires'], 'apm-sig-key'), $this->urlParams['token']);
        $this->assertSame(
            $expectedValid,
            $this->createTokenManager(self::GENERAL + $cardOnOpen + self::APM)->isValidReturnRequest($order, $openMethod, $expires, $token)
        );
    }

    public function errorMessageCases(): array
    {
        return [
            'SCN-plugin-method-credentials-013-5 Error-message link of an APM payment' => ['Unable to initialize payment.', 'apm', 'apm', true],
            'SCN-plugin-method-credentials-013-6 Error-message link without a method' => ['Pay elsewhere', 'card', '', false],
        ];
    }

    /**
     * @dataProvider errorMessageCases
     */
    public function testErrorMessageLink(string $message, string $linkMethod, string $openMethod, bool $expectedValid): void
    {
        $tokenManager = $this->createTokenManager(self::GENERAL + self::CARD + self::APM);

        $params = $tokenManager->buildSignedErrorMessageParams($message, $linkMethod);

        $this->assertSame($linkMethod, $params['method']);
        $this->assertSame(base64_encode($message), $params['message']);
        $this->assertSame(
            hash_hmac('sha256', implode('|', ['error_message', $linkMethod, $params['message'], $params['message_expires']]), $linkMethod . '-sig-key'),
            $params['message_token']
        );
        $this->assertSame(
            $expectedValid,
            $tokenManager->isValidSignedErrorMessage($params['message'], $params['message_expires'], $params['message_token'], $openMethod)
        );
    }

    private function createTokenManager(array $config): TokenManager
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('consumeToken')->willReturn(true);
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(function (string $route, array $params) {
            $this->urlParams = $params;

            return 'https://shop.example/' . $route;
        });

        return new TokenManager($this->createHelper($config), $repository, $urlBuilder);
    }

    private function createOrder(): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getIncrementId')->willReturn('1002');
        $order->method('getProtectCode')->willReturn('protect-1002');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getEntityId')->willReturn(1002);
        $order->method('getQuoteId')->willReturn(52);

        return $order;
    }
}
