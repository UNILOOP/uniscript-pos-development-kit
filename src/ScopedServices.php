<?php

declare(strict_types=1);

namespace UniScript\Integration;

use Closure;
use RuntimeException;

final class ScopedServices implements Services
{
    public const array V1_SERVICES = [
        'storage.read',
        'storage.write',
        'resources.read',
        'commands.propose',
        'http.request',
    ];

    public const array V2_SERVICES = [
        'http.send',
        'http.acquire_token',
        'http.invalidate_token',
        'crypto.hmac',
        'crypto.verify_hmac',
        'crypto.verify_secret',
        'crypto.jwt_sign',
        'crypto.derive_key',
        'crypto.encrypt',
        'crypto.decrypt',
        'crypto.jwe_encrypt',
        'crypto.jwe_decrypt',
        'resources.read',
        'storage.get',
        'storage.put',
        'storage.delete',
        'commands.emit',
        'documents.resolve_prescription_pdf',
        'documents.render_pdf',
    ];

    private int $remaining;

    public function __construct(private readonly Invocation $invocation, private readonly Closure $transport)
    {
        $this->remaining = $invocation->envelope['request_budget'];
    }

    public function request(string $service, string $action, array $arguments): array
    {
        $allowed = $this->invocation->isV2() ? self::V2_SERVICES : self::V1_SERVICES;
        if (! in_array($service.'.'.$action, $allowed, true)) {
            throw new RuntimeException('unsupported_service');
        }
        if (array_intersect(array_keys($arguments), ['organization_id', 'location_id', 'environment', 'connection_id', 'package_id', 'credential', 'token', 'secret']) !== []) {
            throw new RuntimeException('scope_or_secret_override');
        }
        if ($this->remaining-- <= 0 || strtotime($this->invocation->envelope['deadline']) <= time()) {
            throw new RuntimeException('invocation_budget_exhausted');
        }

        return ($this->transport)([
            'invocation_id' => $this->invocation->envelope['invocation_id'],
            'grant' => $this->invocation->envelope['service_grant'],
            'service' => $service,
            'action' => $action,
            'arguments' => $arguments,
        ]);
    }
}
