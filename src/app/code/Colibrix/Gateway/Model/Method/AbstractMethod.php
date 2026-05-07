<?php

namespace Colibrix\Gateway\Model\Method;

use Magento\Payment\Model\Method\AbstractMethod as MagentoAbstractMethod;
use Magento\Sales\Model\Order;

abstract class AbstractMethod extends MagentoAbstractMethod
{
    protected $_isGateway = true;
    protected $_isInitializeNeeded = true;
    protected $_canAuthorize = false;
    protected $_canCapture = false;
    protected $_canRefund = false;
    protected $_canRefundInvoicePartial = false;
    protected $_canUseInternal = false;
    protected $_canUseCheckout = true;

    public function initialize($paymentAction, $stateObject)
    {
        $stateObject->setState(Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus(Order::STATE_PENDING_PAYMENT);
        $stateObject->setIsNotified(false);

        return $this;
    }

}
