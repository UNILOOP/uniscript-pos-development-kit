<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class CatalogPageSynced extends Outcome
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
        public bool $hasMore = false,
        public ?int $totalCount = null,
        public ?string $attemptId = null,
    ) {}

    public function type(): string
    {
        return 'catalog.page_synced';
    }

    public function payload(): array
    {
        $payload = [
            'items' => array_values($this->items),
            'has_more' => $this->hasMore,
        ];
        if ($this->nextCursor !== null) {
            $payload['next_cursor'] = $this->nextCursor;
        }
        if ($this->totalCount !== null) {
            $payload['total_count'] = $this->totalCount;
        }
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }

        return $payload;
    }
}
