<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class UiBlocks extends Outcome
{
    /**
     * @param  list<array<string, mixed>>  $blocks  Single-slot blocks
     * @param  array<string, list<array<string, mixed>>>  $slots  Multi-slot batched blocks map
     */
    public function __construct(
        public array $blocks = [],
        public array $slots = [],
        public ?int $ttlSeconds = null,
    ) {}

    /** @param array<string, list<array<string, mixed>>> $slots */
    public static function forSlots(array $slots, ?int $ttlSeconds = null): self
    {
        return new self([], $slots, $ttlSeconds);
    }

    public function type(): string
    {
        return 'ui.blocks';
    }

    public function payload(): array
    {
        $payload = [];
        if ($this->slots !== []) {
            $payload['slots'] = $this->slots;
        } else {
            $payload['blocks'] = array_values($this->blocks);
        }
        if ($this->ttlSeconds !== null) {
            $payload['ttl_seconds'] = $this->ttlSeconds;
        }

        return $payload;
    }
}
