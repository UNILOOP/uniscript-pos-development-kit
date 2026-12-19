<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

use UniScript\Integration\Services;

final readonly class StorageClient
{
    public function __construct(private Services $services) {}

    /** @return array{revision: int, value: mixed}|null */
    public function get(string $key): ?array
    {
        $response = $this->services->request('storage', 'get', ['key' => $key]);

        return is_array($response['record'] ?? null) ? $response['record'] : null;
    }

    public function getValue(string $key, mixed $default = null): mixed
    {
        $record = $this->get($key);

        return $record === null ? $default : ($record['value'] ?? $default);
    }

    /** @return array{revision: int, value: mixed} */
    public function put(string $key, mixed $value, ?int $expectedRevision = null): array
    {
        $args = ['key' => $key, 'value' => $value];
        if ($expectedRevision !== null) {
            $args['expected_revision'] = $expectedRevision;
        }

        return $this->services->request('storage', 'put', $args);
    }

    public function delete(string $key, ?int $expectedRevision = null): bool
    {
        $args = ['key' => $key];
        if ($expectedRevision !== null) {
            $args['expected_revision'] = $expectedRevision;
        }
        $response = $this->services->request('storage', 'delete', $args);

        return (bool) ($response['deleted'] ?? true);
    }
}
