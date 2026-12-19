<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Testing;

use RuntimeException;
use UniScript\Integration\Result;

final readonly class TestResult
{
    public function __construct(
        private Result $result,
    ) {}

    public function result(): Result
    {
        return $this->result;
    }

    public function kind(): string
    {
        return $this->result->kind;
    }

    public function reasonCode(): string
    {
        return $this->result->reasonCode;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->result->data;
    }

    /** @return list<array<string, mixed>> */
    public function fieldErrors(): array
    {
        return $this->result->fieldErrors;
    }

    /** @return array<string, mixed> */
    public function recovery(): array
    {
        return $this->result->recovery;
    }

    /** @return list<array{type: string, payload: array<string, mixed>}> */
    public function outcomes(): array
    {
        return $this->result->outcomes;
    }

    /** @return list<array{type: string, payload: array<string, mixed>}> */
    public function outcomesOfType(string $type): array
    {
        return array_values(array_filter(
            $this->result->outcomes,
            static fn (array $outcome): bool => ($outcome['type'] ?? null) === $type,
        ));
    }

    /** @return array<string, mixed>|null */
    public function firstOutcome(string $type): ?array
    {
        $matches = $this->outcomesOfType($type);

        return $matches[0]['payload'] ?? null;
    }

    public function hasOutcome(string $type): bool
    {
        return $this->outcomesOfType($type) !== [];
    }

    public function assertSucceeded(): self
    {
        if (! in_array($this->result->kind, ['success', 'remote_acceptance'], true)) {
            throw new RuntimeException('Expected succeeded/remote_acceptance result, got '.$this->result->kind.' ('.$this->result->reasonCode.')');
        }

        return $this;
    }

    public function assertKind(string $expectedKind): self
    {
        if ($this->result->kind !== $expectedKind) {
            throw new RuntimeException('Expected result kind '.$expectedKind.', got '.$this->result->kind.' ('.$this->result->reasonCode.')');
        }

        return $this;
    }

    public function assertReasonCode(string $expectedReasonCode): self
    {
        if ($this->result->reasonCode !== $expectedReasonCode) {
            throw new RuntimeException('Expected reason_code '.$expectedReasonCode.', got '.$this->result->reasonCode);
        }

        return $this;
    }

    public function assertOutcomeEmitted(string $type, ?callable $matcher = null): self
    {
        $matches = $this->outcomesOfType($type);
        if ($matches === []) {
            throw new RuntimeException('Expected outcome "'.$type.'" was not emitted. Emitted: '.implode(', ', array_column($this->result->outcomes, 'type')));
        }
        if ($matcher !== null) {
            $matched = false;
            foreach ($matches as $outcome) {
                if ($matcher($outcome['payload']) === true) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                throw new RuntimeException('Outcome "'.$type.'" was emitted, but none matched the provided assertion callback.');
            }
        }

        return $this;
    }

    public function assertNoOutcomeEmitted(string $type): self
    {
        if ($this->hasOutcome($type)) {
            throw new RuntimeException('Unexpected outcome "'.$type.'" was emitted.');
        }

        return $this;
    }

    public function assertOutcomeCount(int $expected): self
    {
        $actual = count($this->result->outcomes);
        if ($actual !== $expected) {
            throw new RuntimeException('Expected '.$expected.' emitted outcomes, got '.$actual);
        }

        return $this;
    }

    public function assertFieldError(string $path, ?string $reasonCode = null): self
    {
        foreach ($this->result->fieldErrors as $error) {
            if (($error['path'] ?? null) === $path && ($reasonCode === null || ($error['reason_code'] ?? null) === $reasonCode)) {
                return $this;
            }
        }

        throw new RuntimeException('Expected field error on "'.$path.'"'.($reasonCode !== null ? ' ('.$reasonCode.')' : '').' not found.');
    }
}
