<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use InvalidArgumentException;

final readonly class ActionResult extends Outcome
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $fieldErrors
     * @param  array<string, mixed>|null  $downloadDocument
     */
    public function __construct(
        public string $status = 'succeeded',
        public string $reasonCode = 'action.succeeded',
        public ?string $message = null,
        public array $data = [],
        public array $fieldErrors = [],
        public bool $reload = false,
        public ?array $downloadDocument = null,
    ) {
        if (! in_array($status, ['succeeded', 'queued', 'rejected'], true)) {
            throw new InvalidArgumentException('invalid_action_result_status');
        }
    }

    public static function ok(string $reasonCode = 'action.succeeded', ?string $message = null, array $data = [], bool $reload = false): self
    {
        return new self('succeeded', $reasonCode, $message, $data, [], $reload);
    }

    public static function rejected(string $reasonCode = 'action.rejected', array $fieldErrors = [], ?string $message = null): self
    {
        return new self('rejected', $reasonCode, $message, [], $fieldErrors);
    }

    public function type(): string
    {
        return 'action.result';
    }

    public function resultKind(): string
    {
        return $this->status === 'rejected' ? 'validation_rejection' : 'success';
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function fieldErrors(): array
    {
        return $this->fieldErrors;
    }

    public function payload(): array
    {
        $payload = [
            'status' => $this->status,
            'reason_code' => $this->reasonCode,
            'reload' => $this->reload,
        ];
        if ($this->message !== null) {
            $payload['message'] = $this->message;
        }
        if ($this->data !== []) {
            $payload['data'] = $this->data;
        }
        if ($this->fieldErrors !== []) {
            $payload['field_errors'] = $this->fieldErrors;
        }
        if ($this->downloadDocument !== null) {
            $payload['download_document'] = $this->downloadDocument;
        }

        return $payload;
    }
}
