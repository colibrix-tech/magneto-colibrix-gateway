<?php

namespace Colibrix\Gateway\Test\Unit\Controller\Payment;

use Colibrix\Gateway\Controller\Payment\Webhook;
use Colibrix\Gateway\Model\OrderStateManager;
use Colibrix\Gateway\Model\Repository;
use Colibrix\Gateway\Test\Unit\HelperFixture;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    use HelperFixture;

    private const APM_BODY = '{"tracking_id":"mg2-order-1002","status":"success","uid":"uid-apm-1"}';
    private const CARD_BODY = '{"uid":"uid-card-1","status":"success"}';

    private array $registered;
    private int $applied;
    private array $response;

    public function callbackCases(): array
    {
        $all = self::GENERAL + self::CARD + self::APM;
        $sign = static fn (string $body, string $key) => hash('sha256', $body . $key);

        return [
            'SCN-plugin-method-credentials-011-1 APM callback signed with the APM key' => [
                $all, [], 'colibrix_apm', 1, self::APM_BODY, $sign(self::APM_BODY, 'apm-sig-key'), 200, 1,
            ],
            'SCN-plugin-method-credentials-011-2 APM callback signed with the Card key' => [
                $all, [], 'colibrix_apm', 1, self::APM_BODY, $sign(self::APM_BODY, 'card-sig-key'), 403, 0,
            ],
            'SCN-plugin-method-credentials-011-3 Card callback signed with the Card key' => [
                $all, [], 'colibrix_card', 1, self::CARD_BODY, $sign(self::CARD_BODY, 'card-sig-key'), 200, 1,
            ],
            'SCN-plugin-method-credentials-011-4 Card callback signed with the APM key' => [
                $all, [], 'colibrix_card', 1, self::CARD_BODY, $sign(self::CARD_BODY, 'apm-sig-key'), 403, 0,
            ],
            'SCN-plugin-method-credentials-011-5 APM callback for an order from before the update' => [
                self::GENERAL + self::CARD, [], 'colibrix_apm', 1, self::APM_BODY, $sign(self::APM_BODY, 'card-sig-key'), 403, 0,
            ],
            'SCN-plugin-method-credentials-011-6 Callback without a signature' => [
                $all, [], 'colibrix_apm', 1, self::APM_BODY, '', 403, 0,
            ],
            'SCN-plugin-method-credentials-012-1 Unknown tracking_id and uid' => [
                $all, [], null, 1, '{"tracking_id":"unknown-1","uid":"uid-unknown-1","status":"success"}', 'any', 200, 0,
            ],
            'SCN-plugin-method-credentials-012-2 Order of another payment module' => [
                $all, [], 'checkmo', 1, '{"tracking_id":"1003","status":"success"}', $sign('{"tracking_id":"1003","status":"success"}', 'card-sig-key'), 200, 0,
            ],
            'SCN-plugin-method-credentials-012-3 Body that is not JSON' => [
                $all, [], 'colibrix_apm', 1, 'not-json', $sign('not-json', 'apm-sig-key'), 400, 0,
            ],
            'SCN-plugin-method-credentials-014-1 Callback for an order of a second store view' => [
                $all, [2 => ['payment/colibrix_apm/signature_key' => 'apm-sig-key-store2']], 'colibrix_apm', 2, self::APM_BODY, $sign(self::APM_BODY, 'apm-sig-key-store2'), 200, 1,
            ],
            'SCN-plugin-method-credentials-014-2 Callback signed with the default scope key' => [
                $all, [2 => ['payment/colibrix_apm/signature_key' => 'apm-sig-key-store2']], 'colibrix_apm', 2, self::APM_BODY, $sign(self::APM_BODY, 'apm-sig-key'), 403, 0,
            ],
        ];
    }

    /**
     * @dataProvider callbackCases
     */
    public function testCallback(
        array $config,
        array $storeValues,
        ?string $orderMethod,
        int $storeId,
        string $body,
        string $signature,
        int $expectedStatus,
        int $expectedApplied
    ): void {
        $controller = $this->createController($config, $storeValues, $orderMethod, $storeId, $body, $signature);

        $this->assertSame([$expectedStatus, $expectedStatus === 200 ? 'ok' : ''], $this->execute($controller));
        $this->assertSame($expectedApplied, $this->applied);
        $this->assertCount($expectedApplied, $this->registered);
    }

    public function replayCases(): array
    {
        return [
            'SCN-plugin-method-credentials-011-7 Replayed callback' => [self::APM_BODY, 'apm-sig-key'],
        ];
    }

    /**
     * @dataProvider replayCases
     */
    public function testReplayedCallbackIsAppliedOnce(string $body, string $key): void
    {
        $controller = $this->createController(self::GENERAL + self::CARD + self::APM, [], 'colibrix_apm', 1, $body, hash('sha256', $body . $key));

        $this->assertSame([200, 'ok'], $this->execute($controller));
        $this->assertSame([200, 'ok'], $this->execute($controller));
        $this->assertSame(1, $this->applied);
        $this->assertCount(1, $this->registered);
    }

    private function createController(array $config, array $storeValues, ?string $orderMethod, int $storeId, string $body, string $signature): Webhook
    {
        $this->registered = [];
        $this->applied = 0;

        $request = $this->createMock(Http::class);
        $request->method('getContent')->willReturn($body);
        $request->method('getHeader')->willReturnMap([['X-Signature', false, $signature]]);
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);

        $rawFactory = $this->createMock(RawFactory::class);
        $rawFactory->method('create')->willReturnCallback(function () {
            $this->response = [0, ''];
            $raw = $this->createMock(Raw::class);
            $raw->method('setHttpResponseCode')->willReturnCallback(function (int $code) use ($raw) {
                $this->response[0] = $code;

                return $raw;
            });
            $raw->method('setContents')->willReturnCallback(function (string $contents) use ($raw) {
                $this->response[1] = $contents;

                return $raw;
            });

            return $raw;
        });

        $repository = $this->createMock(Repository::class);
        $repository->method('isWebhookEventIdProcessed')->willReturn(false);
        $repository->method('getPaymentAttemptByOrderId')->willReturn([]);
        $repository->method('registerWebhookEvent')->willReturnCallback(function (array $data) {
            if (in_array($data['body_digest'], $this->registered, true)) {
                return false;
            }
            $this->registered[] = $data['body_digest'];

            return true;
        });

        $orderStateManager = $this->createMock(OrderStateManager::class);
        $orderStateManager->method('findOrderForWebhook')->willReturn($orderMethod === null ? null : $this->createOrder($orderMethod, $storeId));
        $orderStateManager->method('applyPaymentStatus')->willReturnCallback(function () {
            $this->applied++;

            return 'success';
        });

        return new Webhook($context, $rawFactory, $this->createHelper($config, $storeValues), $repository, $orderStateManager);
    }

    private function createOrder(string $paymentMethod, int $storeId): OrderInterface
    {
        $payment = $this->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn($paymentMethod);
        $order = $this->createMock(OrderInterface::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getEntityId')->willReturn(1002);
        $order->method('getQuoteId')->willReturn(52);

        return $order;
    }

    private function execute(Webhook $controller): array
    {
        $controller->execute();

        return $this->response;
    }
}
