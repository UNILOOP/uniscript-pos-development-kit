<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class ActionEvent extends Event
{
    public function actionKey(): string
    {
        $key = $this->invocation()->envelope['action_key'] ?? $this->get('action_key') ?? '';

        return is_string($key) ? $key : '';
    }

    public function slot(): ?string
    {
        $slot = $this->invocation()->envelope['slot'] ?? $this->get('slot');

        return is_string($slot) && $slot !== '' ? $slot : null;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $payload = $this->get('payload');

        return is_array($payload) ? $payload : [];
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

    /** @return list<string> */
    public function selectedIds(): array
    {
        $ids = $this->get('selected_ids');

        return is_array($ids) ? array_values(array_map(strval(...), $ids)) : [];
    }

    /** @return list<array<string, mixed>> */
    public function documents(): array
    {
        $docs = $this->get('documents');

        return is_array($docs) ? array_values($docs) : [];
    }

    /** @return list<string> */
    public function actorPermissions(): array
    {
        $perms = $this->invocation()->envelope['actor_permissions'] ?? $this->get('actor_permissions');

        return is_array($perms) ? array_values(array_map(strval(...), $perms)) : [];
    }
}
