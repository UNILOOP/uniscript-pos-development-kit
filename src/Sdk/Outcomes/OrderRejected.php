<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderRejected extends Outcome
{
    /**
     * @param  list<array<string, mixed>>  $fieldErrors
     * @param  array<string, mixed>  $recovery
     */
    public function __construct(
        public string $reasonCode = 'order.rejected',
        public array $fieldErrors = [],
        public bool $retryable = false,
        public array $recovery = [],
    ) {}

    public function type(): string
    {
        return 'order.rejected';
    }

    public function resultKind(): string
    {
        return 'validation_rejection';
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function fieldErrors(): array
    {
        return $this->fieldErrors;
    }

    public function recovery(): array
    {
        return $this->recovery;
    }

    public function payload(): array
    {
        return [
            'reason_code' => $this->reasonCode,
            'field_errors' => $this->fieldErrors,
            'retryable' => $this->retryable,
        ];
    }
}
