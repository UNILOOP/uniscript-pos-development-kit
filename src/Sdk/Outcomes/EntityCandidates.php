<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use InvalidArgumentException;

final readonly class EntityCandidates extends Outcome
{
    /** @param list<array<string, mixed>> $candidates */
    public function __construct(
        public string $entityKind,
        public array $candidates,
        public ?string $nextCursor = null,
        public ?string $attemptId = null,
    ) {
        if (! in_array($entityKind, ['patient', 'prescriber'], true)) {
            throw new InvalidArgumentException('invalid_entity_kind');
        }
    }

    public function type(): string
    {
        return 'entity.candidates';
    }

    public function payload(): array
    {
        $payload = [
            'entity_kind' => $this->entityKind,
            'candidates' => $this->candidates,
        ];
        if ($this->nextCursor !== null) {
            $payload['next_cursor'] = $this->nextCursor;
        }
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }

        return $payload;
    }
}
