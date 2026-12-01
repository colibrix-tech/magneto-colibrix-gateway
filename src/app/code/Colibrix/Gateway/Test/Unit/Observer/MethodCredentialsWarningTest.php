<?php

namespace Colibrix\Gateway\Test\Unit\Observer;

use Colibrix\Gateway\Observer\MethodCredentialsWarning;
use Colibrix\Gateway\Test\Unit\HelperFixture;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;

final class MethodCredentialsWarningTest extends TestCase
{
    use HelperFixture;

    private const CARD_ACTIVE = ['payment/colibrix_card/active' => '1'];
    private const APM_ACTIVE = ['payment/colibrix_apm/active' => '1'];

    public function warningCases(): array
    {
        return [
            'SCN-plugin-method-credentials-015-1 Save after the update with APM enabled' => [
                self::GENERAL + self::CARD + self::CARD_ACTIVE + self::APM_ACTIVE,
                ['APM is enabled, but its Project ID, API Key or Signature Key is empty. The method is not shown at checkout.'],
            ],
            'SCN-plugin-method-credentials-015-2 Save with APM disabled' => [
                self::GENERAL + self::CARD + self::CARD_ACTIVE,
                [],
            ],
            'SCN-plugin-method-credentials-015-3 Save with both methods complete' => [
                self::GENERAL + self::CARD + self::APM + self::CARD_ACTIVE + self::APM_ACTIVE,
                [],
            ],
            'Card enabled with empty Card method credentials' => [
                self::GENERAL + self::CARD_ACTIVE,
                ['Card is enabled, but its Project ID, API Key or Signature Key is empty. The method is not shown at checkout.'],
            ],
        ];
    }

    /**
     * @dataProvider warningCases
     */
    public function testWarning(array $config, array $expectedWarnings): void
    {
        $warnings = [];
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->method('addWarningMessage')->willReturnCallback(function ($message) use (&$warnings, $messageManager) {
            $warnings[] = (string) $message;

            return $messageManager;
        });

        (new MethodCredentialsWarning($this->createHelper($config), $messageManager))->execute(
            new Observer(['event' => new Event(['website' => '', 'store' => ''])])
        );

        $this->assertSame($expectedWarnings, $warnings);
    }

    public function testReadsTheSavedStoreScope(): void
    {
        $warnings = [];
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->method('addWarningMessage')->willReturnCallback(function ($message) use (&$warnings, $messageManager) {
            $warnings[] = (string) $message;

            return $messageManager;
        });
        $helper = $this->createHelper(self::GENERAL + self::CARD + self::CARD_ACTIVE, [2 => self::APM_ACTIVE]);

        (new MethodCredentialsWarning($helper, $messageManager))->execute(
            new Observer(['event' => new Event(['website' => '1', 'store' => '2'])])
        );

        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('APM is enabled', $warnings[0]);
    }
}
