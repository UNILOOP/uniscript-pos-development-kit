<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class UiRenderEvent extends Event
{
    public function slot(): ?string
    {
        $slot = $this->invocation()->envelope['slot'] ?? $this->get('slot');

        return is_string($slot) && $slot !== '' ? $slot : null;
    }

    /** @return list<string> */
    public function slots(): array
    {
        $slots = $this->invocation()->envelope['slots'] ?? $this->get('slots');
        if (is_array($slots) && $slots !== []) {
            return array_values(array_map(strval(...), $slots));
        }
        $single = $this->slot();

        return $single !== null ? [$single] : [];
    }

    public function subjectType(): ?string
    {
        $type = $this->get('subject_type');

        return is_string($type) && $type !== '' ? $type : null;
    }

    public function subjectId(): ?string
    {
        $id = $this->get('subject_id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        $context = $this->get('context');

        return is_array($context) ? $context : [];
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
}
