<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Outcomes;

final readonly class PricingQuoted extends Outcome
{
    /**
     * @param  list<array<string, mixed>>  $lineItems
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $currency,
        public int $totalCents,
        public array $lineItems = [],
        public ?string $expiresAt = null,
        public ?string $quoteReference = null,
        public ?string $attemptId = null,
        public array $metadata = [],
    ) {}

    public function type(): string
    {
        return 'pricing.quoted';
    }

    public function payload(): array
    {
        $payload = [
            'currency' => strtoupper($this->currency),
            'total_cents' => $this->totalCents,
            'line_items' => array_values($this->lineItems),
        ];
        if ($this->expiresAt !== null) {
            $payload['expires_at'] = $this->expiresAt;
        }
        if ($this->quoteReference !== null) {
            $payload['quote_reference'] = $this->quoteReference;
        }
        if ($this->attemptId !== null) {
            $payload['attempt_id'] = $this->attemptId;
        }
        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }
}
