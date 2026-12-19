<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use InvalidArgumentException;

final readonly class OrderAccepted extends Outcome
{
    /**
     * @param  array<string, string>  $prescriptionReferences  Map of line_key => external prescription ref
     * @param  list<string>  $transmittedDocuments  List of host doc_handles transmitted on the wire
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $externalOrderReference,
        public string $attemptId,
        public array $prescriptionReferences = [],
        public array $transmittedDocuments = [],
        public array $metadata = [],
    ) {
        if (trim($externalOrderReference) === '' || trim($attemptId) === '') {
            throw new InvalidArgumentException('order_accepted_requires_reference_and_attempt');
        }
    }

    public function type(): string
    {
        return 'order.accepted';
    }

    public function resultKind(): string
    {
        return 'remote_acceptance';
    }

    public function payload(): array
    {
        $payload = [
            'external_order_reference' => $this->externalOrderReference,
            'attempt_id' => $this->attemptId,
        ];
        if ($this->prescriptionReferences !== []) {
            $payload['prescription_references'] = $this->prescriptionReferences;
        }
        if ($this->transmittedDocuments !== []) {
            $payload['transmitted_documents'] = $this->transmittedDocuments;
        }
        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }
}
