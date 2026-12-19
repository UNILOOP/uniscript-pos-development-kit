<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class CatalogSyncEvent extends Event
{
    public function cursor(): ?string
    {
        $cursor = $this->get('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    public function limit(): int
    {
        $limit = $this->get('limit', 100);

        return is_int($limit) && $limit > 0 ? min($limit, 500) : 100;
    }

    public function query(): ?string
    {
        $query = $this->get('query');

        return is_string($query) && trim($query) !== '' ? trim($query) : null;
    }

    /** @return list<array<string, mixed>> */
    public function records(): array
    {
        $records = $this->get('records');

        return is_array($records) ? array_values($records) : [];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $filters = $this->get('filters');

        return is_array($filters) ? $filters : [];
    }
}
