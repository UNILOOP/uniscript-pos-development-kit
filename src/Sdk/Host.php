<?php

declare(strict_types=1);

namespace UniScript\PosSdk;

use UniScript\Integration\Invocation;
use UniScript\Integration\Services;
use UniScript\PosSdk\Client\CryptoClient;
use UniScript\PosSdk\Client\DocumentsClient;
use UniScript\PosSdk\Client\HttpClient;
use UniScript\PosSdk\Client\ResourcesClient;
use UniScript\PosSdk\Client\StorageClient;
use UniScript\PosSdk\Outcomes\Outcome;

final class Host
{
    private readonly HttpClient $http;

    private readonly CryptoClient $crypto;

    private readonly ResourcesClient $resources;

    private readonly StorageClient $storage;

    private readonly DocumentsClient $documents;

    /** @var list<Outcome> */
    private array $emitted = [];

    public function __construct(
        private readonly Invocation $invocation,
        private readonly Services $services,
        private readonly bool $emitOverWire = false,
    ) {
        $this->http = new HttpClient($services);
        $this->crypto = new CryptoClient($services);
        $this->resources = new ResourcesClient($services);
        $this->storage = new StorageClient($services);
        $this->documents = new DocumentsClient($services);
    }

    public function http(): HttpClient
    {
        return $this->http;
    }

    public function crypto(): CryptoClient
    {
        return $this->crypto;
    }

    public function resources(): ResourcesClient
    {
        return $this->resources;
    }

    public function storage(): StorageClient
    {
        return $this->storage;
    }

    public function documents(): DocumentsClient
    {
        return $this->documents;
    }

    /** Emit one or more standardized outcomes (collected into Protocol v2 Result and optionally forwarded via commands.emit). */
    public function emit(Outcome ...$outcomes): void
    {
        foreach ($outcomes as $outcome) {
            $this->emitted[] = $outcome;
        }
        if ($this->emitOverWire && $outcomes !== []) {
            $this->services->request('commands', 'emit', [
                'outcomes' => array_map(static fn (Outcome $o): array => $o->toArray(), $outcomes),
            ]);
        }
    }

    /** Immediately emit outcomes over the host `commands.emit` service channel and return the host reply. */
    public function emitImmediate(Outcome ...$outcomes): array
    {
        foreach ($outcomes as $outcome) {
            $this->emitted[] = $outcome;
        }

        return $this->services->request('commands', 'emit', [
            'outcomes' => array_map(static fn (Outcome $o): array => $o->toArray(), $outcomes),
        ]);
    }

    /** @return list<Outcome> */
    public function emittedOutcomes(): array
    {
        return $this->emitted;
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

    public function environment(): string
    {
        return $this->invocation->envelope['environment'];
    }

    public function connectionId(): string
    {
        return $this->invocation->envelope['connection_id'];
    }

    public function packageId(): string
    {
        return $this->invocation->envelope['package_id'];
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
