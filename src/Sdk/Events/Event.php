<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

use UniScript\Integration\Invocation;

readonly class Event
{
    public function __construct(
        private Invocation $invocation,
    ) {}

    public function name(): string
    {
        return $this->invocation->event();
    }

    /** @return array<string, mixed> */
    public function input(): array
    {
        return $this->invocation->input();
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $cursor = $this->invocation->input();
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    public function config(?string $key = null, mixed $default = null): mixed
    {
        $config = $this->invocation->envelope['config'] ?? ($this->invocation->input()['config'] ?? []);
        if (! is_array($config)) {
            $config = [];
        }
        if ($key === null) {
            return $config;
        }

        return array_key_exists($key, $config) ? $config[$key] : $default;
    }

    public function senderOverride(?string $key = null, mixed $default = null): mixed
    {
        $override = $this->invocation->envelope['sender_override'] ?? ($this->invocation->input()['sender_override'] ?? null);
        if (! is_array($override)) {
            return $key === null ? null : $default;
        }
        if ($key === null) {
            return $override;
        }

        return array_key_exists($key, $override) ? $override[$key] : $default;
    }

    public function environment(): string
    {
        return $this->invocation->envelope['environment'];
    }

    public function idempotencyKey(): string
    {
        return $this->invocation->idempotencyKey();
    }

    public function invocation(): Invocation
    {
        return $this->invocation;
    }
}
