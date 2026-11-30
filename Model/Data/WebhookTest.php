<?php

namespace ForumPay\PaymentGateway\OpenCartExtension\Model\Data;

/**
 * Dto for webhook probe response
 */
class WebhookTest
{
    /**
     * @var string
     */
    private string $message;

    public function __construct(string $message)
    {
        $this->message = $message;
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        return [
            'message' => $this->message,
        ];
    }
}
