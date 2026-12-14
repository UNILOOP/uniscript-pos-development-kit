<?php

declare(strict_types=1);

use UniScript\Integration\Invocation;
use UniScript\Integration\Result;

return [
    'identity.describe' => static fn (Invocation $call): Result => new Result('success', 'identity.available', ['package_id' => $call->envelope['package_id']]),
    'configuration.validate' => static fn (Invocation $call): Result => is_array($call->input()['config'] ?? null)
        ? new Result('success', 'configuration.valid')
        : new Result('validation_rejection', 'configuration.invalid'),
    'connection.test' => static fn (): Result => new Result('success', 'runtime.available'),
    'health.probe' => static fn (): Result => new Result('success', 'runtime.ready'),
    'inventory.refresh' => static fn (Invocation $call): Result => new Result('success', 'inventory.example_completed', [
        'trigger' => $call->input()['trigger'] ?? 'test',
    ]),
];
