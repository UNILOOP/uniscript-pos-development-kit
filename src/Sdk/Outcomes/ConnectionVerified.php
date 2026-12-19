<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class ConnectionVerified extends Outcome
{
    /**
     * @param  list<array<string, mixed>>  $permissions
     * @param  list<string>  $attemptIds
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public ?string $summary = null,
        public array $permissions = [],
        public array $attemptIds = [],
        public array $metadata = [],
    ) {}

    public function type(): string
    {
        return 'connection.verified';
    }

    public function payload(): array
    {
        $payload = ['verified' => true];
        if ($this->summary !== null) {
            $payload['summary'] = $this->summary;
        }
        if ($this->permissions !== []) {
            $payload['api_permissions'] = $this->permissions;
        }
        if ($this->attemptIds !== []) {
            $payload['attempt_ids'] = $this->attemptIds;
        }
        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }
}
