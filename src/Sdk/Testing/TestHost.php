<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Testing;

use BadMethodCallException;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use UniScript\Integration\Invocation;
use UniScript\Integration\Manifest;
use UniScript\Integration\Platform;
use UniScript\Integration\Result;
use UniScript\Integration\Runtime;
use UniScript\Integration\ScopedServices;
use UniScript\PosSdk\Client\DocumentsClient;
use UniScript\PosSdk\Package;
use UniScript\PosSdk\Support\PdfDocumentBuilder;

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
 * @method static self withManifest(array $manifest)
 * @method self withManifest(array $manifest)
 * @method static self withPrescriptionPdf(string $contents = "%PDF-1.4\n% synthetic sender prescription\n%%EOF\n", string $source = 'sender_supplied', ?string $attachmentUuid = null, string $filename = 'prescription.pdf')
 * @method self withPrescriptionPdf(string $contents = "%PDF-1.4\n% synthetic sender prescription\n%%EOF\n", string $source = 'sender_supplied', ?string $attachmentUuid = null, string $filename = 'prescription.pdf')
 * @method static self withControlledSubstance(bool $controlled = true)
 * @method self withControlledSubstance(bool $controlled = true)
 * @method static self withNonPrescriptionOrder(bool $nonPrescription = true)
 * @method self withNonPrescriptionOrder(bool $nonPrescription = true)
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

    /** @var array<string, array{attachment_uuid: string, source: string, filename: string, content_type: string}> */
    private array $documentMeta = [];

    private ?string $prescriptionPdfHandle = null;

    private bool $hasSenderSuppliedPrescriptionPdf = false;

    private bool $controlledSubstance = false;

    private bool $nonPrescriptionOrder = false;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $renderedDocuments = [];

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
        'withManifest' => 'applyManifest',
        'withPrescriptionPdf' => 'applyPrescriptionPdf',
        'withControlledSubstance' => 'applyControlledSubstance',
        'withNonPrescriptionOrder' => 'applyNonPrescriptionOrder',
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

    public function documentContents(string $docHandle): ?string
    {
        try {
            return $this->resolveStoredDocument($docHandle)['contents'];
        } catch (RuntimeException) {
            return null;
        }
    }

    /** @return list<array<string, mixed>> */
    public function renderedDocuments(): array
    {
        $all = [];
        foreach ($this->renderedDocuments as $orderDocs) {
            foreach ($orderDocs as $doc) {
                $all[] = $doc;
            }
        }

        return $all;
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

    /** @param array<string, string|array<string, mixed>> $documents */
    private function applyDocuments(array $documents): void
    {
        foreach ($documents as $handle => $entry) {
            $key = (string) $handle;
            if (is_array($entry)) {
                $contents = (string) ($entry['contents'] ?? '');
                $source = (string) ($entry['source'] ?? 'sender_supplied');
                $filename = (string) ($entry['filename'] ?? 'document.pdf');
                $contentType = (string) ($entry['content_type'] ?? 'application/pdf');
                $uuid = isset($entry['attachment_uuid']) && is_string($entry['attachment_uuid'])
                    ? $entry['attachment_uuid']
                    : self::extractAttachmentUuid($key);
                $this->documents[$key] = $contents;
                $this->documentMeta[$key] = [
                    'attachment_uuid' => $uuid,
                    'source' => $source,
                    'filename' => $filename,
                    'content_type' => $contentType,
                ];
                if (($entry['prescription_pdf'] ?? false) === true) {
                    $this->prescriptionPdfHandle = $key;
                    $this->hasSenderSuppliedPrescriptionPdf = $source === 'sender_supplied';
                }

                continue;
            }
            $this->documents[$key] = (string) $entry;
            $this->documentMeta[$key] = [
                'attachment_uuid' => self::extractAttachmentUuid($key),
                'source' => 'sender_supplied',
                'filename' => 'document.pdf',
                'content_type' => 'application/pdf',
            ];
        }
    }

    /** @param array<string, mixed> $manifest */
    private function applyManifest(array $manifest): void
    {
        $this->manifest = $manifest;
    }

    private function applyPrescriptionPdf(
        string $contents = "%PDF-1.4\n% synthetic sender prescription\n%%EOF\n",
        string $source = 'sender_supplied',
        ?string $attachmentUuid = null,
        string $filename = 'prescription.pdf',
    ): void {
        if (! in_array($source, ['sender_supplied', 'system_generated', 'package_generated'], true)) {
            throw new InvalidArgumentException('invalid_prescription_pdf_source');
        }
        $uuid = $attachmentUuid ?? self::deterministicUuid('test-rx-pdf|'.$source.'|'.hash('sha256', $contents));
        $handle = DocumentsClient::HANDLE_PREFIX.$uuid;
        $this->documents[$handle] = $contents;
        $this->documentMeta[$handle] = [
            'attachment_uuid' => $uuid,
            'source' => $source,
            'filename' => $filename,
            'content_type' => 'application/pdf',
        ];
        $this->prescriptionPdfHandle = $handle;
        $this->hasSenderSuppliedPrescriptionPdf = $source === 'sender_supplied';
    }

    private function applyControlledSubstance(bool $controlled = true): void
    {
        $this->controlledSubstance = $controlled;
    }

    private function applyNonPrescriptionOrder(bool $nonPrescription = true): void
    {
        $this->nonPrescriptionOrder = $nonPrescription;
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
            'documents.resolve_prescription_pdf' => $this->handleResolvePrescriptionPdf($args, $invocation),
            'documents.render_pdf' => $this->handleRenderPdf($args, $invocation),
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

        $transmittedDocuments = [];
        $hydratedUrl = $this->hydrateValue($url, $transmittedDocuments);
        $query = isset($args['query']) && is_array($args['query']) ? $this->hydrateValue($args['query'], $transmittedDocuments) : [];
        if ($query !== []) {
            $hydratedUrl .= (str_contains($hydratedUrl, '?') ? '&' : '?').http_build_query($query);
        }
        $headers = isset($args['headers']) && is_array($args['headers']) ? $args['headers'] : [];
        $hydratedHeaders = $this->hydrateValue($headers, $transmittedDocuments);
        $body = $args['body'] ?? ($args['multipart'] ?? null);
        $hydratedBody = isset($args['multipart']) && is_array($args['multipart'])
            ? $this->hydrateMultipart($args['multipart'], $transmittedDocuments)
            : $this->hydrateValue($body, $transmittedDocuments);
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
            'document_handles' => array_values(array_unique($transmittedDocuments)),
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
            $captures = array_is_list($args['capture_secret']) ? $args['capture_secret'] : [$args['capture_secret']];
            $captured = 0;
            foreach ($captures as $capture) {
                $targetField = (string) ($capture['field'] ?? '');
                $jsonPath = (string) ($capture['json_path'] ?? '');
                $decoded = json_decode($respBody, true);
                $extracted = $targetField !== '' && $jsonPath !== '' && is_array($decoded) ? self::extractDotPath($decoded, $jsonPath) : null;
                if (is_string($extracted) && $extracted !== '') {
                    $this->vaultSecrets[$targetField] = $extracted;
                    self::removeDotPath($decoded, $jsonPath);
                    $respBody = json_encode($decoded, JSON_THROW_ON_ERROR);
                    $captured++;
                }
            }
            $secretRotated = $captured > 0 && $captured === count($captures);
        }

        // Scrub both pre-rotation and post-rotation vaulted secrets from returned responses (mirroring PackageEgressProxy).
        $allSecrets = array_values(array_unique([...$secretsBeforeRotation, ...array_values($this->vaultSecrets)]));
        $scrubbedBody = $this->scrubSecrets($respBody, $allSecrets);
        $scrubbedHeaders = $this->scrubSecrets($respHeaders, $allSecrets);

        $record['status'] = $status;
        $record['effect'] = $args['effect'] ?? null;
        $record['capture_reference'] = $args['capture_reference'] ?? null;
        $this->httpCalls[] = $record;
        if ($status >= 200 && $status < 300 && is_array($args['capture_reference'] ?? null)) {
            $this->captureReferences($args['capture_reference'], $scrubbedBody);
        }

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

    /**
     * The host saves these ids as soon as the response arrives, before the package continues.
     *
     * @param  list<array<string, mixed>>  $captures
     */
    private function captureReferences(array $captures, string $body): void
    {
        $decoded = json_decode($body, true);
        foreach (is_array($decoded) ? $captures : [] as $capture) {
            foreach ($capture['id_paths'] ?? [] as $path) {
                $id = self::extractDotPath($decoded, (string) $path);
                if ((is_string($id) || is_int($id)) && (string) $id !== '') {
                    $this->resources['references'][] = [
                        'kind' => $capture['kind'], 'entity_handle' => $capture['entity'], 'external_reference' => (string) $id,
                        'data' => array_map(static fn (string $dataPath): mixed => self::extractDotPath($decoded, $dataPath), $capture['data'] ?? []),
                    ];
                    break;
                }
            }
        }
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
            'query' => $args['query'] ?? [],
            'headers' => $args['headers'] ?? [],
            'content_type' => $args['content_type'] ?? 'json',
            'body' => $args['body'] ?? [],
            'mutating' => false,
        ], $invocation);
        if (in_array($httpReply['status'], [401, 403], true)) {
            return ['status' => $httpReply['status']];
        }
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
        foreach ($args['values'] ?? [] as $name => $path) {
            $value = self::extractDotPath($decoded, (string) $path);
            if (! (is_string($value) || is_int($value)) || (string) $value === '') {
                throw new RuntimeException('token_value_missing');
            }
            $this->tokens[$handle.'.'.$name] = $this->tokens[$cacheKey.'.'.$name] = ['value' => (string) $value, 'expires_at' => $expiresAt];
        }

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
            'references' => ['records' => array_values(array_filter($this->resources['references'] ?? [], static fn (array $record): bool => array_all(
                array_intersect_key((array) ($args['filter'] ?? []), ['kind' => true, 'entity_handle' => true, 'line_key' => true]),
                static fn (mixed $expected, string $key): bool => ! array_key_exists($key, $record) || $record[$key] === $expected,
            )))],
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

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleResolvePrescriptionPdf(array $args, Invocation $invocation): array
    {
        if (array_diff(array_keys($args), ['generate_if_missing']) !== []) {
            throw new RuntimeException('package_document_arguments_invalid');
        }
        $generateIfMissing = $args['generate_if_missing'] ?? false;
        if (! is_bool($generateIfMissing)) {
            throw new RuntimeException('package_document_arguments_invalid');
        }

        if ($this->prescriptionPdfHandle !== null && isset($this->documents[$this->prescriptionPdfHandle])) {
            $handle = $this->prescriptionPdfHandle;
            $contents = $this->documents[$handle];
            if (! str_starts_with($contents, '%PDF-')) {
                throw new RuntimeException('package_document_unavailable');
            }
            $meta = $this->documentMeta[$handle] ?? [
                'attachment_uuid' => self::extractAttachmentUuid($handle),
                'source' => 'sender_supplied',
            ];
            $source = $meta['source'];

            return [
                'doc_handle' => $handle,
                'attachment_uuid' => $meta['attachment_uuid'],
                'sha256' => hash('sha256', $contents),
                'bytes' => strlen($contents),
                'source' => $source,
                'system_generated' => $source !== 'sender_supplied',
            ];
        }

        if ($generateIfMissing) {
            if ($this->controlledSubstance) {
                throw new RuntimeException('package_pdf_controlled_substance_refused');
            }

            $orderScope = self::resolveOrderScope($invocation);
            $uuid = self::deterministicUuid('test-system-rx-pdf|'.$orderScope);
            $handle = DocumentsClient::HANDLE_PREFIX.$uuid;
            $lines = ['System Generated Prescription PDF', 'Order Scope: '.$orderScope];
            if ($this->nonPrescriptionOrder) {
                array_unshift($lines, 'SYSTEM-GENERATED ORDER SUMMARY - NOT PRESCRIBER-SIGNED');
            }
            $contents = self::buildSyntheticPdf($lines);
            $this->documents[$handle] = $contents;
            $this->documentMeta[$handle] = [
                'attachment_uuid' => $uuid,
                'source' => 'system_generated',
                'filename' => 'system-prescription.pdf',
                'content_type' => 'application/pdf',
            ];
            $this->prescriptionPdfHandle = $handle;

            return [
                'doc_handle' => $handle,
                'attachment_uuid' => $uuid,
                'sha256' => hash('sha256', $contents),
                'bytes' => strlen($contents),
                'source' => 'system_generated',
                'system_generated' => true,
            ];
        }

        throw new RuntimeException('package_prescription_pdf_unavailable');
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function handleRenderPdf(array $args, Invocation $invocation): array
    {
        $documentsManifest = is_array($this->manifest['documents'] ?? null) ? $this->manifest['documents'] : null;
        $allowedRoles = is_array($documentsManifest) ? ($documentsManifest['allowed_document_roles'] ?? []) : [];

        if (! is_array($documentsManifest)
            || ($documentsManifest['allow_package_pdf_generation'] ?? false) !== true
            || ! is_array($allowedRoles)) {
            throw new RuntimeException('package_pdf_generation_not_permitted');
        }

        $documentRole = $args['document_role'] ?? null;
        if (! is_string($documentRole)
            || ! in_array($documentRole, Manifest::V3_DOCUMENT_ROLES, true)
            || ! in_array($documentRole, $allowedRoles, true)) {
            throw new RuntimeException('package_pdf_role_not_allowed');
        }

        $documentKey = $args['document_key'] ?? $documentRole;
        if (! is_string($documentKey) || preg_match('/\A[a-z][a-z0-9._:-]{0,63}\z/D', $documentKey) !== 1) {
            throw new RuntimeException('package_pdf_document_key_invalid');
        }

        $mode = $args['mode'] ?? null;
        if (! in_array($mode, ['structured', 'html'], true)) {
            throw new RuntimeException('package_pdf_mode_invalid');
        }

        $summaryLines = [];
        if ($mode === 'structured') {
            try {
                $validated = PdfDocumentBuilder::validateRenderArguments($args);
            } catch (InvalidArgumentException $exception) {
                throw new RuntimeException($exception->getMessage(), previous: $exception);
            }
            $paper = $validated['paper'];
            $orientation = $validated['orientation'];
            $summaryLines[] = $validated['title'];
            if ($validated['subtitle'] !== null) {
                $summaryLines[] = $validated['subtitle'];
            }
            if ($validated['banner'] !== null) {
                $summaryLines[] = $validated['banner'];
            }
            foreach ($validated['metadata'] as $pair) {
                $summaryLines[] = $pair['label'].': '.$pair['value'];
            }
            foreach ($validated['sections'] as $section) {
                if ($section['heading'] !== null) {
                    $summaryLines[] = $section['heading'];
                }
                foreach ($section['key_values'] as $pair) {
                    $summaryLines[] = $pair['label'].': '.$pair['value'];
                }
                foreach ($section['paragraphs'] as $paragraph) {
                    $summaryLines[] = $paragraph;
                }
                if ($section['table'] !== null) {
                    $summaryLines[] = implode(' | ', $section['table']['columns']);
                    foreach ($section['table']['rows'] as $row) {
                        $summaryLines[] = implode(' | ', $row);
                    }
                }
            }
            foreach ($validated['notes'] as $note) {
                $summaryLines[] = 'Note: '.$note;
            }
            if ($validated['footer'] !== null) {
                $summaryLines[] = $validated['footer'];
            }
        } else {
            if (array_diff(array_keys($args), ['mode', 'document_role', 'document_key', 'paper', 'orientation', 'html']) !== []) {
                throw new RuntimeException('package_pdf_arguments_invalid');
            }
            $paper = $args['paper'] ?? 'letter';
            $orientation = $args['orientation'] ?? 'portrait';
            if (! is_string($paper) || ! in_array($paper, PdfDocumentBuilder::PAPERS, true)) {
                throw new RuntimeException('package_pdf_layout_invalid');
            }
            if (! is_string($orientation) || ! in_array($orientation, PdfDocumentBuilder::ORIENTATIONS, true)) {
                throw new RuntimeException('package_pdf_layout_invalid');
            }
            $html = $args['html'] ?? null;
            if (! is_string($html) || trim($html) === '') {
                throw new RuntimeException('package_pdf_html_required');
            }
            if (strlen($html) > PdfDocumentBuilder::MAX_INPUT_BYTES) {
                throw new RuntimeException('package_pdf_input_too_large');
            }
            $sanitizedText = self::assertAndSummarizeSafeHtml($html);
            $summaryLines[] = $sanitizedText;
        }

        $requireNonPrescriptionBanner = false;
        if ($documentRole === 'prescription_pdf') {
            if ($this->controlledSubstance) {
                throw new RuntimeException('package_pdf_controlled_substance_refused');
            }
            if ($this->hasSenderSuppliedPrescriptionPdf) {
                throw new RuntimeException('package_pdf_supplied_document_exists');
            }
            $requireNonPrescriptionBanner = $this->nonPrescriptionOrder;
        }

        $orderScope = self::resolveOrderScope($invocation);
        if (isset($this->renderedDocuments[$orderScope][$documentKey])) {
            $existing = $this->renderedDocuments[$orderScope][$documentKey];
            if ($existing['document_role'] !== $documentRole) {
                throw new RuntimeException('package_pdf_document_key_conflict');
            }

            return [
                'doc_handle' => $existing['doc_handle'],
                'attachment_uuid' => $existing['attachment_uuid'],
                'sha256' => $existing['sha256'],
                'bytes' => $existing['bytes'],
                'document_role' => $existing['document_role'],
                'document_key' => $existing['document_key'],
                'reused' => true,
            ];
        }

        $maxDocs = is_int($documentsManifest['max_documents_per_order'] ?? null)
            ? min(Manifest::V3_MAX_DOCUMENTS_PER_ORDER, max(1, $documentsManifest['max_documents_per_order']))
            : Manifest::V3_MAX_DOCUMENTS_PER_ORDER;
        $existingCount = count($this->renderedDocuments[$orderScope] ?? []);
        if ($existingCount >= $maxDocs) {
            throw new RuntimeException('package_pdf_limit_exceeded');
        }

        if ($requireNonPrescriptionBanner) {
            array_unshift($summaryLines, 'SYSTEM-GENERATED ORDER SUMMARY - NOT PRESCRIBER-SIGNED');
        }
        $summaryLines[] = 'Role: '.$documentRole.' | Key: '.$documentKey.' | Layout: '.$paper.'/'.$orientation;

        $uuid = self::deterministicUuid('test-package-pdf|'.$orderScope.'|'.$documentKey);
        $handle = DocumentsClient::HANDLE_PREFIX.$uuid;
        $contents = self::buildSyntheticPdf($summaryLines);
        $sha256 = hash('sha256', $contents);
        $bytes = strlen($contents);

        $this->documents[$handle] = $contents;
        $this->documentMeta[$handle] = [
            'attachment_uuid' => $uuid,
            'source' => 'package_generated',
            'filename' => 'package-'.$documentRole.'.pdf',
            'content_type' => 'application/pdf',
        ];
        if ($documentRole === 'prescription_pdf' && $this->prescriptionPdfHandle === null) {
            $this->prescriptionPdfHandle = $handle;
        }

        $this->renderedDocuments[$orderScope][$documentKey] = [
            'order_scope' => $orderScope,
            'doc_handle' => $handle,
            'attachment_uuid' => $uuid,
            'sha256' => $sha256,
            'bytes' => $bytes,
            'document_role' => $documentRole,
            'document_key' => $documentKey,
            'mode' => $mode,
            'paper' => $paper,
            'orientation' => $orientation,
            'mandatory_non_prescription_banner' => $requireNonPrescriptionBanner,
            'contents' => $contents,
        ];

        return [
            'doc_handle' => $handle,
            'attachment_uuid' => $uuid,
            'sha256' => $sha256,
            'bytes' => $bytes,
            'document_role' => $documentRole,
            'document_key' => $documentKey,
            'reused' => false,
        ];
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

    /** @param list<string> $transmittedDocuments */
    private function hydrateValue(mixed $value, array &$transmittedDocuments = []): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->hydrateValue($v, $transmittedDocuments);
            }

            return $out;
        }
        if (! is_string($value) || ! str_contains($value, '{{')) {
            return $value;
        }

        return (string) preg_replace_callback('/\{\{([a-z0-9_]+)(?:([.:])([^}]+))?\}\}/', function (array $m) use (&$transmittedDocuments): string {
            $kind = $m[1];
            $arg = $m[3] ?? '';

            return match ($kind) {
                'vault' => $this->vaultSecrets[$arg] ?? throw new RuntimeException('missing_vault_secret:'.$arg),
                'vault_basic' => $this->hydrateBasic($arg),
                'token' => $this->tokens[$arg]['value'] ?? throw new RuntimeException('missing_token_handle:'.$arg),
                'doc_base64' => $this->hydrateDocBase64($arg, $transmittedDocuments),
                'ref' => $this->references[$arg] ?? $arg,
                'oauth' => $this->vaultSecrets['oauth_access_token'] ?? 'test-oauth-access-token',
                'webhook_url' => (string) ($this->webhookEndpoints[$arg]['url'] ?? 'https://webhooks.uniscript.test/package-webhooks/'.$arg),
                'webhook_secret' => (string) ($this->webhookEndpoints[$arg]['secret'] ?? $this->vaultSecrets['webhook_signing_secret'] ?? throw new RuntimeException('missing_webhook_secret:'.$arg)),
                'webhook_public_key' => (string) ($this->webhookEndpoints[$arg]['public_key_pem'] ?? ''),
                default => $m[0],
            };
        }, $value);
    }

    /**
     * @param  array<int|string, mixed>  $parts
     * @param  list<string>  $transmittedDocuments
     * @return list<mixed>
     */
    private function hydrateMultipart(array $parts, array &$transmittedDocuments): array
    {
        $hydrated = [];
        foreach ($parts as $part) {
            if (! is_array($part)) {
                $hydrated[] = $this->hydrateValue($part, $transmittedDocuments);

                continue;
            }
            $entry = ['name' => (string) ($part['name'] ?? '')];
            $partHeaders = isset($part['headers']) && is_array($part['headers'])
                ? $this->hydrateValue($part['headers'], $transmittedDocuments)
                : [];

            if (isset($part['doc_handle']) && is_string($part['doc_handle'])) {
                $doc = $this->resolveStoredDocument($part['doc_handle']);
                $transmittedDocuments[] = $part['doc_handle'];
                $entry['doc_handle'] = $part['doc_handle'];
                $entry['contents'] = $doc['contents'];
                $entry['filename'] = (string) ($part['filename'] ?? $doc['filename']);
                $contentType = (string) ($part['content_type'] ?? $doc['content_type']);
                $entry['content_type'] = $contentType;
                $partHeaders = ['Content-Type' => $contentType, ...$partHeaders];
            } else {
                $entry['contents'] = (string) $this->hydrateValue((string) ($part['contents'] ?? ''), $transmittedDocuments);
                if (isset($part['filename']) && is_string($part['filename']) && $part['filename'] !== '') {
                    $entry['filename'] = $part['filename'];
                }
                if (isset($part['content_type']) && is_string($part['content_type']) && $part['content_type'] !== '') {
                    $entry['content_type'] = $part['content_type'];
                    $partHeaders = ['Content-Type' => $part['content_type'], ...$partHeaders];
                }
            }

            if ($partHeaders !== []) {
                $entry['headers'] = $partHeaders;
            }
            $hydrated[] = $entry;
        }

        return $hydrated;
    }

    /** @param list<string> $transmittedDocuments */
    private function hydrateDocBase64(string $handle, array &$transmittedDocuments): string
    {
        $doc = $this->resolveStoredDocument($handle);
        $transmittedDocuments[] = $handle;

        return base64_encode($doc['contents']);
    }

    /** @return array{contents: string, filename: string, content_type: string} */
    private function resolveStoredDocument(string $handle): array
    {
        $candidates = [$handle];
        if (str_starts_with($handle, DocumentsClient::HANDLE_PREFIX)) {
            $candidates[] = substr($handle, strlen(DocumentsClient::HANDLE_PREFIX));
        } else {
            $candidates[] = DocumentsClient::HANDLE_PREFIX.$handle;
        }

        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $this->documents)) {
                $meta = $this->documentMeta[$candidate] ?? null;

                return [
                    'contents' => $this->documents[$candidate],
                    'filename' => $meta['filename'] ?? 'document.pdf',
                    'content_type' => $meta['content_type'] ?? 'application/pdf',
                ];
            }
        }

        throw new RuntimeException('missing_document_handle:'.$handle);
    }

    private static function resolveOrderScope(Invocation $invocation): string
    {
        $input = $invocation->input();
        $order = is_array($input['order'] ?? null) ? $input['order'] : [];
        $orderId = (string) ($order['order_id'] ?? $order['uuid'] ?? $input['order_id'] ?? $invocation->envelope['connection_id'] ?? 'default-order');
        $routeVersion = (string) ($invocation->envelope['routing_revision'] ?? '1');

        return $orderId.'|'.$routeVersion;
    }

    private static function extractAttachmentUuid(string $handle): string
    {
        if (str_starts_with($handle, DocumentsClient::HANDLE_PREFIX)) {
            return substr($handle, strlen(DocumentsClient::HANDLE_PREFIX));
        }

        return $handle;
    }

    private static function deterministicUuid(string $seed): string
    {
        $hex = hash('sha256', $seed);

        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }

    /** @param list<string> $lines */
    private static function buildSyntheticPdf(array $lines): string
    {
        $sanitizedLines = [];
        foreach ($lines as $line) {
            $clean = preg_replace('/[^\x20-\x7E]/', ' ', $line) ?? '';
            $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '');
            if ($clean !== '') {
                $sanitizedLines[] = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], substr($clean, 0, 200));
            }
        }
        if ($sanitizedLines === []) {
            $sanitizedLines[] = 'UniScript Synthetic Document';
        }
        $streamLines = ['BT', '/F1 11 Tf', '50 750 Td'];
        foreach ($sanitizedLines as $idx => $escaped) {
            if ($idx > 0) {
                $streamLines[] = '0 -14 Td';
            }
            $streamLines[] = '('.$escaped.') Tj';
        }
        $streamLines[] = 'ET';
        $stream = implode("\n", $streamLines);

        return "%PDF-1.4\n"
            ."1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            ."2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            ."3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >> endobj\n"
            .'4 0 obj << /Length '.strlen($stream)." >> stream\n".$stream."\nendstream endobj\n"
            ."5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n"
            ."%%EOF\n";
    }

    private static function assertAndSummarizeSafeHtml(string $html): string
    {
        if (str_contains($html, "\0") || str_contains($html, '<?')) {
            throw new RuntimeException('package_pdf_unsafe_html');
        }
        $dangerousPatterns = [
            '/<\s*(?:script|iframe|object|embed|link|meta|base|form|input|textarea|select|button|audio|video|svg|math|applet|frame|frameset|img)\b/i',
            '/\b(?:javascript|vbscript)\s*:/i',
            '/\bon[a-z]+\s*=/i',
            '/@\s*import\b/i',
            '/url\s*\(\s*[\'"]?\s*(?:https?:|file:|ftp:|php:|phar:|data:|\/\/)/i',
            '/\bfile:\/\//i',
            '/expression\s*\(/i',
            '/-moz-binding\b/i',
        ];
        foreach ($dangerousPatterns as $pattern) {
            if (preg_match($pattern, $html) === 1) {
                throw new RuntimeException('package_pdf_unsafe_html');
            }
        }

        $allowedTags = [
            'html', 'head', 'body', 'style',
            'div', 'span', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
            'ul', 'ol', 'li',
            'strong', 'b', 'em', 'i', 'u', 'small', 'br', 'hr',
            'section', 'header', 'footer', 'article', 'main',
            'dl', 'dt', 'dd', 'pre', 'code', 'blockquote',
            'caption', 'colgroup', 'col',
        ];
        $allowedAttrs = [
            'class', 'id', 'style', 'colspan', 'rowspan', 'scope',
            'align', 'valign', 'width', 'height', 'cellpadding', 'cellspacing', 'border',
            'lang', 'dir',
        ];

        $previousErrors = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $withoutDoctype = preg_replace('/\A\s*<!DOCTYPE\s+html\s*>/i', '', $html);
            $source = is_string($withoutDoctype) ? $withoutDoctype : $html;
            $wrapped = preg_match('/<\s*html\b/i', $source) === 1 ? $source : '<html><body>'.$source.'</body></html>';
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || ! $dom->documentElement instanceof DOMElement) {
                throw new RuntimeException('package_pdf_unsafe_html');
            }
            $nodes = $dom->getElementsByTagName('*');
            foreach ($nodes as $node) {
                $tag = strtolower($node->tagName);
                if (! in_array($tag, $allowedTags, true)) {
                    throw new RuntimeException('package_pdf_unsafe_html');
                }
                if ($tag === 'style') {
                    self::assertSafeCss($node->textContent);
                }
                if ($node->hasAttributes()) {
                    foreach ($node->attributes as $attr) {
                        $attrName = strtolower($attr->name);
                        if (str_starts_with($attrName, 'on') || ! in_array($attrName, $allowedAttrs, true)) {
                            throw new RuntimeException('package_pdf_unsafe_html');
                        }
                        if ($attrName === 'style') {
                            self::assertSafeCss($attr->value);
                        }
                    }
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        $text = trim(preg_replace('/\s+/', ' ', strip_tags($html)) ?? '');

        return $text !== '' ? substr($text, 0, 200) : 'Sanitized HTML Document';
    }

    private static function assertSafeCss(string $css): void
    {
        if (str_contains($css, "\0")) {
            throw new RuntimeException('package_pdf_unsafe_html');
        }
        $withoutComments = preg_replace('/\/\*.*?\*\//s', '', $css);
        $cleaned = is_string($withoutComments) ? $withoutComments : $css;
        $normalized = preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})\s?/',
            static function (array $match): string {
                $codePoint = (int) hexdec($match[1]);
                if ($codePoint <= 0 || $codePoint > 0x10FFFF) {
                    return '';
                }

                return mb_chr($codePoint, 'UTF-8') ?: '';
            },
            $cleaned,
        );
        $normalized = is_string($normalized) ? $normalized : $cleaned;
        $normalized = preg_replace('/\\\\([^\r\n\f0-9a-fA-F])/', '$1', $normalized) ?? $normalized;
        if (str_contains($normalized, '<')) {
            throw new RuntimeException('package_pdf_unsafe_html');
        }
        foreach ([
            '/@\s*import\b/i',
            '/@\s*font-face\b/i',
            '/url\s*\(/i',
            '/expression\s*\(/i',
            '/-moz-binding\b/i',
            '/behavior\s*:/i',
            '/javascript\s*:/i',
            '/vbscript\s*:/i',
            '/file\s*:/i',
            '/<\s*\/?\s*style\b/i',
            '/uniscript-mandatory-banner/i',
        ] as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                throw new RuntimeException('package_pdf_unsafe_html');
            }
        }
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
