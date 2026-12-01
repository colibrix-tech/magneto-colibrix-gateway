<?php

namespace Colibrix\Gateway\Test\Unit\Observer;

use Colibrix\Gateway\Observer\MethodAvailability;
use Colibrix\Gateway\Test\Unit\HelperFixture;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\Data\CartInterface;
use PHPUnit\Framework\TestCase;

final class MethodAvailabilityTest extends TestCase
{
    use HelperFixture;

    public function availabilityCases(): array
    {
        $apmWithoutSignature = ['payment/colibrix_apm/signature_key' => ''] + self::APM;
        $apmProjectZero = ['payment/colibrix_apm/project_id' => '0'] + self::APM;

        return [
            'SCN-plugin-method-credentials-006-1 APM method credentials empty after the update' => [
                self::GENERAL + self::CARD, true, true, ['card' => true, 'apm' => false],
            ],
            'SCN-plugin-method-credentials-006-2 Both method credentials complete' => [
                self::GENERAL + self::CARD + self::APM, true, true, ['card' => true, 'apm' => true],
            ],
            'SCN-plugin-method-credentials-006-3 Incomplete APM method credentials' => [
                self::GENERAL + self::CARD + $apmWithoutSignature, true, true, ['card' => true, 'apm' => false],
            ],
            'SCN-plugin-method-credentials-006-4 Only the APM method credentials complete' => [
                self::GENERAL + self::APM, true, true, ['card' => false, 'apm' => true],
            ],
            'SCN-plugin-method-credentials-006-5 Project ID zero' => [
                self::GENERAL + self::CARD + $apmProjectZero, true, true, ['card' => true, 'apm' => false],
            ],
            'SCN-plugin-method-credentials-006-6 Disabled method with complete method credentials' => [
                self::GENERAL + self::CARD + self::APM, true, false, ['card' => true, 'apm' => false],
            ],
        ];
    }

    /**
     * @dataProvider availabilityCases
     */
    public function testAvailability(array $config, bool $cardEnabled, bool $apmEnabled, array $expected): void
    {
        $observer = new MethodAvailability($this->createHelper($config));

        $this->assertSame($expected['card'], $this->dispatch($observer, 'colibrix_card', $cardEnabled));
        $this->assertSame($expected['apm'], $this->dispatch($observer, 'colibrix_apm', $apmEnabled));
    }

    public function testOtherPaymentMethodIsNotChanged(): void
    {
        $observer = new MethodAvailability($this->createHelper([]));

        $this->assertTrue($this->dispatch($observer, 'checkmo', true));
    }

    public function storeCases(): array
    {
        return [
            'APM method credentials only in the quote store view' => [
                [2 => self::APM],
                true,
            ],
        ];
    }

    /**
     * @dataProvider storeCases
     */
    public function testReadsTheQuoteStore(array $storeValues, bool $expected): void
    {
        $observer = new MethodAvailability($this->createHelper(self::GENERAL + self::CARD, $storeValues));

        $this->assertSame($expected, $this->dispatch($observer, 'colibrix_apm', true, 2));
        $this->assertFalse($this->dispatch($observer, 'colibrix_apm', true, 1));
    }

    private function dispatch(MethodAvailability $observer, string $code, bool $isAvailable, int $storeId = 1): bool
    {
        $method = $this->createMock(MethodInterface::class);
        $method->method('getCode')->willReturn($code);
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getStoreId')->willReturn($storeId);
        $result = new DataObject(['is_available' => $isAvailable]);

        $observer->execute(new Observer(['event' => new Event([
            'method_instance' => $method,
            'quote' => $quote,
            'result' => $result,
        ])]));

        return (bool) $result->getData('is_available');
    }
}
