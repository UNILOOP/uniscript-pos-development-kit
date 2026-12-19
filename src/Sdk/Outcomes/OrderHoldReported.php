<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderHoldReported extends Outcome
{
    public function __construct(
        public string $externalOrderReference,
        public string $holdReasonCode,
        public bool $active = true,
        public ?string $receiptHandle = null,
        public ?string $attemptId = null,
        public ?string $eventId = null,
        public ?string $occurredAt = null,
    ) {}

    public function type(): string
    {
        return 'order.hold_reported';
    }

    public function payload(): array
    {
        $payload = [
            'external_order_reference' => $this->externalOrderReference,
            'hold_reason_code' => $this->holdReasonCode,
            'active' => $this->active,
        ];
        foreach ([
            'receipt_handle' => $this->receiptHandle,
            'attempt_id' => $this->attemptId,
            'event_id' => $this->eventId,
            'occurred_at' => $this->occurredAt,
        ] as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }
}
