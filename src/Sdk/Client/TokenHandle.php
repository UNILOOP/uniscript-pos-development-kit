<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

use Stringable;

final readonly class TokenHandle implements Stringable
{
    public function __construct(
        public string $handle,
        public ?string $expiresAt = null,
        public bool $cached = false,
    ) {}

    public function handle(): string
    {
        return $this->handle;
    }

    public function placeholder(): string
    {
        return '{{token:'.$this->handle.'}}';
    }

    /** Another value the host kept from the same sign-in answer, asked for with `values`. */
    public function valuePlaceholder(string $name): string
    {
        return '{{token:'.$this->handle.'.'.$name.'}}';
    }

    public function expiresAt(): ?string
    {
        return $this->expiresAt;
    }

    public function cached(): bool
    {
        return $this->cached;
    }

    public function __toString(): string
    {
        return $this->placeholder();
    }
}
