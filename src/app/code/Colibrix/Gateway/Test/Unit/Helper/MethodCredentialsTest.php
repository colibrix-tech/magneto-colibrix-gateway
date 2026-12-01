<?php

namespace Colibrix\Gateway\Test\Unit\Helper;

use Colibrix\Gateway\Test\Unit\HelperFixture;
use PHPUnit\Framework\TestCase;

final class MethodCredentialsTest extends TestCase
{
    use HelperFixture;

    public function credentialCases(): array
    {
        $empty = ['project_id' => 0, 'api_key' => '', 'signature_key' => ''];

        return [
            'SCN-plugin-method-credentials-002-1 Update of a configured shop' => [
                self::GENERAL + self::CARD,
                ['project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'],
                $empty,
            ],
            'SCN-plugin-method-credentials-002-2 Update of a shop without credentials' => [
                self::GENERAL,
                $empty,
                $empty,
            ],
            'SCN-plugin-method-credentials-005-4 Save with whitespace around a value' => [
                self::GENERAL + self::CARD + ['payment/colibrix_apm/project_id' => ' 202 ', 'payment/colibrix_apm/api_key' => '  apm-api-key  ', 'payment/colibrix_apm/signature_key' => "apm-sig-key\n"],
                ['project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'],
                ['project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key'],
            ],
        ];
    }

    /**
     * @dataProvider credentialCases
     */
    public function testMethodCredentials(array $config, array $expectedCard, array $expectedApm): void
    {
        $helper = $this->createHelper($config);

        $this->assertSame($expectedCard, $helper->getMethodCredentials('card'));
        $this->assertSame($expectedApm, $helper->getMethodCredentials('apm'));
    }

    public function noCopyCases(): array
    {
        return [
            'SCN-plugin-method-credentials-002-3 No copy into the APM fields' => [self::GENERAL + self::CARD],
        ];
    }

    /**
     * @dataProvider noCopyCases
     */
    public function testNoCopyIntoTheApmFields(array $config): void
    {
        $helper = $this->createHelper($config);

        $apm = $helper->getMethodCredentials('apm');

        $this->assertNotContains('card-api-key', $apm);
        $this->assertNotContains('card-sig-key', $apm);
        $this->assertNotSame(101, $apm['project_id']);
        $this->assertFalse($helper->hasMethodCredentials('apm'));
        $this->assertTrue($helper->hasMethodCredentials('card'));
    }

    public function testUnknownMethodHasNoCredentials(): void
    {
        $helper = $this->createHelper(self::GENERAL + self::CARD + self::APM);

        $this->assertSame(['project_id' => 0, 'api_key' => '', 'signature_key' => ''], $helper->getMethodCredentials('checkmo'));
        $this->assertFalse($helper->hasMethodCredentials('checkmo'));
    }

    public function testMethodByPaymentCode(): void
    {
        $helper = $this->createHelper([]);

        $this->assertSame('card', $helper->getMethodByPaymentCode('colibrix_card'));
        $this->assertSame('apm', $helper->getMethodByPaymentCode('colibrix_apm'));
        $this->assertSame('', $helper->getMethodByPaymentCode('checkmo'));
    }
}
