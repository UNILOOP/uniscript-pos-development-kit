<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderShipmentUpdated extends Outcome
{
    public function __construct(
        public string $externalOrderReference,
        public ?string $trackingNumber = null,
        public ?string $carrier = null,
        public ?string $status = null,
        public ?string $shippedAt = null,
        public ?string $deliveredAt = null,
        public ?string $prescriptionReference = null,
        public ?string $receiptHandle = null,
        public ?string $attemptId = null,
        public ?string $eventId = null,
    ) {}

    public function type(): string
    {
        return 'order.shipment_updated';
    }

    public function payload(): array
    {
        $payload = ['external_order_reference' => $this->externalOrderReference];
        foreach ([
            'tracking_number' => $this->trackingNumber,
            'carrier' => $this->carrier,
            'status' => $this->status,
            'shipped_at' => $this->shippedAt,
            'delivered_at' => $this->deliveredAt,
            'prescription_reference' => $this->prescriptionReference,
            'receipt_handle' => $this->receiptHandle,
            'attempt_id' => $this->attemptId,
            'event_id' => $this->eventId,
        ] as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }
}
