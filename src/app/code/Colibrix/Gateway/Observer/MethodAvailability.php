<?php

namespace Colibrix\Gateway\Observer;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class MethodAvailability implements ObserverInterface
{
    private Data $helper;

    public function __construct(Data $helper)
    {
        $this->helper = $helper;
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $result = $event->getData('result');
        $method = $this->helper->getMethodByPaymentCode((string) $event->getData('method_instance')->getCode());
        if ($method === '' || !$result->getData('is_available')) {
            return;
        }

        $quote = $event->getData('quote');
        $storeId = $quote ? (int) $quote->getStoreId() : null;
        if (!$this->helper->hasMethodCredentials($method, $storeId)) {
            $result->setData('is_available', false);
        }
    }
}
