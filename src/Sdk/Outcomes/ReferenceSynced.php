<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class ReferenceSynced extends Outcome
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(
        public string $referenceKind,
        public array $items,
        public ?string $revision = null,
        public ?string $attemptId = null,
    ) {}

    public function type(): string
    {
        return 'reference.synced';
    }

    public function payload(): array
    {
        $payload = [
            'reference_kind' => $this->referenceKind,
            'items' => array_values($this->items),
        ];
        if ($this->revision !== null) {
            $payload['revision'] = $this->revision;
        }
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }

        return $payload;
    }
}
