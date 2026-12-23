<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Flow;

use RuntimeException;

/** Ends a flow early with an answer the pharmacy can act on. */
final class FlowStop extends RuntimeException
{
    public const string REJECTED = 'rejected';

    public const string UNKNOWN = 'unknown';

    /** @param list<array{path: string, reason_code: string}> $fieldErrors */
    public function __construct(
        public readonly string $kind,
        public readonly string $reasonCode,
        public readonly array $fieldErrors = [],
        public readonly ?string $attemptId = null,
        public readonly ?int $status = null,
        public readonly ?string $staffMessage = null,
    ) {
        parent::__construct($reasonCode);
    }
}
