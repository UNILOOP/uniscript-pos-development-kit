<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use InvalidArgumentException;

final readonly class EntityLinked extends Outcome
{
    public const array KINDS = ['patient', 'prescriber', 'order', 'prescription', 'document', 'shipment'];

    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $entityKind,
        public string $entityHandle,
        public string $externalReference,
        public ?string $attemptId = null,
        public ?string $displaySummary = null,
        public array $metadata = [],
    ) {
        if (! in_array($entityKind, self::KINDS, true)) {
            throw new InvalidArgumentException('invalid_entity_kind');
        }
        if (trim($entityHandle) === '' || trim($externalReference) === '') {
            throw new InvalidArgumentException('entity_linked_requires_handles');
        }
    }

    public static function patient(string $patientHandle, string $externalReference, ?string $attemptId = null, ?string $displaySummary = null, array $metadata = []): self
    {
        return new self('patient', $patientHandle, $externalReference, $attemptId, $displaySummary, $metadata);
    }

    public static function prescriber(string $prescriberHandle, string $externalReference, ?string $attemptId = null, ?string $displaySummary = null, array $metadata = []): self
    {
        return new self('prescriber', $prescriberHandle, $externalReference, $attemptId, $displaySummary, $metadata);
    }

    public function type(): string
    {
        return 'entity.linked';
    }

    public function payload(): array
    {
        $payload = [
            'entity_kind' => $this->entityKind,
            'entity_handle' => $this->entityHandle,
            'external_reference' => $this->externalReference,
        ];
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }
        if ($this->displaySummary !== null) {
            $payload['display_summary'] = $this->displaySummary;
        }
        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }
}
