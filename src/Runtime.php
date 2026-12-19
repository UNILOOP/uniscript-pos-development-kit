<?php

declare(strict_types=1);

namespace UniScript\Integration;

use RuntimeException;
use UniScript\PosSdk\Package;

final class Runtime
{
    private readonly array $manifest;

    public function __construct(private readonly string $packageRoot, private readonly string $executionRevision)
    {
        $this->manifest = Manifest::read($packageRoot);
    }

    public function invoke(Invocation $invocation, Services $services): Result
    {
        $manifest = $this->manifest;
        if ($manifest['package_id'] !== $invocation->envelope['package_id'] || ! hash_equals($this->executionRevision, $invocation->envelope['execution_revision'])) {
            throw new RuntimeException('runtime_binding_mismatch');
        }
        if (Manifest::isV3($manifest)) {
            return $this->invokeV3($manifest, $invocation, $services);
        }
        if ($invocation->isV2()) {
            return Result::v2('permanent_failure', 'protocol.version_mismatch');
        }
        $operation = array_find($manifest['operations'], static fn (array $operation): bool => $operation['key'] === $invocation->operation());
        if ($operation === null) {
            return new Result('unsupported_operation', 'operation.unsupported');
        }
        foreach ($manifest['runtime']['extensions'] as $extension) {
            if (! extension_loaded($extension)) {
                return new Result('permanent_failure', 'runtime.extension_unavailable');
            }
        }
        $schemas = new SchemaValidator($this->packageRoot);
        try {
            $schemas->validate($invocation->input(), $operation['input_schema']);
        } catch (\InvalidArgumentException $exception) {
            return str_contains($exception->getMessage(), ':$') ? new Result('validation_rejection', 'schema.input_invalid') : new Result('permanent_failure', 'schema.unsupported');
        }
        $handlers = (static function (string $entrypoint): mixed {
            return require $entrypoint;
        })($this->packageRoot.'/'.$manifest['runtime']['entrypoint']);
        $handler = $handlers[$operation['key']] ?? null;
        if (! is_callable($handler)) {
            return new Result('permanent_failure', 'handler.missing');
        }
        $result = $handler($invocation, $services);
        if (! $result instanceof Result) {
            return new Result('permanent_failure', 'handler.invalid_result');
        }
        try {
            $schemas->validate($result->jsonSerialize(), $operation['output_schema']);
        } catch (\InvalidArgumentException) {
            return new Result('permanent_failure', 'schema.output_invalid');
        }

        return $result;
    }

    private function invokeV3(array $manifest, Invocation $invocation, Services $services): Result
    {
        if (! $invocation->isV2()) {
            return new Result('permanent_failure', 'protocol.version_mismatch');
        }
        foreach ($manifest['runtime']['extensions'] ?? [] as $extension) {
            if (! extension_loaded($extension)) {
                return Result::v2('permanent_failure', 'runtime.extension_unavailable');
            }
        }
        $eventName = $invocation->event();
        $allowedEvents = self::declaredV3Events($manifest);
        if (! in_array($eventName, $allowedEvents, true)) {
            return Result::v2('unsupported_operation', 'event.unsupported');
        }
        $exported = (static function (string $entrypoint): mixed {
            return require $entrypoint;
        })($this->packageRoot.'/'.$manifest['runtime']['entrypoint']);

        if ($exported instanceof Package) {
            return $exported->handle($invocation, $services, $manifest, $this->packageRoot);
        }
        if (is_array($exported)) {
            $handler = $exported[$eventName] ?? null;
            if (is_callable($handler)) {
                $result = $handler($invocation, $services);
                if (! $result instanceof Result || $result->protocolVersion !== '2') {
                    return Result::v2('permanent_failure', 'handler.invalid_result');
                }

                return $result;
            }
            if ($eventName === 'package.describe') {
                return self::defaultDescribe($manifest);
            }
            if ($eventName === 'connection.validate') {
                return self::defaultConnectionValidate($manifest, $invocation, $this->packageRoot);
            }

            return Result::v2('permanent_failure', 'handler.missing');
        }

        return Result::v2('permanent_failure', 'handler.invalid_export');
    }

    /** @return list<string> */
    public static function declaredV3Events(array $manifest): array
    {
        $events = ['package.describe', 'connection.validate', ...($manifest['events'] ?? [])];
        if (! empty($manifest['ui']['slots']) || ! empty($manifest['ui']['static_slots'])) {
            $events[] = 'ui.render';
        }
        if (! empty($manifest['actions'])) {
            $events[] = 'action.invoke';
        }
        if (! empty($manifest['schedules'])) {
            $events[] = 'schedule.tick';
        }
        if (! empty($manifest['webhooks'])) {
            $events[] = 'webhook.received';
        }

        return array_values(array_unique($events));
    }

    public static function defaultDescribe(array $manifest): Result
    {
        return Result::v2('success', 'package.described', [
            'package_id' => $manifest['package_id'],
            'integration_key' => $manifest['integration_key'],
            'display_name' => $manifest['display_name'],
            'version' => $manifest['version'],
            'manifest_version' => $manifest['manifest_version'],
            'protocol_version' => $manifest['protocol_version'],
            'sdk_version' => $manifest['sdk_version'],
            'events' => self::declaredV3Events($manifest),
        ]);
    }

    public static function defaultConnectionValidate(array $manifest, Invocation $invocation, string $packageRoot): Result
    {
        $input = $invocation->input();
        $config = array_key_exists('config', $input) ? $input['config'] : $input;
        if (! is_array($config) || ! JsonValue::object($config)) {
            return Result::v2('validation_rejection', 'configuration.invalid', [], [['path' => 'config', 'reason_code' => 'configuration.object_required']]);
        }
        if (! array_key_exists('configuration_schema', $manifest)) {
            if ($config !== []) {
                return Result::v2('validation_rejection', 'configuration.invalid', [], [['path' => 'config', 'reason_code' => 'configuration.unexpected_fields']]);
            }

            return Result::v2('success', 'connection.valid', ['valid' => true]);
        }
        $schema = Manifest::resolveSchema($packageRoot, $manifest['configuration_schema']);
        try {
            ConfigurationSchema::validateValues($schema, $config, false, true);
        } catch (\InvalidArgumentException) {
            $fieldErrors = [];
            foreach ($schema->required ?? [] as $req) {
                if (! array_key_exists($req, $config)) {
                    $fieldErrors[] = ['path' => 'config.'.$req, 'reason_code' => 'field.required'];
                }
            }
            if ($fieldErrors === []) {
                $fieldErrors[] = ['path' => 'config', 'reason_code' => 'configuration.schema_mismatch'];
            }

            return Result::v2('validation_rejection', 'configuration.invalid', [], $fieldErrors);
        }

        return Result::v2('success', 'connection.valid', ['valid' => true]);
    }
}
