<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderCancellationDenied extends Outcome
{
    public function __construct(
        public string $reasonCode = 'order.cancellation_denied',
        public ?string $externalOrderReference = null,
        public ?string $attemptId = null,
        public ?string $detail = null,
    ) {}

    public function type(): string
    {
        return 'order.cancellation_denied';
    }

    public function resultKind(): string
    {
        return 'validation_rejection';
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function payload(): array
    {
        $payload = ['cancelled' => false, 'reason_code' => $this->reasonCode];
        if ($this->externalOrderReference !== null) {
            $payload['external_order_reference'] = $this->externalOrderReference;
        }
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }
        if ($this->detail !== null) {
            $payload['detail'] = $this->detail;
        }

        return $payload;
    }
}
