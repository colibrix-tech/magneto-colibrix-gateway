<?php

namespace Colibrix\Gateway\Observer;

use Colibrix\Gateway\Helper\Data;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;

class MethodCredentialsWarning implements ObserverInterface
{
    private const METHOD_LABELS = [
        Data::METHOD_CARD => 'Card',
        Data::METHOD_APM => 'APM',
    ];

    private Data $helper;
    private ManagerInterface $messageManager;

    public function __construct(Data $helper, ManagerInterface $messageManager)
    {
        $this->helper = $helper;
        $this->messageManager = $messageManager;
    }

    public function execute(Observer $observer): void
    {
        $store = (string) $observer->getEvent()->getData('store');
        $storeId = $store === '' ? null : (int) $store;

        foreach (self::METHOD_LABELS as $method => $label) {
            if ($this->helper->isMethodActive($method, $storeId) && !$this->helper->hasMethodCredentials($method, $storeId)) {
                $this->messageManager->addWarningMessage(__(
                    '%1 is enabled, but its Project ID, API Key or Signature Key is empty. The method is not shown at checkout.',
                    $label
                ));
            }
        }
    }
}
