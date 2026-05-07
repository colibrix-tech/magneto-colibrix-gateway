<?php

namespace Colibrix\Gateway\Model\Ui;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\UrlInterface;
use Magento\Payment\Helper\Data as PaymentHelper;
use Colibrix\Gateway\Model\Method\Apm;
use Colibrix\Gateway\Model\Method\Card;

class ConfigProvider implements ConfigProviderInterface
{
    private PaymentHelper $paymentHelper;
    private UrlInterface $urlBuilder;

    public function __construct(
        PaymentHelper $paymentHelper,
        UrlInterface $urlBuilder
    ) {
        $this->paymentHelper = $paymentHelper;
        $this->urlBuilder = $urlBuilder;
    }

    public function getConfig(): array
    {
        return [
            'payment' => [
                Card::CODE => $this->buildMethodConfig(Card::CODE, 'card'),
                Apm::CODE => $this->buildMethodConfig(Apm::CODE, 'apm'),
            ],
        ];
    }

    private function buildMethodConfig(string $code, string $method): array
    {
        $instance = $this->paymentHelper->getMethodInstance($code);

        return [
            'title' => (string) $instance->getTitle(),
            'description' => (string) $instance->getConfigData('description'),
            'startUrl' => $this->urlBuilder->getUrl('colibrix/payment/start', ['_secure' => true, 'method' => $method]),
        ];
    }
}
