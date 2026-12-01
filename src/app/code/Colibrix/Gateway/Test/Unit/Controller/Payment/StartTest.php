<?php

namespace Colibrix\Gateway\Test\Unit\Controller\Payment;

use Colibrix\Gateway\Controller\Payment\Start;
use Colibrix\Gateway\Model\TokenManager;
use Colibrix\Gateway\Test\Unit\HelperFixture;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;

final class StartTest extends TestCase
{
    use HelperFixture;

    public function startCases(): array
    {
        return [
            'SCN-plugin-method-credentials-007-1 Direct start of an APM payment' => [
                self::GENERAL + self::CARD, 'apm', false,
            ],
            'Card start with complete Card method credentials' => [
                self::GENERAL + self::CARD, 'card', true,
            ],
        ];
    }

    /**
     * @dataProvider startCases
     */
    public function testStart(array $config, string $method, bool $expectStarted): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(1001);
        $order->method('getIncrementId')->willReturn('1001');
        $order->method('getStoreId')->willReturn(1);

        $session = $this->createMock(CheckoutSession::class);
        $session->method('getLastRealOrder')->willReturn($order);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['method', null, $method]]);

        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($expectStarted ? $this->never() : $this->once())->method('addErrorMessage');

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getMessageManager')->willReturn($messageManager);
        $context->method('getUrl')->willReturn($this->createMock(UrlInterface::class));

        $redirect = $this->createMock(Redirect::class);
        $redirect->expects($expectStarted ? $this->never() : $this->once())->method('setPath')->with('checkout/cart');
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $tokenManager = $this->createMock(TokenManager::class);
        $tokenManager->expects($expectStarted ? $this->once() : $this->never())
            ->method('createCheckoutRequestData')
            ->willReturn(['expires' => time() + 900, 'nonce' => 'n', 'token' => 't']);

        $controller = new Start($context, $session, $redirectFactory, $tokenManager, $this->createHelper($config));

        $this->assertSame($redirect, $controller->execute());
    }
}
