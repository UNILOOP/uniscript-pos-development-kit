<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class OrderNotFound extends Outcome
{
    /** @param list<string> $searchedReferences */
    public function __construct(
        public string $reasonCode = 'order.not_found',
        public ?string $attemptId = null,
        public array $searchedReferences = [],
    ) {}

    public function type(): string
    {
        return 'order.not_found';
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function payload(): array
    {
        $payload = ['found' => false, 'reason_code' => $this->reasonCode];
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }
        if ($this->searchedReferences !== []) {
            $payload['searched_references'] = $this->searchedReferences;
        }

        return $payload;
    }
}
