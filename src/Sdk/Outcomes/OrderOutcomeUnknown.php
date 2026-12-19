<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

use InvalidArgumentException;

final readonly class OrderOutcomeUnknown extends Outcome
{
    public function __construct(
        public string $reasonCode = 'order.outcome_unknown',
        public ?string $attemptId = null,
        public string $action = 'reconcile',
    ) {
        if (! in_array($action, ['reconcile', 'operator_review'], true)) {
            throw new InvalidArgumentException('invalid_unknown_outcome_action');
        }
    }

    public function type(): string
    {
        return 'order.outcome_unknown';
    }

    public function resultKind(): string
    {
        return 'unknown_remote_outcome';
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function recovery(): array
    {
        return [
            'action' => $this->action,
            'resubmit_allowed' => false,
        ];
    }

    public function payload(): array
    {
        $payload = [
            'reason_code' => $this->reasonCode,
            'resubmit_allowed' => false,
            'action' => $this->action,
        ];
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }

        return $payload;
    }
}
