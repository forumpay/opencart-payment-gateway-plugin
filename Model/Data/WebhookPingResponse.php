<?php

namespace ForumPay\PaymentGateway\OpenCartExtension\Model\Data;

class WebhookPingResponse
{
    /**
     * @var string
     */
    private string $status;

    /**
     * @var float
     */
    private float $duration;

    /**
     * @var string
     */
    private string $webhookUrl;

    /**
     * @var int|null
     */
    private ?int $responseCode;

    /**
     * @var string|null
     */
    private ?string $responseBody;

    public function __construct(
        string $status,
        float $duration,
        string $webhookUrl,
        ?int $responseCode,
        ?string $responseBody
    ) {
        $this->status = $status;
        $this->duration = $duration;
        $this->webhookUrl = $webhookUrl;
        $this->responseCode = $responseCode;
        $this->responseBody = $responseBody;
    }

    /**
     * Build a webhook ping DTO from the API webhook result.
     *
     * @param array|null $result
     * @return self|null
     */
    public static function fromArray(?array $result): ?self
    {
        if (!$result) {
            return null;
        }

        $responseBody = $result['response_body'] ?? null;
        if ($responseBody !== null && $responseBody !== '') {
            $decoded = json_decode($responseBody);
            if (is_object($decoded) && isset($decoded->message) && is_string($decoded->message)) {
                $responseBody = $decoded->message;
            }
        }

        return new self(
            $result['status'] ?? 'unknown',
            $result['duration'] ?? 0,
            $result['webhook_url'] ?? '',
            $result['response_code'] ?? null,
            $responseBody
        );
    }

    /**
     * Derive webhook success flag and DTO from a ping API webhook result.
     *
     * @param array|null $result
     * @param string $expectedBody
     * @return array{0: string|null, 1: self|null}
     */
    public static function resolveFromPingResult(?array $result, string $expectedBody): array
    {
        $webhookPing = self::fromArray($result);
        $webhookSuccess = $webhookPing
            ? $webhookPing->resolveSuccess($expectedBody)
            : null;

        return [$webhookSuccess, $webhookPing];
    }

    /**
     * @return string|null
     */
    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    /**
     * Compare this ping against the expected response body.
     *
     * @param string $expectedBody
     * @return string
     */
    public function resolveSuccess(string $expectedBody): string
    {
        return $this->status === 'ok'
            && hash_equals($expectedBody, (string) $this->responseBody)
            ? 'OK'
            : 'FAILED';
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'duration' => $this->duration,
            'webhookUrl' => $this->webhookUrl,
            'responseCode' => $this->responseCode,
            'responseBody' => $this->responseBody,
        ];
    }
}
