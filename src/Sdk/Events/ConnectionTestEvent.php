<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class ConnectionTestEvent extends Event
{
    public function mode(): string
    {
        $mode = $this->get('mode');

        return is_string($mode) && $mode !== '' ? $mode : 'live';
    }

    public function includePermissions(): bool
    {
        return (bool) $this->get('include_permissions', true);
    }
}
