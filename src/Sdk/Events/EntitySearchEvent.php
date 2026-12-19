<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class EntitySearchEvent extends Event
{
    public function entityKind(): string
    {
        $kind = $this->get('entity_kind');

        return is_string($kind) && $kind !== '' ? $kind : 'patient';
    }

    public function query(): ?string
    {
        $query = $this->get('query');

        return is_string($query) && trim($query) !== '' ? trim($query) : null;
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $filters = $this->get('filters');

        return is_array($filters) ? $filters : [];
    }

    public function cursor(): ?string
    {
        $cursor = $this->get('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    public function limit(): int
    {
        $limit = $this->get('limit', 25);

        return is_int($limit) && $limit > 0 ? min($limit, 50) : 25;
    }

    /** @return array<string, mixed> */
    public function entity(): array
    {
        $entity = $this->get('entity');

        return is_array($entity) ? $entity : [];
    }

    public function entityHandle(): ?string
    {
        $handle = $this->get('entity_handle') ?? $this->get('entity.handle') ?? $this->get('entity.patient_handle');

        return is_string($handle) && $handle !== '' ? $handle : null;
    }
}
