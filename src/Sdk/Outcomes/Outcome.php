<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use JsonSerializable;

abstract readonly class Outcome implements JsonSerializable
{
    abstract public function type(): string;

    /** @return array<string, mixed> */
    abstract public function payload(): array;

    public function resultKind(): string
    {
        return 'success';
    }

    public function reasonCode(): string
    {
        return $this->type();
    }

    /** @return list<array<string, mixed>> */
    public function fieldErrors(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function recovery(): array
    {
        return [];
    }

    /** @return array{type: string, payload: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'type' => $this->type(),
            'payload' => $this->payload(),
        ];
    }

    /** @return array{type: string, payload: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
