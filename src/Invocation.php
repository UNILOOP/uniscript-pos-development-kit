<?php

declare(strict_types=1);

namespace UniScript\Integration;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class Invocation
{
    private function __construct(public array $envelope) {}

    public static function fromArray(array $envelope): self
    {
        $protocol = $envelope['protocol_version'] ?? null;
        if (! in_array($protocol, ['1', '2'], true)) {
            throw new InvalidArgumentException('unsupported_protocol');
        }
        $baseRequired = [
            'protocol_version',
            'invocation_id',
            'command_id',
            'attempt_id',
            'correlation_id',
            'package_id',
            'execution_revision',
            'connection_id',
            'organization_id',
            'location_id',
            'environment',
            'schema_version',
            'routing_revision',
            'configuration_revision',
            'mapping_revision',
            'credential_revision',
            'idempotency_key',
            'deadline',
            'actor_id',
            'request_budget',
            'input',
            'service_grant',
        ];
        if ($protocol === '1') {
            $required = [...$baseRequired, 'operation'];
            $allowed = [...$required, 'deployment_environment'];
        } else {
            // Protocol v2 accepts `event` and/or `operation` (normalized identically).
            if (! array_key_exists('event', $envelope) && ! array_key_exists('operation', $envelope)) {
                throw new InvalidArgumentException('invalid_envelope_fields');
            }
            $required = $baseRequired;
            $allowed = [
                ...$baseRequired,
                'event',
                'operation',
                'deployment_environment',
                'actor_permissions',
                'config',
                'sender_override',
                'slot',
                'slots',
                'action_key',
                'schedule_key',
            ];
        }
        if (array_diff($required, array_keys($envelope)) !== [] || array_diff(array_keys($envelope), $allowed) !== []) {
            throw new InvalidArgumentException('invalid_envelope_fields');
        }
        if ($protocol === '2' && array_key_exists('event', $envelope) && array_key_exists('operation', $envelope) && $envelope['event'] !== $envelope['operation']) {
            throw new InvalidArgumentException('invalid_invocation_identity');
        }
        JsonValue::assert($envelope);
        if (strlen(json_encode($envelope, JSON_THROW_ON_ERROR)) > PayloadLimits::forPackage($envelope['package_id'] ?? '')) {
            throw new InvalidArgumentException('envelope_too_large');
        }
        $stringFields = ['invocation_id', 'command_id', 'attempt_id', 'correlation_id', 'package_id', 'execution_revision', 'connection_id', 'organization_id', 'location_id', 'environment', 'schema_version', 'routing_revision', 'configuration_revision', 'mapping_revision', 'credential_revision', 'idempotency_key', 'deadline', 'actor_id'];
        if (array_key_exists('operation', $envelope)) {
            $stringFields[] = 'operation';
        }
        if (array_key_exists('event', $envelope)) {
            $stringFields[] = 'event';
        }
        foreach ($stringFields as $field) {
            if (! is_string($envelope[$field] ?? null) || $envelope[$field] === '' || strlen($envelope[$field]) > 240 || preg_match('/[\x00-\x20\x7f]/', $envelope[$field])) {
                throw new InvalidArgumentException('invalid_envelope:'.$field);
            }
        }
        $eventName = $envelope['event'] ?? $envelope['operation'];
        if (! preg_match('/\A[a-z][a-z0-9-]*\/[a-z][a-z0-9-]*\z/D', $envelope['package_id']) || ! preg_match('/\A[a-z][a-z0-9]*(?:\.[a-z][a-z0-9_]*)+\z/D', $eventName)) {
            throw new InvalidArgumentException('invalid_invocation_identity');
        }
        if (! in_array($envelope['environment'], ['local', 'sandbox', 'dev', 'production'], true)) {
            throw new InvalidArgumentException('invalid_environment');
        }
        if (! preg_match('/\A(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)(?:\.(\d{1,6}))?Z\z/D', $envelope['deadline'], $parts)) {
            throw new InvalidArgumentException('invalid_deadline');
        }
        if (! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59) {
            throw new InvalidArgumentException('invalid_deadline');
        }
        $deadline = new DateTimeImmutable($envelope['deadline']);
        if ($deadline <= new DateTimeImmutable) {
            throw new InvalidArgumentException('deadline_expired');
        }
        if (! is_int($envelope['request_budget'] ?? null) || $envelope['request_budget'] < 0 || $envelope['request_budget'] > 100) {
            throw new InvalidArgumentException('invalid_request_budget');
        }
        if (array_key_exists('deployment_environment', $envelope) && ! in_array($envelope['deployment_environment'], ['local', 'dev', 'production'], true)) {
            throw new InvalidArgumentException('invalid_deployment_environment');
        }
        if ((! is_array($envelope['input'] ?? null) || ! JsonValue::object($envelope['input'])) || ! is_string($envelope['service_grant'] ?? null) || $envelope['service_grant'] === '' || strlen($envelope['service_grant']) > 8192) {
            throw new InvalidArgumentException('invalid_input_or_grant');
        }
        if ($protocol === '2') {
            self::assertV2Optionals($envelope);
        }

        return new self($envelope);
    }

    private static function assertV2Optionals(array $envelope): void
    {
        if (array_key_exists('actor_permissions', $envelope)) {
            if (! is_array($envelope['actor_permissions']) || ! array_is_list($envelope['actor_permissions']) || count($envelope['actor_permissions']) > 200) {
                throw new InvalidArgumentException('invalid_actor_permissions');
            }
            foreach ($envelope['actor_permissions'] as $perm) {
                if (! is_string($perm) || $perm === '' || strlen($perm) > 120 || preg_match('/[\x00-\x20\x7f]/', $perm)) {
                    throw new InvalidArgumentException('invalid_actor_permissions');
                }
            }
        }
        foreach (['config', 'sender_override'] as $objectField) {
            if (array_key_exists($objectField, $envelope) && $envelope[$objectField] !== null && (! is_array($envelope[$objectField]) || ! JsonValue::object($envelope[$objectField]))) {
                throw new InvalidArgumentException('invalid_envelope:'.$objectField);
            }
        }
        foreach (['slot', 'action_key', 'schedule_key'] as $slugField) {
            if (array_key_exists($slugField, $envelope) && $envelope[$slugField] !== null && (! is_string($envelope[$slugField]) || $envelope[$slugField] === '' || strlen($envelope[$slugField]) > 120 || preg_match('/[\x00-\x20\x7f]/', $envelope[$slugField]))) {
                throw new InvalidArgumentException('invalid_envelope:'.$slugField);
            }
        }
        if (array_key_exists('slots', $envelope)) {
            if (! is_array($envelope['slots']) || ! array_is_list($envelope['slots']) || count($envelope['slots']) > 20) {
                throw new InvalidArgumentException('invalid_envelope:slots');
            }
            foreach ($envelope['slots'] as $slot) {
                if (! is_string($slot) || $slot === '' || strlen($slot) > 120 || preg_match('/[\x00-\x20\x7f]/', $slot)) {
                    throw new InvalidArgumentException('invalid_envelope:slots');
                }
            }
        }
    }

    public function protocolVersion(): string
    {
        return $this->envelope['protocol_version'];
    }

    public function isV2(): bool
    {
        return $this->envelope['protocol_version'] === '2';
    }

    public function operation(): string
    {
        return $this->envelope['operation'] ?? $this->envelope['event'];
    }

    public function event(): string
    {
        return $this->envelope['event'] ?? $this->envelope['operation'];
    }

    public function input(): array
    {
        return $this->envelope['input'];
    }

    public function idempotencyKey(): string
    {
        return $this->envelope['idempotency_key'];
    }
}
