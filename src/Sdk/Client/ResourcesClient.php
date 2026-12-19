<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

use UniScript\Integration\Services;

final readonly class ResourcesClient
{
    public function __construct(private Services $services) {}

    /** @return array<string, mixed>|null */
    public function order(string $orderHandle): ?array
    {
        $response = $this->services->request('resources', 'read', ['resource' => 'order', 'handle' => $orderHandle]);

        return is_array($response['record'] ?? null) ? $response['record'] : null;
    }

    /** @return array<string, mixed>|null */
    public function patient(string $patientHandle): ?array
    {
        $response = $this->services->request('resources', 'read', ['resource' => 'patient', 'handle' => $patientHandle]);

        return is_array($response['record'] ?? null) ? $response['record'] : null;
    }

    /** @return array<string, mixed>|null */
    public function prescriber(string $prescriberHandle): ?array
    {
        $response = $this->services->request('resources', 'read', ['resource' => 'prescriber', 'handle' => $prescriberHandle]);

        return is_array($response['record'] ?? null) ? $response['record'] : null;
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return list<array<string, mixed>>
     */
    public function references(array $filter = []): array
    {
        $response = $this->services->request('resources', 'read', ['resource' => 'references', 'filter' => $filter]);

        return is_array($response['records'] ?? null) ? array_values($response['records']) : [];
    }

    /** @return array{records: list<array<string, mixed>>, next_cursor: ?string} */
    public function openOrders(?string $cursor = null, int $limit = 50): array
    {
        $args = ['resource' => 'open_orders', 'limit' => max(1, min($limit, 200))];
        if ($cursor !== null) {
            $args['cursor'] = $cursor;
        }
        $response = $this->services->request('resources', 'read', $args);

        return [
            'records' => is_array($response['records'] ?? null) ? array_values($response['records']) : [],
            'next_cursor' => is_string($response['next_cursor'] ?? null) ? $response['next_cursor'] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function mapping(string $key, ?string $reference = null): ?array
    {
        $args = ['resource' => 'mapping', 'key' => $key];
        if ($reference !== null) {
            $args['reference'] = $reference;
        }
        $response = $this->services->request('resources', 'read', $args);

        return is_array($response['record'] ?? null) ? $response['record'] : null;
    }

    /** @return array{records: list<array<string, mixed>>, next_cursor: ?string} */
    public function catalog(?string $after = null, int $limit = 100): array
    {
        $args = ['resource' => 'catalog', 'limit' => max(1, min($limit, 500))];
        if ($after !== null) {
            $args['after'] = $after;
        }
        $response = $this->services->request('resources', 'read', $args);

        return [
            'records' => is_array($response['records'] ?? null) ? array_values($response['records']) : [],
            'next_cursor' => is_string($response['next_cursor'] ?? null) ? $response['next_cursor'] : null,
        ];
    }
}
