<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class WebhookAuthenticated extends Outcome
{
    public function __construct(
        public bool $authenticated,
        public string $reasonCode = 'webhook.authenticated',
        public ?string $challengeResponse = null,
        public ?string $challengeContentType = null,
    ) {}

    public function type(): string
    {
        return 'webhook.authenticated';
    }

    public function resultKind(): string
    {
        return $this->authenticated ? 'success' : 'validation_rejection';
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function payload(): array
    {
        $payload = [
            'authenticated' => $this->authenticated,
            'reason_code' => $this->reasonCode,
        ];
        if ($this->challengeResponse !== null) {
            $payload['challenge_response'] = $this->challengeResponse;
            if ($this->challengeContentType !== null) {
                $payload['challenge_content_type'] = $this->challengeContentType;
            }
        }

        return $payload;
    }
}
