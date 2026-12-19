<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class ScheduleEvent extends Event
{
    public function scheduleKey(): string
    {
        $key = $this->invocation()->envelope['schedule_key'] ?? $this->get('schedule_key') ?? '';

        return is_string($key) ? $key : '';
    }

    public function scheduledAt(): ?string
    {
        $at = $this->get('scheduled_at');

        return is_string($at) && $at !== '' ? $at : null;
    }

    public function cursor(): ?string
    {
        $cursor = $this->get('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
