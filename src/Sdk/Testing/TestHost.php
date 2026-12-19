<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Testing;

use BadMethodCallException;
use InvalidArgumentException;
use RuntimeException;
use UniScript\Integration\Invocation;
use UniScript\Integration\Manifest;
use UniScript\Integration\Platform;
use UniScript\Integration\Result;
use UniScript\Integration\Runtime;
use UniScript\Integration\ScopedServices;
use UniScript\PosSdk\Package;

/**
 * Plain-PHP in-process TestHost for instant POS SDK v2 testing with ZERO Docker required.
 *
 * @method static self forPackage(Package|string $package, ?array $manifest = null)
 * @method self forPackage(Package|string $package, ?array $manifest = null)
 * @method static self withPackage(Package|string $package, ?array $manifest = null)
 * @method self withPackage(Package|string $package, ?array $manifest = null)
 * @method static self fakeHttp(array $responses)
 * @method self fakeHttp(array $responses)
 * @method static self withConfig(array $config)
 * @method self withConfig(array $config)
 * @method static self withVaultSecrets(array $secrets)
 * @method self withVaultSecrets(array $secrets)
 * @method static self withSenderOverride(array $override)
 * @method self withSenderOverride(array $override)
 * @method static self withDocuments(array $documents)
 * @method self withDocuments(array $documents)
 * @method static self withResources(array $resources)
 * @method self withResources(array $resources)
 * @method static self withStorage(array $kv)
 * @method self withStorage(array $kv)
 * @method static self withWebhookEndpoint(string $key, array $endpoint)
 * @method self withWebhookEndpoint(string $key, array $endpoint)
 * @method static self withEnvironment(string $environment)
 * @method self withEnvironment(string $environment)
 * @method static self withRequestBudget(int $budget)
 * @method self withRequestBudget(int $budget)
 * @method static self withActorPermissions(array $permissions)
 * @method self withActorPermissions(array $permissions)
 * @method static self withReferences(array $references)
 * @method self withReferences(array $references)
 */
final class TestHost
{
    private ?Package $package = null;

    private ?string $packageRoot = null;

    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    /** @var array<string, mixed> */
    private array $config = [];

    /** @var array<string, mixed>|null */
    private ?array $senderOverride = null;

    /** @var array<string, string> */
    private array $vaultSecrets = [];

    /** @var array<string, string> */
    private array $documents = [];

    /** @var array<string, string> */
    private array $references = [];

    /** @var array<string, array<string, mixed>> */
    private array $webhookEndpoints = [];

    /** @var array<string, mixed> */
    private array $resources = [];

    /** @var array<string, array{revision: int, value: mixed}> */
    private array $storage = [];

    /** @var array<int|string, mixed> */
    private array $httpFakes = [];

    /** @var list<array<string, mixed>> */
    private array $httpCalls = [];

    /** @var list<array<string, mixed>> */
    private array $serviceCalls = [];

    /** @var array<string, array{value: string, expires_at: string}> */
    private array $tokens = [];

    /** @var array<string, array<string, mixed>> */
    private array $idempotentSteps = [];

    private int $attemptSequence = 0;

    private string $environment = 'sandbox';

    private int $requestBudget = 50;

    /** @var list<string> */
    private array $actorPermissions = ['pharmacy.orders.view', 'pharmacy.orders.manage', 'pharmacy.orders.identity.view', 'pharmacy.orders.identity.resolve', 'pharmacy.pos.manage', 'pharmacy.catalog.map'];

    private const array FLUENT_METHODS = [
        'forPackage' => 'applyPackage',
        'withPackage' => 'applyPackage',
        'fakeHttp' => 'applyFakeHttp',
        'withConfig' => 'applyConfig',
        'withVaultSecrets' => 'applyVaultSecrets',
        'withSenderOverride' => 'applySenderOverride',
        'withDocuments' => 'applyDocuments',
        'withResources' => 'applyResources',
        'withStorage' => 'applyStorage',
        'withWebhookEndpoint' => 'applyWebhookEndpoint',
        'withEnvironment' => 'applyEnvironment',
        'withRequestBudget' => 'applyRequestBudget',
        'withActorPermissions' => 'applyActorPermissions',
        'withReferences' => 'applyReferences',
    ];

    public static function create(Package|string|null $package = null, ?array $manifest = null): self
    {
        $instance = new self;
        if ($package !== null) {
            $instance->applyPackage($package, $manifest);
        }

        return $instance;
    }

    /** @param list<mixed> $arguments */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        if (isset(self::FLUENT_METHODS[$name])) {
            $instance = new self;
            $method = self::FLUENT_METHODS[$name];
            $instance->{$method}(...$arguments);

            return $instance;
        }

        throw new BadMethodCallException('Unknown static method TestHost::'.$name);
    }

    /** @param list<mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        if (isset(self::FLUENT_METHODS[$name])) {
            $method = self::FLUENT_METHODS[$name];
            $this->{$method}(...$arguments);

            return $this;
        }

        throw new BadMethodCallException('Unknown method TestHost::'.$name);
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    public static function jsonResponse(array $body, int $status = 200, array $headers = []): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json', ...$headers],
            'body' => json_encode($body, JSON_THROW_ON_ERROR),
        ];
    }

    /** @param array<string, string> $headers */
    public static function xmlResponse(string $xml, int $status = 200, array $headers = []): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/xml', ...$headers],
            'body' => $xml,
        ];
    }

    /** @param array<string, string> $headers */
    public static function response(string $body, int $status = 200, array $headers = []): array
    {
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * Dispatch any Protocol v2 event in-process against the configured Package or package directory.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $envelopeOverrides
     */
    public function dispatch(string $event, array $input = [], array $envelopeOverrides = []): TestResult
    {
        if ($this->package === null && $this->packageRoot === null) {
            throw new RuntimeException('No package configured on TestHost. Call forPackage($pkgOrDir) first.');
        }
        $packageId = $this->manifest['package_id'] ?? 'uniscript/test-package';
        $envelope = array_replace([
            'protocol_version' => '2',
            'invocation_id' => 'test-inv-'.bin2hex(random_bytes(8)),
            'command_id' => 'test-cmd-'.bin2hex(random_bytes(6)),
            'attempt_id' => 'test-att-'.bin2hex(random_bytes(6)),
            'correlation_id' => 'test-corr-'.bin2hex(random_bytes(6)),
            'package_id' => $packageId,
            'execution_revision' => 'test-revision',
            'connection_id' => 'test-connection',
            'organization_id' => 'test-organization',
            'location_id' => 'test-location',
            'environment' => $this->environment,
            'actor_id' => 'test-actor',
            'event' => $event,
            'operation' => $event,
            'schema_version' => '2',
            'routing_revision' => '1',
            'configuration_revision' => '1',
            'mapping_revision' => '1',
            'credential_revision' => '1',
            'idempotency_key' => 'test-idem-'.bin2hex(random_bytes(8)),
            'deadline' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
            'request_budget' => $this->requestBudget,
            'input' => $input,
            'service_grant' => 'test-host-grant',
            'config' => $this->config,
            'actor_permissions' => $this->actorPermissions,
        ], $envelopeOverrides);
        if ($this->senderOverride !== null && ! array_key_exists('sender_override', $envelope)) {
            $envelope['sender_override'] = $this->senderOverride;
        }

        $invocation = Invocation::fromArray($envelope);
        $services = new ScopedServices($invocation, fn (array $request): array => $this->handleServiceRequest($request, $invocation));

        if ($this->packageRoot !== null) {
            $result = (new Runtime($this->packageRoot, $envelope['execution_revision']))->invoke($invocation, $services);
        } else {
            $result = $this->package->handle($invocation, $services, $this->manifest);
        }

        return new TestResult($result);
    }

    /**
     * Simulate an inbound vendor webhook (plain, HMAC-signed, AES-GCM encrypted, or JWE encrypted).
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $query
     * @param  string|array<string, mixed>  $body
     * @param  array<string, mixed>  $options
     */
    public function simulateWebhook(
        string $method,
        array $headers = [],
        array $query = [],
        string|array $body = '',
        array $options = [],
    ): TestResult {
        $method = strtoupper($method);
        $wireBody = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
        if (is_array($body) && ! self::hasHeader($headers, 'Content-Type')) {
            $headers['Content-Type'] = 'application/json';
        }
        $decryptedBody = null;
        if (isset($options['encrypt']) && is_array($options['encrypt'])) {
            $enc = $options['encrypt'];
            $algo = (string) ($enc['algorithm'] ?? 'aes-256-gcm');
            $keyField = (string) ($enc['key_field'] ?? 'webhook_decryption_key');
            $endpointKey = isset($enc['endpoint_key']) && is_string($enc['endpoint_key']) ? $enc['endpoint_key'] : null;
            if ($algo === 'jwe') {
                $wireBody = $this->performJweEncrypt($keyField, $wireBody, $enc, $endpointKey);
                $headers['Content-Type'] = 'application/jose';
            } else {
                $encrypted = $this->performEncrypt($keyField, $wireBody, $algo, $enc, $endpointKey);
                if (isset($enc['format']) && is_callable($enc['format'])) {
                    $wireBody = (string) ($enc['format'])($encrypted);
                } else {
                    $wireBody = json_encode(['encrypted' => true, ...$encrypted], JSON_THROW_ON_ERROR);
                    $headers['Content-Type'] = 'application/json';
                }
            }
            if (($options['host_decrypt'] ?? false) === true) {
                $decryptedBody = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
            }
        }
        if (isset($options['sign_hmac']) && is_array($options['sign_hmac'])) {
            $sign = $options['sign_hmac'];
            $keyField = (string) ($sign['key_field'] ?? 'webhook_signing_secret');
            $algo = (string) ($sign['algorithm'] ?? 'sha256');
            $encoding = (string) ($sign['encoding'] ?? 'hex');
            $prefix = (string) ($sign['prefix'] ?? '');
            $headerName = (string) ($sign['header'] ?? 'X-Webhook-Signature');
            $endpointKey = isset($sign['endpoint_key']) && is_string($sign['endpoint_key']) ? $sign['endpoint_key'] : null;
            $sig = $this->computeHmac($this->resolveSecret($keyField, $endpointKey), $wireBody, $algo, $encoding);
            $headers[$headerName] = $prefix.$sig;
        }

        $input = [
            'receipt_handle' => (string) ($options['receipt_handle'] ?? 'rcpt-'.bin2hex(random_bytes(6))),
            'endpoint_key' => (string) ($options['endpoint_key'] ?? 'default'),
            'authenticated_receipt' => (bool) ($options['authenticated_receipt'] ?? true),
            'method' => $method,
            'headers' => $headers,
            'query' => $query,
            'content_type' => self::findHeader($headers, 'Content-Type') ?? 'application/json',
            'raw_body' => $wireBody,
        ];
        if ($decryptedBody !== null) {
            $input['decrypted_body'] = $decryptedBody;
        }

        if (($options['authenticate'] ?? false) === true) {
            $authInput = [...$input, 'authenticated_receipt' => false];
            $authResult = $this->dispatch('webhook.authenticate', $authInput);
            if ($authResult->kind() !== 'success') {
                return $authResult;
            }
            $input['authenticated_receipt'] = true;
        }

        return $this->dispatch('webhook.received', $input);
    }

    /** Run the exact Manifest v3 automatic boot/contract smoke suite in-process (zero Docker). */
    public function smokeCertify(): array
    {
        if ($this->packageRoot === null || $this->manifest === null) {
            throw new RuntimeException('smokeCertify() requires TestHost::forPackage($directoryPath).');
        }

        return Platform::smokeCertifyV3($this->manifest, $this->packageRoot, function (string $event, array $input): Result {
            return $this->dispatch($event, $input, ['request_budget' => 0])->result();
        });
    }

    /** @return list<array<string, mixed>> */
    public function httpCalls(): array
    {
        return $this->httpCalls;
    }

    /** @return list<array<string, mixed>> */
    public function serviceCalls(): array
    {
        return $this->serviceCalls;
    }

    public function storageGet(string $key): mixed
    {
        return $this->storage[$key]['value'] ?? null;
    }

    public function resetRecordedCalls(): self
    {
        $this->httpCalls = [];
        $this->serviceCalls = [];
        $this->idempotentSteps = [];

        return $this;
    }

    public function assertHttpCount(int $expected): self
    {
        $actual = count($this->httpCalls);
        if ($actual !== $expected) {
            throw new RuntimeException('Expected '.$expected.' HTTP calls, got '.$actual);
        }

        return $this;
    }

    public function assertNoHttpSent(): self
    {
        return $this->assertHttpCount(0);
    }

    public function assertHttpSent(string $method, string $urlPattern, ?callable $matcher = null): self
    {
        $method = strtoupper($method);
        foreach ($this->httpCalls as $call) {
            if ($call['method'] !== $method) {
                continue;
            }
            if (! self::matchesUrlPattern($call['hydrated_url'], $urlPattern) && ! self::matchesUrlPattern($call['url'], $urlPattern)) {
                continue;
            }
            if ($matcher === null || $matcher($call) === true) {
                return $this;
            }
        }

        throw new RuntimeException('Expected HTTP '.$method.' matching "'.$urlPattern.'" was not sent.');
    }

    public function assertVaultSecret(string $field, string $expectedValue): self
    {
        $actual = $this->vaultSecrets[$field] ?? null;
        if (! is_string($actual) || ! hash_equals($expectedValue, $actual)) {
            throw new RuntimeException('Vault secret "'.$field.'" did not match expected value.');
        }

        return $this;
    }

    private function applyPackage(Package|string $package, ?array $manifest = null): void
    {
        if (is_string($package)) {
            $real = realpath($package);
            if ($real === false || ! is_dir($real)) {
                throw new InvalidArgumentException('package_directory_not_found');
            }
            $this->packageRoot = $real;
            $this->manifest = $manifest ?? Manifest::read($real);
            $this->package = null;

            return;
        }
        $this->package = $package;
        $this->packageRoot = null;
        $this->manifest = $manifest;
    }

    /** @param array<int|string, mixed> $responses */
    private function applyFakeHttp(array $responses): void
    {
        $this->httpFakes = $responses;
    }

    /** @param array<string, mixed> $config */
    private function applyConfig(array $config): void
    {
        $this->config = $config;
    }

    /** @param array<string, string> $secrets */
    private function applyVaultSecrets(array $secrets): void
    {
        $this->vaultSecrets = [...$this->vaultSecrets, ...$secrets];
    }

    /** @param array<string, mixed> $override */
    private function applySenderOverride(array $override): void
    {
        $this->senderOverride = $override;
    }

    /** @param array<string, string> $documents */
    private function applyDocuments(array $documents): void
    {
        $this->documents = [...$this->documents, ...$documents];
    }

    /** @param array<string, string> $references */
    private function applyReferences(array $references): void
    {
        $this->references = [...$this->references, ...$references];
    }

    /** @param array<string, mixed> $resources */
    private function applyResources(array $resources): void
    {
        $this->resources = array_replace_recursive($this->resources, $resources);
    }

    /** @param array<string, mixed> $kv */
    private function applyStorage(array $kv): void
    {
        foreach ($kv as $key => $value) {
            $this->storage[(string) $key] = ['revision' => 1, 'value' => $value];
        }
    }

    /** @param array<string, mixed> $endpoint */
    private function applyWebhookEndpoint(string $key, array $endpoint): void
    {
        $this->webhookEndpoints[$key] = $endpoint;
    }

    private function applyEnvironment(string $environment): void
    {
        $this->environment = $environment;
    }

    private function applyRequestBudget(int $budget): void
    {
        $this->requestBudget = $budget;
    }

    /** @param list<string> $permissions */
    private function applyActorPermissions(array $permissions): void
    {
        $this->actorPermissions = array_values($permissions);
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    private function handleServiceRequest(array $request, Invocation $invocation): array
    {
        $key = ($request['service'] ?? '').'.'.($request['action'] ?? '');
        $args = is_array($request['arguments'] ?? null) ? $request['arguments'] : [];
        $this->serviceCalls[] = ['service_action' => $key, 'arguments' => $args];

        return match ($key) {
            'http.send' => $this->handleHttpSend($args, $invocation),
            'http.acquire_token' => $this->handleAcquireToken($args, $invocation),
            'http.invalidate_token' => $this->handleInvalidateToken($args),
            'crypto.hmac' => $this->handleCryptoHmac($args),
            'crypto.verify_hmac' => $this->handleCryptoVerifyHmac($args),
            'crypto.verify_secret' => $this->handleCryptoVerifySecret($args),
            'crypto.jwt_sign' => $this->handleCryptoJwtSign($args),
            'crypto.encrypt' => $this->performEncrypt((string) $args['key_field'], (string) $args['plaintext'], (string) ($args['algorithm'] ?? 'aes-256-gcm'), $args, $args['endpoint_key'] ?? null),
            'crypto.decrypt' => ['plaintext' => $this->performDecrypt((string) $args['key_field'], (string) $args['ciphertext'], (string) ($args['algorithm'] ?? 'aes-256-gcm'), $args, $args['endpoint_key'] ?? null)],
            'crypto.jwe_encrypt' => ['compact' => $this->performJweEncrypt((string) $args['key_field'], (string) $args['plaintext'], $args, $args['endpoint_key'] ?? null)],
            'crypto.jwe_decrypt' => ['plaintext' => $this->performJweDecrypt((string) $args['key_field'], (string) $args['compact'], $args, $args['endpoint_key'] ?? null)],
            'resources.read' => $this->handleResourcesRead($args),
            'storage.get' => ['record' => $this->storage[(string) ($args['key'] ?? '')] ?? null],
            'storage.put' => $this->handleStoragePut($args),
            'storage.delete' => $this->handleStorageDelete($args),
            'commands.emit' => ['accepted' => true, 'count' => count($args['outcomes'] ?? [])],
            default => throw new RuntimeException('unsupported_test_service:'.$key),
        };
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleHttpSend(array $args, Invocation $invocation): array
    {
        $method = strtoupper((string) ($args['method'] ?? 'GET'));
        $url = (string) ($args['url'] ?? '');
        $step = isset($args['idempotency_step']) && is_string($args['idempotency_step']) ? $args['idempotency_step'] : null;
        $mutating = (bool) ($args['mutating'] ?? false);
        $stepCacheKey = ($mutating && $step !== null) ? $invocation->idempotencyKey().':'.$step : null;
        if ($stepCacheKey !== null && isset($this->idempotentSteps[$stepCacheKey])) {
            return $this->idempotentSteps[$stepCacheKey];
        }

        $hydratedUrl = $this->hydrateValue($url);
        $query = isset($args['query']) && is_array($args['query']) ? $this->hydrateValue($args['query']) : [];
        if ($query !== []) {
            $hydratedUrl .= (str_contains($hydratedUrl, '?') ? '&' : '?').http_build_query($query);
        }
        $headers = isset($args['headers']) && is_array($args['headers']) ? $args['headers'] : [];
        $hydratedHeaders = $this->hydrateValue($headers);
        $body = $args['body'] ?? ($args['multipart'] ?? null);
        $hydratedBody = $this->hydrateValue($body);
        $attemptId = 'attempt-'.(++$this->attemptSequence);

        $record = [
            'attempt_id' => $attemptId,
            'method' => $method,
            'url' => $url,
            'hydrated_url' => $hydratedUrl,
            'query' => $query,
            'headers' => $headers,
            'hydrated_headers' => $hydratedHeaders,
            'content_type' => $args['content_type'] ?? null,
            'body' => $body,
            'hydrated_body' => $hydratedBody,
            'mutating' => $mutating,
            'idempotency_step' => $step,
        ];

        $rawResponse = $this->resolveFakeHttpResponse($record);
        $status = (int) ($rawResponse['status'] ?? 200);
        $respHeaders = is_array($rawResponse['headers'] ?? null) ? $rawResponse['headers'] : [];
        $respBody = $rawResponse['body'] ?? '';
        if (is_array($respBody)) {
            $respBody = json_encode($respBody, JSON_THROW_ON_ERROR);
        } else {
            $respBody = (string) $respBody;
        }

        $secretsBeforeRotation = array_values($this->vaultSecrets);
        $secretRotated = false;
        if ($status >= 200 && $status < 300 && isset($args['capture_secret']) && is_array($args['capture_secret'])) {
            $capture = $args['capture_secret'];
            $targetField = (string) ($capture['field'] ?? '');
            $jsonPath = (string) ($capture['json_path'] ?? '');
            if ($targetField !== '' && $jsonPath !== '') {
                $decoded = json_decode($respBody, true);
                if (is_array($decoded)) {
                    $extracted = self::extractDotPath($decoded, $jsonPath);
                    if (is_string($extracted) && $extracted !== '') {
                        $this->vaultSecrets[$targetField] = $extracted;
                        self::removeDotPath($decoded, $jsonPath);
                        $respBody = json_encode($decoded, JSON_THROW_ON_ERROR);
                        $secretRotated = true;
                    }
                }
            }
        }

        // Scrub both pre-rotation and post-rotation vaulted secrets from returned responses (mirroring PackageEgressProxy).
        $allSecrets = array_values(array_unique([...$secretsBeforeRotation, ...array_values($this->vaultSecrets)]));
        $scrubbedBody = $this->scrubSecrets($respBody, $allSecrets);
        $scrubbedHeaders = $this->scrubSecrets($respHeaders, $allSecrets);

        $record['status'] = $status;
        $this->httpCalls[] = $record;

        $reply = [
            'status' => $status,
            'headers' => $scrubbedHeaders,
            'body' => $scrubbedBody,
            'attempt_id' => $attemptId,
            'secret_rotated' => $secretRotated,
        ];
        if ($stepCacheKey !== null) {
            $this->idempotentSteps[$stepCacheKey] = $reply;
        }

        return $reply;
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleAcquireToken(array $args, Invocation $invocation): array
    {
        $cacheKey = (string) ($args['cache_key'] ?? hash('sha256', json_encode($args, JSON_THROW_ON_ERROR)));
        if (isset($this->tokens[$cacheKey]) && strtotime($this->tokens[$cacheKey]['expires_at']) > time()) {
            return [
                'token_handle' => $cacheKey,
                'expires_at' => $this->tokens[$cacheKey]['expires_at'],
                'cached' => true,
            ];
        }
        $httpReply = $this->handleHttpSend([
            'method' => $args['method'] ?? 'POST',
            'url' => $args['url'] ?? '',
            'headers' => $args['headers'] ?? [],
            'content_type' => $args['content_type'] ?? 'json',
            'body' => $args['body'] ?? [],
            'mutating' => false,
        ], $invocation);
        if ($httpReply['status'] < 200 || $httpReply['status'] >= 300) {
            throw new RuntimeException('token_acquisition_failed');
        }
        $decoded = json_decode((string) $httpReply['body'], true);
        $tokenPath = (string) ($args['token_path'] ?? 'access_token');
        $tokenValue = is_array($decoded) ? self::extractDotPath($decoded, $tokenPath) : null;
        if (! is_string($tokenValue) || $tokenValue === '') {
            throw new RuntimeException('token_path_missing');
        }
        $ttl = (int) ($args['ttl_seconds'] ?? (is_array($decoded) && is_int($decoded['expires_in'] ?? null) ? $decoded['expires_in'] : 300));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + max(1, $ttl));
        $handle = 'tok_'.substr(hash('sha256', $cacheKey.':'.bin2hex(random_bytes(8))), 0, 24);
        $this->tokens[$handle] = ['value' => $tokenValue, 'expires_at' => $expiresAt];
        $this->tokens[$cacheKey] = ['value' => $tokenValue, 'expires_at' => $expiresAt];

        return [
            'token_handle' => $handle,
            'expires_at' => $expiresAt,
            'cached' => false,
        ];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleInvalidateToken(array $args): array
    {
        $handle = (string) ($args['token_handle'] ?? '');
        unset($this->tokens[$handle]);

        return ['invalidated' => true];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleCryptoHmac(array $args): array
    {
        $key = $this->resolveSecret((string) $args['key_field'], $args['endpoint_key'] ?? null);
        $sig = $this->computeHmac($key, (string) $args['payload'], (string) ($args['algorithm'] ?? 'sha256'), (string) ($args['encoding'] ?? 'hex'));

        return ['signature' => $sig];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleCryptoVerifyHmac(array $args): array
    {
        $algo = (string) ($args['algorithm'] ?? 'sha256');
        $encoding = (string) ($args['encoding'] ?? 'hex');
        $prefix = (string) ($args['prefix'] ?? '');
        $provided = (string) ($args['signature'] ?? '');
        if ($prefix !== '') {
            if (! str_starts_with($provided, $prefix)) {
                return ['valid' => false];
            }
            $provided = substr($provided, strlen($prefix));
        }
        foreach ($this->resolveCandidateSecrets((string) $args['key_field'], $args['endpoint_key'] ?? null) as $secret) {
            $expected = $this->computeHmac($secret, (string) $args['payload'], $algo, $encoding);
            if (hash_equals($expected, $provided)) {
                return ['valid' => true];
            }
        }

        return ['valid' => false];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleCryptoVerifySecret(array $args): array
    {
        $candidate = (string) ($args['candidate'] ?? '');
        foreach ($this->resolveCandidateSecrets((string) $args['key_field'], $args['endpoint_key'] ?? null) as $secret) {
            if (hash_equals($secret, $candidate)) {
                return ['valid' => true];
            }
        }

        return ['valid' => false];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleCryptoJwtSign(array $args): array
    {
        $algo = strtoupper((string) ($args['algorithm'] ?? 'HS256'));
        $key = $this->resolveSecret((string) $args['key_field'], null);
        $now = time();
        $ttl = max(1, (int) ($args['ttl_seconds'] ?? 300));
        $header = ['alg' => $algo, 'typ' => 'JWT', ...(is_array($args['headers'] ?? null) ? $args['headers'] : [])];
        $claims = ['iat' => $now, 'exp' => $now + $ttl, ...(is_array($args['claims'] ?? null) ? $args['claims'] : [])];
        $signingInput = self::b64uEncode(json_encode($header, JSON_THROW_ON_ERROR)).'.'.self::b64uEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        if (str_starts_with($algo, 'HS')) {
            $hashAlgo = 'sha'.substr($algo, 2);
            $sig = hash_hmac($hashAlgo, $signingInput, $key, true);
        } elseif ($algo === 'RS256') {
            $sig = '';
            if (! openssl_sign($signingInput, $sig, $key, OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('jwt_sign_failed');
            }
        } else {
            throw new RuntimeException('unsupported_jwt_algorithm');
        }
        $jwt = $signingInput.'.'.self::b64uEncode($sig);
        $handle = 'jwt_'.bin2hex(random_bytes(12));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + $ttl);
        $this->tokens[$handle] = ['value' => $jwt, 'expires_at' => $expiresAt];

        return ['token_handle' => $handle, 'expires_at' => $expiresAt];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function performEncrypt(string $keyField, string $plaintext, string $algorithm, array $options, ?string $endpointKey): array
    {
        $secret = $this->resolveSecret($keyField, $endpointKey);
        $algo = strtolower($algorithm);
        if (in_array($algo, ['aes-256-gcm', 'aes-128-gcm', 'chacha20-poly1305'], true)) {
            $keyBytes = $this->deriveSymmetricKey($secret, $algo === 'aes-128-gcm' ? 16 : 32);
            $iv = random_bytes(12);
            $aad = (string) ($options['aad'] ?? '');
            $tag = '';
            $cipher = openssl_encrypt($plaintext, $algo, $keyBytes, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
            if ($cipher === false) {
                throw new RuntimeException('crypto_encrypt_failed');
            }

            return [
                'algorithm' => $algo,
                'ciphertext' => base64_encode($cipher),
                'iv' => base64_encode($iv),
                'tag' => base64_encode($tag),
                'encoding' => 'base64',
            ];
        }
        if (in_array($algo, ['aes-256-cbc', 'aes-128-cbc'], true)) {
            $keyBytes = $this->deriveSymmetricKey($secret, $algo === 'aes-128-cbc' ? 16 : 32);
            $iv = random_bytes(16);
            $cipher = openssl_encrypt($plaintext, $algo, $keyBytes, OPENSSL_RAW_DATA, $iv);
            if ($cipher === false) {
                throw new RuntimeException('crypto_encrypt_failed');
            }

            return [
                'algorithm' => $algo,
                'ciphertext' => base64_encode($cipher),
                'iv' => base64_encode($iv),
                'encoding' => 'base64',
            ];
        }
        if ($algo === 'sodium-secretbox') {
            $keyBytes = $this->deriveSymmetricKey($secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $keyBytes);

            return [
                'algorithm' => $algo,
                'ciphertext' => base64_encode($cipher),
                'iv' => base64_encode($nonce),
                'encoding' => 'base64',
            ];
        }

        throw new RuntimeException('unsupported_crypto_algorithm:'.$algo);
    }

    /** @param array<string, mixed> $options */
    private function performDecrypt(string $keyField, string $ciphertext, string $algorithm, array $options, ?string $endpointKey): string
    {
        $algo = strtolower($algorithm);
        $encoding = (string) ($options['encoding'] ?? 'base64');
        $decode = static fn (string $v): string => $encoding === 'hex' ? (string) hex2bin($v) : (string) base64_decode($v, true);
        $cipherRaw = $decode($ciphertext);
        $ivRaw = isset($options['iv']) && is_string($options['iv']) ? $decode($options['iv']) : '';
        $tagRaw = isset($options['tag']) && is_string($options['tag']) ? $decode($options['tag']) : '';
        $aad = (string) ($options['aad'] ?? '');

        foreach ($this->resolveCandidateSecrets($keyField, $endpointKey) as $secret) {
            if (in_array($algo, ['aes-256-gcm', 'aes-128-gcm', 'chacha20-poly1305'], true)) {
                if (strlen($tagRaw) !== 16 || strlen($ivRaw) !== 12) {
                    throw new RuntimeException('crypto_invalid_aead_parameters');
                }
                $keyBytes = $this->deriveSymmetricKey($secret, $algo === 'aes-128-gcm' ? 16 : 32);
                $plain = openssl_decrypt($cipherRaw, $algo, $keyBytes, OPENSSL_RAW_DATA, $ivRaw, $tagRaw, $aad);
                if (is_string($plain)) {
                    return $plain;
                }
            } elseif (in_array($algo, ['aes-256-cbc', 'aes-128-cbc'], true)) {
                $keyBytes = $this->deriveSymmetricKey($secret, $algo === 'aes-128-cbc' ? 16 : 32);
                $plain = openssl_decrypt($cipherRaw, $algo, $keyBytes, OPENSSL_RAW_DATA, $ivRaw);
                if (is_string($plain)) {
                    return $plain;
                }
            } elseif ($algo === 'sodium-secretbox') {
                $keyBytes = $this->deriveSymmetricKey($secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
                $plain = sodium_crypto_secretbox_open($cipherRaw, $ivRaw, $keyBytes);
                if (is_string($plain)) {
                    return $plain;
                }
            } elseif (in_array($algo, ['rsa-oaep-sha256', 'rsa-oaep-sha1'], true)) {
                $plain = '';
                if (openssl_private_decrypt($cipherRaw, $plain, $secret, OPENSSL_PKCS1_OAEP_PADDING)) {
                    return $plain;
                }
            } else {
                throw new RuntimeException('unsupported_crypto_algorithm:'.$algo);
            }
        }

        throw new RuntimeException('crypto_decrypt_failed');
    }

    /** @param array<string, mixed> $options */
    private function performJweEncrypt(string $keyField, string $plaintext, array $options, ?string $endpointKey): string
    {
        $secret = $this->resolveSecret($keyField, $endpointKey);
        $alg = (string) ($options['alg'] ?? 'dir');
        $enc = (string) ($options['enc'] ?? 'A256GCM');
        if ($alg !== 'dir' || $enc !== 'A256GCM') {
            throw new RuntimeException('unsupported_jwe_algorithm');
        }
        $keyBytes = $this->deriveSymmetricKey($secret, 32);
        $headerB64 = self::b64uEncode(json_encode(['alg' => 'dir', 'enc' => 'A256GCM'], JSON_THROW_ON_ERROR));
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $keyBytes, OPENSSL_RAW_DATA, $iv, $tag, $headerB64, 16);
        if ($ciphertext === false) {
            throw new RuntimeException('jwe_encrypt_failed');
        }

        return implode('.', [$headerB64, '', self::b64uEncode($iv), self::b64uEncode($ciphertext), self::b64uEncode($tag)]);
    }

    /** @param array<string, mixed> $options */
    private function performJweDecrypt(string $keyField, string $compact, array $options, ?string $endpointKey): string
    {
        $parts = explode('.', $compact);
        if (count($parts) !== 5) {
            throw new RuntimeException('invalid_jwe_compact');
        }
        [$headerB64, , $ivB64, $cipherB64, $tagB64] = $parts;
        $header = json_decode(self::b64uDecode($headerB64), true, 16, JSON_THROW_ON_ERROR);
        if (($header['alg'] ?? null) !== 'dir' || ($header['enc'] ?? null) !== 'A256GCM') {
            throw new RuntimeException('unsupported_jwe_algorithm');
        }
        $iv = self::b64uDecode($ivB64);
        $cipher = self::b64uDecode($cipherB64);
        $tag = self::b64uDecode($tagB64);
        if (strlen($iv) !== 12 || strlen($tag) !== 16) {
            throw new RuntimeException('jwe_invalid_parameters');
        }
        foreach ($this->resolveCandidateSecrets($keyField, $endpointKey) as $secret) {
            $keyBytes = $this->deriveSymmetricKey($secret, 32);
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $keyBytes, OPENSSL_RAW_DATA, $iv, $tag, $headerB64);
            if (is_string($plain)) {
                return $plain;
            }
        }

        throw new RuntimeException('jwe_decrypt_failed');
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleResourcesRead(array $args): array
    {
        $resource = (string) ($args['resource'] ?? '');

        return match ($resource) {
            'order' => ['record' => $this->resources['orders'][$args['handle'] ?? ''] ?? null],
            'patient' => ['record' => $this->resources['patients'][$args['handle'] ?? ''] ?? null],
            'prescriber' => ['record' => $this->resources['prescribers'][$args['handle'] ?? ''] ?? null],
            'mapping' => ['record' => $this->resources['mappings'][$args['key'] ?? ''] ?? null],
            'references' => ['records' => array_values($this->resources['references'] ?? [])],
            'open_orders' => ['records' => array_values($this->resources['open_orders'] ?? []), 'next_cursor' => null],
            'catalog' => ['records' => array_values($this->resources['catalog'] ?? []), 'next_cursor' => null],
            default => ['record' => null, 'records' => []],
        };
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleStoragePut(array $args): array
    {
        $key = (string) ($args['key'] ?? '');
        $old = $this->storage[$key] ?? ['revision' => 0, 'value' => null];
        if (array_key_exists('expected_revision', $args) && $args['expected_revision'] !== null && $args['expected_revision'] !== $old['revision']) {
            throw new RuntimeException('stale_revision');
        }
        $this->storage[$key] = ['revision' => $old['revision'] + 1, 'value' => $args['value'] ?? null];

        return $this->storage[$key];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleStorageDelete(array $args): array
    {
        $key = (string) ($args['key'] ?? '');
        if (isset($this->storage[$key]) && array_key_exists('expected_revision', $args) && $args['expected_revision'] !== null && $args['expected_revision'] !== $this->storage[$key]['revision']) {
            throw new RuntimeException('stale_revision');
        }
        unset($this->storage[$key]);

        return ['deleted' => true];
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    private function resolveFakeHttpResponse(array $request): array
    {
        if (array_is_list($this->httpFakes) && $this->httpFakes !== []) {
            $next = array_shift($this->httpFakes);

            return is_callable($next) ? $next($request) : $next;
        }
        $bestPattern = null;
        $bestSpecificity = -1;
        foreach ($this->httpFakes as $pattern => $handler) {
            if (! is_string($pattern)) {
                continue;
            }
            if ($this->matchesFakeKey($pattern, $request['method'], $request['hydrated_url']) || $this->matchesFakeKey($pattern, $request['method'], $request['url'])) {
                $specificity = str_contains($pattern, '*') ? strlen(str_replace('*', '', $pattern)) : 100000 + strlen($pattern);
                if ($specificity > $bestSpecificity) {
                    $bestSpecificity = $specificity;
                    $bestPattern = $pattern;
                }
            }
        }
        if ($bestPattern !== null) {
            $handler = $this->httpFakes[$bestPattern];
            if (is_callable($handler)) {
                return $handler($request);
            }
            if (is_array($handler) && array_is_list($handler)) {
                $next = array_shift($this->httpFakes[$bestPattern]);
                if ($next === null) {
                    throw new RuntimeException('fake_http_sequence_exhausted:'.$bestPattern);
                }

                return is_callable($next) ? $next($request) : $next;
            }

            return $handler;
        }

        throw new RuntimeException('unexpected_http_request:'.$request['method'].' '.$request['hydrated_url']);
    }

    private function matchesFakeKey(string $pattern, string $method, string $url): bool
    {
        if (preg_match('/\A(GET|HEAD|POST|PUT|PATCH|DELETE)\s+(.+)\z/i', $pattern, $match) === 1) {
            if (strtoupper($match[1]) !== $method) {
                return false;
            }

            return self::matchesUrlPattern($url, $match[2]);
        }

        return self::matchesUrlPattern($url, $pattern);
    }

    private static function matchesUrlPattern(string $url, string $pattern): bool
    {
        if ($pattern === '*' || $pattern === $url) {
            return true;
        }
        $regex = '/\A'.str_replace('\*', '.*', preg_quote($pattern, '/')).'\z/';

        return preg_match($regex, $url) === 1;
    }

    private function hydrateValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->hydrateValue($v);
            }

            return $out;
        }
        if (! is_string($value) || ! str_contains($value, '{{')) {
            return $value;
        }

        return (string) preg_replace_callback('/\{\{([a-z0-9_]+)(?:([.:])([^}]+))?\}\}/', function (array $m): string {
            $kind = $m[1];
            $arg = $m[3] ?? '';

            return match ($kind) {
                'vault' => $this->vaultSecrets[$arg] ?? throw new RuntimeException('missing_vault_secret:'.$arg),
                'vault_basic' => $this->hydrateBasic($arg),
                'token' => $this->tokens[$arg]['value'] ?? throw new RuntimeException('missing_token_handle:'.$arg),
                'doc_base64' => base64_encode($this->documents[$arg] ?? throw new RuntimeException('missing_document_handle:'.$arg)),
                'ref' => $this->references[$arg] ?? $arg,
                'webhook_url' => (string) ($this->webhookEndpoints[$arg]['url'] ?? 'https://webhooks.uniscript.test/package-webhooks/'.$arg),
                'webhook_secret' => (string) ($this->webhookEndpoints[$arg]['secret'] ?? $this->vaultSecrets['webhook_signing_secret'] ?? throw new RuntimeException('missing_webhook_secret:'.$arg)),
                'webhook_public_key' => (string) ($this->webhookEndpoints[$arg]['public_key_pem'] ?? ''),
                default => $m[0],
            };
        }, $value);
    }

    private function hydrateBasic(string $spec): string
    {
        $parts = explode(':', $spec, 2);
        if (count($parts) !== 2) {
            throw new RuntimeException('invalid_vault_basic_placeholder');
        }
        $user = $this->vaultSecrets[$parts[0]] ?? throw new RuntimeException('missing_vault_secret:'.$parts[0]);
        $pass = $this->vaultSecrets[$parts[1]] ?? throw new RuntimeException('missing_vault_secret:'.$parts[1]);

        return base64_encode($user.':'.$pass);
    }

    /** @param list<string>|null $secrets */
    private function scrubSecrets(mixed $value, ?array $secrets = null): mixed
    {
        $secrets ??= array_values($this->vaultSecrets);
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->scrubSecrets($v, $secrets);
            }

            return $out;
        }
        if (! is_string($value) || $value === '') {
            return $value;
        }
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 6 && str_contains($value, $secret)) {
                $value = str_replace($secret, '[REDACTED]', $value);
            }
        }

        return $value;
    }

    private function resolveSecret(string $keyField, ?string $endpointKey): string
    {
        if ($endpointKey !== null && isset($this->webhookEndpoints[$endpointKey][$keyField]) && is_string($this->webhookEndpoints[$endpointKey][$keyField])) {
            return $this->webhookEndpoints[$endpointKey][$keyField];
        }
        if (isset($this->vaultSecrets[$keyField])) {
            return $this->vaultSecrets[$keyField];
        }

        throw new RuntimeException('missing_vault_secret:'.$keyField);
    }

    /** @return list<string> */
    private function resolveCandidateSecrets(string $keyField, ?string $endpointKey): array
    {
        $candidates = [];
        if ($endpointKey !== null && isset($this->webhookEndpoints[$endpointKey][$keyField])) {
            $candidates[] = (string) $this->webhookEndpoints[$endpointKey][$keyField];
        }
        if (isset($this->vaultSecrets[$keyField])) {
            $candidates[] = $this->vaultSecrets[$keyField];
        }
        if ($endpointKey !== null && isset($this->webhookEndpoints[$endpointKey]['previous_'.$keyField])) {
            $candidates[] = (string) $this->webhookEndpoints[$endpointKey]['previous_'.$keyField];
        }
        if (isset($this->vaultSecrets['previous_'.$keyField])) {
            $candidates[] = $this->vaultSecrets['previous_'.$keyField];
        }
        if ($candidates === []) {
            throw new RuntimeException('missing_vault_secret:'.$keyField);
        }

        return array_values(array_unique($candidates));
    }

    private function computeHmac(string $key, string $payload, string $algorithm, string $encoding): string
    {
        $raw = hash_hmac($algorithm, $payload, $key, true);

        return match (strtolower($encoding)) {
            'hex' => bin2hex($raw),
            'base64' => base64_encode($raw),
            'base64url' => self::b64uEncode($raw),
            default => throw new RuntimeException('unsupported_hmac_encoding'),
        };
    }

    private function deriveSymmetricKey(string $secret, int $bytes): string
    {
        if (strlen($secret) === $bytes) {
            return $secret;
        }
        if (strlen($secret) === $bytes * 2 && ctype_xdigit($secret)) {
            return (string) hex2bin($secret);
        }
        $decoded = base64_decode($secret, true);
        if (is_string($decoded) && strlen($decoded) === $bytes) {
            return $decoded;
        }

        return substr(hash('sha256', $secret, true), 0, $bytes);
    }

    private static function extractDotPath(array $data, string $path): mixed
    {
        $cursor = $data;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    private static function removeDotPath(array &$data, string $path): void
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $cursor = &$data;
        foreach ($segments as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return;
            }
            $cursor = &$cursor[$segment];
        }
        if (is_array($cursor) && $last !== null) {
            unset($cursor[$last]);
        }
    }

    /** @param array<string, string> $headers */
    private static function hasHeader(array $headers, string $name): bool
    {
        return self::findHeader($headers, $name) !== null;
    }

    /** @param array<string, string> $headers */
    private static function findHeader(array $headers, string $name): ?string
    {
        $target = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower($key) === $target) {
                return $value;
            }
        }

        return null;
    }

    private static function b64uEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $data): string
    {
        $pad = (4 - (strlen($data) % 4)) % 4;
        $decoded = base64_decode(strtr($data.str_repeat('=', $pad), '-_', '+/'), true);
        if (! is_string($decoded)) {
            throw new RuntimeException('invalid_base64url');
        }

        return $decoded;
    }
}
