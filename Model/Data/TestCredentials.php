<?php

namespace ForumPay\PaymentGateway\OpenCartExtension\Model\Data;

/**
 * Dto for test-credentials response
 */
class TestCredentials
{
    /**
     * @var string
     */
    private string $message;

    /**
     * @var string|null
     */
    private ?string $webhookSuccess;

    /**
     * @var WebhookPingResponse|null
     */
    private ?WebhookPingResponse $webhookPingResponse;

    /**
     * Evaluated API key permissions status for OpenCart.
     *
     * @var string|null
     */
    private ?string $permissionsStatus;

    /**
     * Raw enabled capability names from the /me API response.
     *
     * @var array|null
     */
    private ?array $permissions;

    public function __construct(
        string $message,
        ?string $webhookSuccess = null,
        ?WebhookPingResponse $webhookPingResponse = null,
        ?string $permissionsStatus = null,
        ?array $permissions = null
    ) {
        $this->message = $message;
        $this->webhookSuccess = $webhookSuccess;
        $this->webhookPingResponse = $webhookPingResponse;
        $this->permissionsStatus = $permissionsStatus;
        $this->permissions = $permissions;
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        return [
            'message' => $this->message,
            'webhookSuccess' => $this->webhookSuccess,
            'webhookPingResponse' => $this->webhookPingResponse !== null
                ? $this->webhookPingResponse->toArray()
                : null,
            'permissionsStatus' => $this->permissionsStatus,
            'permissions' => $this->permissions,
        ];
    }

    /**
     * @return string
     */
    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * @return string|null
     */
    public function getPermissionsStatus(): ?string
    {
        return $this->permissionsStatus;
    }

    /**
     * @return array|null
     */
    public function getPermissions(): ?array
    {
        return $this->permissions;
    }
}
