<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use InvalidArgumentException;

final readonly class OrderStatusUpdated extends Outcome
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $externalOrderReference,
        public string $normalizedStatus,
        public ?string $vendorStatus = null,
        public string $scope = 'order',
        public ?string $prescriptionReference = null,
        public ?string $occurredAt = null,
        public ?string $receiptHandle = null,
        public ?string $attemptId = null,
        public ?string $eventId = null,
        public array $metadata = [],
    ) {
        if (! in_array($scope, ['order', 'prescription'], true)) {
            throw new InvalidArgumentException('invalid_status_scope');
        }
    }

    public function type(): string
    {
        return 'order.status_updated';
    }

    public function payload(): array
    {
        $payload = [
            'external_order_reference' => $this->externalOrderReference,
            'normalized_status' => $this->normalizedStatus,
            'scope' => $this->scope,
        ];
        if ($this->vendorStatus !== null) {
            $payload['vendor_status'] = $this->vendorStatus;
        }
        if ($this->prescriptionReference !== null) {
            $payload['prescription_reference'] = $this->prescriptionReference;
        }
        if ($this->occurredAt !== null) {
            $payload['occurred_at'] = $this->occurredAt;
        }
        if ($this->receiptHandle !== null) {
            $payload['receipt_handle'] = $this->receiptHandle;
        }
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }
        if ($this->eventId !== null) {
            $payload['event_id'] = $this->eventId;
        }
        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }
}
