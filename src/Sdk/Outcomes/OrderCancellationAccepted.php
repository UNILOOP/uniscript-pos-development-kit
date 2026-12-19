<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderCancellationAccepted extends Outcome
{
    /**
     * @param  list<string>  $cancelledPrescriptions
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $externalOrderReference,
        public string $attemptId,
        public array $cancelledPrescriptions = [],
        public array $metadata = [],
    ) {}

    public function type(): string
    {
        return 'order.cancellation_accepted';
    }

    public function payload(): array
    {
        $payload = [
            'external_order_reference' => $this->externalOrderReference,
            'attempt_id' => $this->attemptId,
            'cancelled' => true,
        ];
        if ($this->cancelledPrescriptions !== []) {
            $payload['cancelled_prescriptions'] = $this->cancelledPrescriptions;
        }
        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }
}
