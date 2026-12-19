<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class UiProjections extends Outcome
{
    /** @param list<array<string, mixed>> $projections */
    public function __construct(
        public array $projections,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>|null  $redactedPayload
     */
    public static function single(
        string $slotKey,
        string $subjectType,
        string $subjectId,
        array $blocks,
        int $routeVersion = 0,
        ?array $redactedPayload = null,
        ?int $ttlSeconds = null,
    ): self {
        $entry = [
            'slot_key' => $slotKey,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_version' => $routeVersion,
            'blocks' => array_values($blocks),
        ];
        if ($redactedPayload !== null) {
            $entry['redacted_payload'] = $redactedPayload;
        }
        if ($ttlSeconds !== null) {
            $entry['ttl_seconds'] = $ttlSeconds;
        }

        return new self([$entry]);
    }

    public function type(): string
    {
        return 'ui.projections';
    }

    public function payload(): array
    {
        return ['projections' => array_values($this->projections)];
    }
}
