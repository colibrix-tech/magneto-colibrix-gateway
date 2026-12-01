<?php

namespace Colibrix\Gateway\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

final class SystemConfigTest extends TestCase
{
    private const CREDENTIAL_FIELDS = ['project_id', 'api_key', 'signature_key'];

    public function credentialFieldCases(): array
    {
        return [
            'SCN-plugin-method-credentials-001-1 Settings page after the update: Card section' => [
                'colibrix_card',
                [
                    'project_id' => ['Project ID', 'text', 'payment/colibrix_gateway/project_id'],
                    'api_key' => ['API Key', 'obscure', 'payment/colibrix_gateway/api_key'],
                    'signature_key' => ['Signature Key', 'obscure', 'payment/colibrix_gateway/signature_key'],
                ],
            ],
            'SCN-plugin-method-credentials-001-1 Settings page after the update: APM section' => [
                'colibrix_apm',
                [
                    'project_id' => ['Project ID', 'text', ''],
                    'api_key' => ['API Key', 'obscure', ''],
                    'signature_key' => ['Signature Key', 'obscure', ''],
                ],
            ],
        ];
    }

    /**
     * @dataProvider credentialFieldCases
     */
    public function testCredentialFields(string $groupId, array $expected): void
    {
        $group = $this->group($groupId);

        foreach ($expected as $fieldId => [$label, $type, $configPath]) {
            $field = $group->xpath("field[@id='$fieldId']")[0] ?? null;
            $this->assertNotNull($field, $fieldId);
            $this->assertSame($label, (string) $field->label);
            $this->assertSame($type, (string) $field['type']);
            $this->assertSame($configPath, (string) $field->config_path);
            if ($type === 'obscure') {
                $this->assertSame('Magento\Config\Model\Config\Backend\Encrypted', (string) $field->backend_model);
            }
        }
    }

    public function generalSectionCases(): array
    {
        return [
            'SCN-plugin-method-credentials-001-1 Settings page after the update: general section' => [
                ['api_base_url', 'test_mode', 'debug_mode'],
            ],
        ];
    }

    /**
     * @dataProvider generalSectionCases
     */
    public function testGeneralSectionHasNoCredentialField(array $expectedFields): void
    {
        $fieldIds = array_map(
            static fn (\SimpleXMLElement $field) => (string) $field['id'],
            $this->group('colibrix_gateway')->xpath('field')
        );

        $this->assertSame($expectedFields, $fieldIds);
        $this->assertSame([], array_intersect(self::CREDENTIAL_FIELDS, $fieldIds));
    }

    public function apmLabelCases(): array
    {
        return [
            'SCN-plugin-method-credentials-001-2 Label of the APM section' => ['Colibrix Gateway - APM'],
        ];
    }

    /**
     * @dataProvider apmLabelCases
     */
    public function testApmLabel(string $expectedLabel): void
    {
        $label = (string) $this->group('colibrix_apm')->label;

        $this->assertSame($expectedLabel, $label);
        $this->assertStringNotContainsString('Open Banking', $label);
    }

    private function group(string $groupId): \SimpleXMLElement
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/adminhtml/system.xml');
        $group = $xml->xpath("/config/system/section[@id='payment']/group[@id='$groupId']")[0] ?? null;
        $this->assertNotNull($group, $groupId);

        return $group;
    }
}
