<?php

namespace Colibrix\Gateway\Block;

use Magento\Framework\View\Element\Template;

class Message extends Template
{
    public function getMessage(): string
    {
        return (string) $this->getData('message');
    }

    public function isError(): bool
    {
        return (bool) $this->getData('is_error');
    }
}
