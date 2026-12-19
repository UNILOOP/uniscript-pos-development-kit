<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class ConnectionUnhealthy extends Outcome
{
    /**
     * @param  list<array<string, mixed>>  $permissions
     * @param  list<array<string, mixed>>  $fieldErrors
     * @param  array<string, mixed>  $recovery
     */
    public function __construct(
        public string $reasonCode = 'connection.unhealthy',
        public ?string $detail = null,
        public bool $retryable = true,
        public array $permissions = [],
        public array $fieldErrors = [],
        public array $recovery = [],
    ) {}

    public function type(): string
    {
        return 'connection.unhealthy';
    }

    public function resultKind(): string
    {
        return $this->fieldErrors !== [] ? 'validation_rejection' : ($this->retryable ? 'temporary_failure' : 'permanent_failure');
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
        if ($this->recovery !== []) {
            return $this->recovery;
        }

        return ['action' => $this->retryable ? 'retry' : 'fix_configuration'];
    }

    public function payload(): array
    {
        $payload = [
            'verified' => false,
            'reason_code' => $this->reasonCode,
            'retryable' => $this->retryable,
        ];
        if ($this->detail !== null) {
            $payload['detail'] = $this->detail;
        }
        if ($this->permissions !== []) {
            $payload['api_permissions'] = $this->permissions;
        }

        return $payload;
    }
}
