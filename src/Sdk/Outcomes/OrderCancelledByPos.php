<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderCancelledByPos extends Outcome
{
    public function __construct(
        public string $externalOrderReference,
        public string $reasonCode = 'order.cancelled_by_pos',
        public ?string $receiptHandle = null,
        public ?string $attemptId = null,
        public ?string $eventId = null,
        public ?string $prescriptionReference = null,
        public ?string $occurredAt = null,
    ) {}

    public function type(): string
    {
        return 'order.cancelled_by_pos';
    }

    public function payload(): array
    {
        $payload = [
            'external_order_reference' => $this->externalOrderReference,
            'reason_code' => $this->reasonCode,
        ];
        foreach ([
            'receipt_handle' => $this->receiptHandle,
            'attempt_id' => $this->attemptId,
            'event_id' => $this->eventId,
            'prescription_reference' => $this->prescriptionReference,
            'occurred_at' => $this->occurredAt,
        ] as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }
}
