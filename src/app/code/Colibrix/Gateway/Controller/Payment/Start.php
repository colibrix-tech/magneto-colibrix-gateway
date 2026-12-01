<?php

namespace Colibrix\Gateway\Controller\Payment;

use Colibrix\Gateway\Helper\Data;
use Colibrix\Gateway\Model\TokenManager;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;

class Start extends Action
{
    private CheckoutSession $checkoutSession;
    private TokenManager $tokenManager;
    private Data $helper;

    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        RedirectFactory $resultRedirectFactory,
        TokenManager $tokenManager,
        Data $helper
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->tokenManager = $tokenManager;
        $this->helper = $helper;
    }

    public function execute(): Redirect
    {
        $method = (string) $this->getRequest()->getParam('method');
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order || !$order->getEntityId() || !$this->isAllowedMethod($method) || !$this->helper->hasMethodCredentials($method, (int) $order->getStoreId())) {
            return $this->redirectToCart((string) __('Unable to initialize payment.'));
        }

        try {
            $requestData = $this->tokenManager->createCheckoutRequestData($order, $method);
        } catch (\Exception $exception) {
            $this->helper->log('error', 'Unable to persist checkout token.', [
                'order_id' => (int) $order->getEntityId(),
                'method' => $method,
            ]);

            return $this->redirectToCart((string) __('Unable to initialize payment.'));
        }

        /** @var Redirect $result */
        $result = $this->resultRedirectFactory->create();
        $result->setUrl($this->_url->getUrl('colibrix/payment/redirect', [
            '_secure' => true,
            'order' => $order->getIncrementId(),
            'method' => $method,
            'expires' => $requestData['expires'],
            'nonce' => $requestData['nonce'],
            'token' => $requestData['token'],
        ]));

        return $result;
    }

    private function redirectToCart(string $message): Redirect
    {
        $this->messageManager->addErrorMessage($message);
        $result = $this->resultRedirectFactory->create();
        $result->setPath('checkout/cart');

        return $result;
    }

    private function isAllowedMethod(string $method): bool
    {
        return in_array($method, ['card', 'apm'], true);
    }
}
