<?php

namespace Colibrix\Gateway\Controller\Payment;

use Colibrix\Gateway\Model\OrderStateManager;
use Colibrix\Gateway\Model\Repository;
use Colibrix\Gateway\Model\TokenManager;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;

class Complete extends Action
{
    private PageFactory $pageFactory;
    private RedirectFactory $redirectFactory;
    private OrderRepositoryInterface $orderRepository;
    private Repository $repository;
    private TokenManager $tokenManager;
    private OrderStateManager $orderStateManager;
    private CheckoutSession $checkoutSession;

    public function __construct(
        Context $context,
        PageFactory $pageFactory,
        RedirectFactory $redirectFactory,
        OrderRepositoryInterface $orderRepository,
        Repository $repository,
        TokenManager $tokenManager,
        OrderStateManager $orderStateManager,
        CheckoutSession $checkoutSession
    ) {
        parent::__construct($context);
        $this->pageFactory = $pageFactory;
        $this->redirectFactory = $redirectFactory;
        $this->orderRepository = $orderRepository;
        $this->repository = $repository;
        $this->tokenManager = $tokenManager;
        $this->orderStateManager = $orderStateManager;
        $this->checkoutSession = $checkoutSession;
    }

    public function execute(): ResultInterface
    {
        $encodedMessage = (string) $this->getRequest()->getParam('message');
        if ($encodedMessage !== '') {
            $expires = (int) $this->getRequest()->getParam('message_expires');
            $messageToken = (string) $this->getRequest()->getParam('message_token');
            $messageMethod = (string) $this->getRequest()->getParam('method');
            if ($this->tokenManager->isValidSignedErrorMessage($encodedMessage, $expires, $messageToken, $messageMethod)) {
                $decoded = base64_decode($encodedMessage, true);

                return $this->renderMessage(is_string($decoded) ? $decoded : (string) __('Payment failed.'), true);
            }

            return $this->renderMessage((string) __('Payment failed.'), true);
        }

        $incrementId = (string) $this->getRequest()->getParam('order');
        $method = (string) $this->getRequest()->getParam('method');
        $result = (string) $this->getRequest()->getParam('result');
        $expires = (int) $this->getRequest()->getParam('expires');
        $token = (string) $this->getRequest()->getParam('token');

        if ($incrementId === '' || !$this->isAllowedMethod($method)) {
            return $this->renderMessage($this->orderStateManager->buildReturnErrorMessage($result), true);
        }

        $order = $this->loadOrderByIncrementId($incrementId);
        if ($order === null) {
            return $this->renderMessage($this->orderStateManager->buildReturnErrorMessage($result), true);
        }

        if (!$this->tokenManager->isValidReturnRequest($order, $method, $expires, $token)) {
            return $this->renderMessage($this->orderStateManager->buildReturnErrorMessage($result), true);
        }

        if ($result !== 'success') {
            return $this->renderMessage($this->orderStateManager->buildReturnErrorMessage($result), true);
        }

        $this->checkoutSession->setLastQuoteId((int) $order->getQuoteId());
        $this->checkoutSession->setLastSuccessQuoteId((int) $order->getQuoteId());
        $this->checkoutSession->setLastOrderId((int) $order->getEntityId());
        $this->checkoutSession->setLastRealOrderId((string) $order->getIncrementId());

        /** @var Redirect $redirect */
        $redirect = $this->redirectFactory->create();
        $redirect->setPath('checkout/onepage/success');

        return $redirect;
    }

    private function renderMessage(string $message, bool $isError): Page
    {
        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->set(__('Payment status'));

        $block = $page->getLayout()->getBlock('colibrix.gateway.message');
        if ($block) {
            $block->setData('message', $message);
            $block->setData('is_error', $isError);
        }

        return $page;
    }

    private function loadOrderByIncrementId(string $incrementId): ?\Magento\Sales\Api\Data\OrderInterface
    {
        $connection = $this->repository->getConnection();
        $select = $connection->select()
            ->from($this->repository->getTable('sales_order'), ['entity_id'])
            ->where('increment_id = ?', $incrementId)
            ->limit(1);
        $orderId = (int) $connection->fetchOne($select);

        if ($orderId <= 0) {
            return null;
        }

        try {
            return $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $exception) {
            return null;
        }
    }

    private function isAllowedMethod(string $method): bool
    {
        return in_array($method, ['card', 'apm'], true);
    }
}
