<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class UiBlocks extends Outcome
{
    /**
     * @param  list<array<string, mixed>>  $blocks  Single-slot Tier 1 UI blocks
     * @param  array<string, array<int|string, mixed>>  $slots  Multi-slot batched payloads (block lists or sender.order.fulfillment allowlist)
     * @param  array<string, mixed>|null  $structuredPayload  Single-slot strict structured payload (e.g. sender.order.fulfillment)
     */
    public function __construct(
        public array $blocks = [],
        public array $slots = [],
        public ?int $ttlSeconds = null,
        public ?array $structuredPayload = null,
    ) {}

    /** @param array<string, array<int|string, mixed>> $slots */
    public static function forSlots(array $slots, ?int $ttlSeconds = null): self
    {
        return new self([], $slots, $ttlSeconds);
    }

    /** @param array<string, mixed> $payload */
    public static function structured(array $payload, ?int $ttlSeconds = null): self
    {
        return new self([], [], $ttlSeconds, $payload);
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
        } elseif ($this->structuredPayload !== null) {
            $payload['payload'] = $this->structuredPayload;
        } else {
            $payload['blocks'] = array_values($this->blocks);
        }
        if ($this->ttlSeconds !== null) {
            $payload['ttl_seconds'] = $this->ttlSeconds;
        }

        return $payload;
    }
}
