<?php

declare(strict_types=1);

namespace UniScript\Integration;

use InvalidArgumentException;
use stdClass;

final class Manifest
{
    public const array V3_CANONICAL_EVENTS = [
        'package.describe',
        'connection.validate',
        'connection.test',
        'connection.health_check',
        'order.validate',
        'order.submit',
        'order.reship',
        'order.refill',
        'order.transfer',
        'order.cancel',
        'order.amend_status',
        'order.amend_shipping',
        'order.document_attach',
        'order.hold_changed',
        'order.reconcile',
        'webhook.authenticate',
        'webhook.received',
        'catalog.sync',
        'catalog.search',
        'catalog.preview',
        'entity.search',
        'entity.list',
        'entity.create',
        'entity.sync',
        'reference.sync',
        'pricing.quote',
        'schedule.tick',
        'domain.event',
        'ui.render',
        'action.invoke',
    ];

    public const array V3_WEBHOOK_AUTH_MODES = ['basic', 'bearer', 'header_secret', 'query_secret', 'hmac', 'package_verifier'];

    public const array V3_WEBHOOK_ENCRYPTION_MODES = ['none', 'symmetric', 'asymmetric', 'host_keypair', 'jwe', 'custom'];

    public const array V3_CRYPTO_ALGORITHMS = ['aes-256-gcm', 'aes-256-cbc', 'aes-128-gcm', 'aes-128-cbc', 'chacha20-poly1305', 'rsa-oaep-sha256', 'rsa-oaep-sha1', 'jwe', 'sodium-secretbox', 'sodium-sealed-box', 'pgp'];

    public const array V3_DOCUMENT_PRESCRIPTION_MODES = ['required', 'optional', 'none'];

    public const array V3_DOCUMENT_ROLES = ['prescription_pdf', 'order_cover_sheet', 'fulfillment_packet', 'packing_slip'];

    public const int V3_MAX_DOCUMENTS_PER_ORDER = 4;

    public static function isV3(array $manifest): bool
    {
        return ($manifest['manifest_version'] ?? null) === 3;
    }

    public static function manifestFile(string $root): string
    {
        $hasV3 = file_exists($root.'/manifest.json') || is_link($root.'/manifest.json');
        $hasLegacy = file_exists($root.'/integration.json') || is_link($root.'/integration.json');
        if ($hasV3 && $hasLegacy) {
            throw new InvalidArgumentException('ambiguous_manifest');
        }

        return $hasV3 ? 'manifest.json' : 'integration.json';
    }

    public static function read(string $root): array
    {
        $file = self::manifestFile($root);
        if ($file === 'manifest.json') {
            return self::readV3($root);
        }

        $json = @file_get_contents($root.'/integration.json');
        if ($json === false || strlen($json) > 65536) {
            throw new InvalidArgumentException('manifest_unreadable');
        }
        $manifest = JsonDocument::decode($json, true);
        $contract = HostContract::read();
        if (($manifest['manifest_version'] ?? null) === 2 && is_array($manifest['operations'] ?? null)) {
            self::tools($manifest, $contract['manifest']);
        }
        self::metadata($manifest, JsonDocument::decode($json), $contract);
        $keys = ['manifest_version', 'package_id', 'publisher', 'integration_key', 'display_name', 'vendor_family', 'version', 'sdk_version', 'protocol_version', 'runtime', 'operations', 'capabilities', 'support'];
        $version = $manifest['manifest_version'] ?? null;
        $required = $keys;
        if ($version === 2) {
            $required = [...$required, 'configuration_schema', 'credential_schema'];
            $keys = [...$keys, 'configuration_schema', 'credential_schema', 'resource_schemas', 'ui', 'health', 'order_fields', 'api_permissions'];
        }
        if (! is_array($manifest) || array_diff($required, array_keys($manifest)) !== [] || array_diff(array_keys($manifest), $keys) !== []) {
            throw new InvalidArgumentException('manifest_fields');
        }
        if (! in_array($manifest['manifest_version'], [1, 2], true) || $manifest['protocol_version'] !== '1' || $manifest['sdk_version'] !== '^1.0' || ! str_starts_with($manifest['package_id'], $manifest['publisher'].'/')) {
            throw new InvalidArgumentException('manifest_identity');
        }
        if (($manifest['runtime']['php'] ?? null) !== '^8.4' || ($manifest['runtime']['profile'] ?? null) !== 'standard') {
            throw new InvalidArgumentException('manifest_runtime');
        }
        self::path($manifest['runtime']['entrypoint']);
        if (! is_file($root.'/'.$manifest['runtime']['entrypoint'])) {
            throw new InvalidArgumentException('missing_entrypoint');
        }
        $seen = [];
        foreach ($manifest['operations'] as $operation) {
            if (! is_string($operation['key'] ?? null) || isset($seen[$operation['key']]) || ! preg_match('/\A[a-z][a-z0-9]*(?:\.[a-z][a-z0-9_]*)+\z/D', $operation['key'])) {
                throw new InvalidArgumentException('invalid_operation');
            }
            $seen[$operation['key']] = true;
            foreach (['input_schema', 'output_schema'] as $field) {
                self::path($operation[$field]);
                if (! is_file($root.'/'.$operation[$field])) {
                    throw new InvalidArgumentException('missing_schema');
                }
                JsonDocument::decode(file_get_contents($root.'/'.$operation[$field]), true);
            }
        }
        if (isset($seen['orders.reship']) && ($version !== 2 || ! isset($seen['orders.submit']))) {
            throw new InvalidArgumentException('manifest_reship_requires_v2_orders_submit');
        }
        if ($version === 2) {
            $object = JsonDocument::decode($json);
            foreach (['configuration_schema' => false, 'credential_schema' => true] as $field => $credentials) {
                self::schemaFile($root, $manifest[$field], $credentials);
            }
            if (property_exists($object, 'resource_schemas')) {
                if (! $object->resource_schemas instanceof stdClass || count(get_object_vars($object->resource_schemas)) > 50) {
                    throw new InvalidArgumentException('resource_schemas_object');
                }
                foreach (get_object_vars($object->resource_schemas) as $name => $path) {
                    if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $name)) {
                        throw new InvalidArgumentException('resource_schema_name');
                    }
                    self::schemaFile($root, $path, false, true);
                    MappingSchemaPolicy::assertSafe(JsonDocument::decode(file_get_contents($root.'/'.$path)), array_keys(get_object_vars(JsonDocument::decode(file_get_contents($root.'/'.$manifest['credential_schema']))->properties)), $name);
                }
            }
        }
        StaticUi::inspect($root, $manifest);
        $requirements = HostRequirements::read($root);
        if (($requirements['contract_version'] ?? 1) === 2 && $requirements['package_id'] !== $manifest['package_id']) {
            throw new InvalidArgumentException('host_requirements_package_ownership');
        }
        foreach (['composer.json', 'composer.lock'] as $file) {
            JsonDocument::decode(file_get_contents($root.'/'.$file), true);
        }

        return $manifest;
    }

    /** Resolve an inline schema object or relative .json file path to a stdClass definition. */
    public static function resolveSchema(string $root, mixed $entry): ?stdClass
    {
        if ($entry === null) {
            return null;
        }
        if ($entry instanceof stdClass) {
            return $entry;
        }
        if (is_array($entry)) {
            $schema = JsonDocument::decode(json_encode($entry, JSON_THROW_ON_ERROR));
            // PHP arrays cannot tell an empty object from an empty list, and a package may ask for no fields.
            if ($schema instanceof stdClass && ($schema->properties ?? null) === []) {
                $schema->properties = new stdClass;
            }

            return $schema;
        }
        if (! is_string($entry) || ! str_ends_with($entry, '.json')) {
            throw new InvalidArgumentException('configuration_schema_path');
        }
        self::path($entry);
        $file = realpath($root.'/'.$entry);
        $base = realpath($root);
        if ($file === false || $base === false || ! str_starts_with($file, $base.DIRECTORY_SEPARATOR) || is_link($root.'/'.$entry) || ! is_file($file) || filesize($file) > 262144) {
            throw new InvalidArgumentException('configuration_schema_file');
        }
        $decoded = JsonDocument::decode(file_get_contents($file));
        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException('configuration_schema_unsupported');
        }

        return $decoded;
    }

    private static function readV3(string $root): array
    {
        $path = $root.'/manifest.json';
        if (is_link($path) || ! is_file($path)) {
            throw new InvalidArgumentException('manifest_unreadable');
        }
        $json = @file_get_contents($path);
        if ($json === false || strlen($json) > 131072) {
            throw new InvalidArgumentException('manifest_unreadable');
        }
        $manifest = JsonDocument::decode($json, true);
        $object = JsonDocument::decode($json);
        if (! is_array($manifest) || ! $object instanceof stdClass) {
            throw new InvalidArgumentException('manifest_object_required');
        }
        $contract = HostContract::read();
        $required = ['manifest_version', 'package_id', 'publisher', 'integration_key', 'display_name', 'vendor_family', 'version', 'sdk_version', 'protocol_version', 'runtime', 'support'];
        $allowed = [...$required, 'capabilities', 'events', 'egress', 'documents', 'webhooks', 'entities', 'catalog', 'actions', 'schedules', 'configuration_schema', 'credential_schema', 'sender_override_schema', 'resource_schemas', 'connection_verification', 'oauth', 'order_requirements', 'api_permissions', 'ui', 'limits'];
        if (array_diff($required, array_keys($manifest)) !== [] || array_diff(array_keys($manifest), $allowed) !== []) {
            throw new InvalidArgumentException('manifest_fields');
        }
        if ($manifest['manifest_version'] !== 3 || $manifest['protocol_version'] !== '2' || $manifest['sdk_version'] !== '^2.0') {
            throw new InvalidArgumentException('manifest_identity');
        }
        foreach (['runtime', 'support'] as $group) {
            if (! ($object->{$group} ?? null) instanceof stdClass) {
                throw new InvalidArgumentException('manifest_group_object');
            }
        }
        foreach (['publisher', 'integration_key', 'vendor_family'] as $field) {
            if (! is_string($manifest[$field] ?? null) || strlen($manifest[$field]) > 64 || ! preg_match('~\A'.$contract['manifest']['identifier_pattern'].'\z~D', $manifest[$field])) {
                throw new InvalidArgumentException('manifest_identifier');
            }
        }
        if (! is_string($manifest['package_id'] ?? null) || strlen($manifest['package_id']) > 150 || ! preg_match('~\A'.$contract['manifest']['package_id_pattern'].'\z~D', $manifest['package_id']) || ! str_starts_with($manifest['package_id'], $manifest['publisher'].'/')) {
            throw new InvalidArgumentException('manifest_identity');
        }
        if (! is_string($manifest['version'] ?? null) || strlen($manifest['version']) > 64 || ! preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:0|[1-9][0-9]*|[0-9]*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[a-zA-Z-][0-9a-zA-Z-]*))*)?\z/D', $manifest['version'])) {
            throw new InvalidArgumentException('manifest_version');
        }
        if (! is_string($manifest['display_name'] ?? null) || $manifest['display_name'] !== trim($manifest['display_name']) || ! ConfigurationSchema::isSafeText($manifest['display_name'], 120)) {
            throw new InvalidArgumentException('manifest_display_name');
        }
        if (in_array($manifest['integration_key'], $contract['manifest']['reserved_integration_keys'], true) || array_any($contract['manifest']['reserved_integration_key_prefixes'], static fn (string $prefix): bool => str_starts_with($manifest['integration_key'], $prefix))) {
            throw new InvalidArgumentException('manifest_reserved_integration_key');
        }
        foreach ($contract['manifest']['reserved_identities'] as $identity) {
            if (($manifest['package_id'] === $identity['package_id'] || $manifest['integration_key'] === $identity['integration_key'])
                && array_diff_assoc($identity, $manifest)) {
                throw new InvalidArgumentException('manifest_reserved_identity');
            }
        }
        if (($manifest['runtime']['php'] ?? null) !== '^8.4'
            || ($manifest['runtime']['profile'] ?? null) !== 'standard'
            || array_diff(array_keys($manifest['runtime']), ['entrypoint', 'php', 'extensions', 'profile']) !== []
            || ! self::list($manifest['runtime']['extensions'] ?? [], 32)
            || array_diff($manifest['runtime']['extensions'] ?? [], $contract['runtime']['extensions']) !== []) {
            throw new InvalidArgumentException('manifest_runtime');
        }
        if (! is_string($manifest['runtime']['entrypoint'] ?? null) || ! str_ends_with($manifest['runtime']['entrypoint'], '.php')) {
            throw new InvalidArgumentException('manifest_entrypoint');
        }
        self::path($manifest['runtime']['entrypoint']);
        $entrypointReal = realpath($root.'/'.$manifest['runtime']['entrypoint']);
        $baseReal = realpath($root);
        if ($entrypointReal === false || $baseReal === false || ! str_starts_with($entrypointReal, $baseReal.DIRECTORY_SEPARATOR) || is_link($root.'/'.$manifest['runtime']['entrypoint']) || ! is_file($entrypointReal)) {
            throw new InvalidArgumentException('missing_entrypoint');
        }
        if (array_diff(array_keys($manifest['support']), ['email', 'documentation']) !== []
            || ! is_string($manifest['support']['email'] ?? null) || strlen($manifest['support']['email']) > 254 || filter_var($manifest['support']['email'], FILTER_VALIDATE_EMAIL) === false
            || ! is_string($manifest['support']['documentation'] ?? null) || strlen($manifest['support']['documentation']) > 500 || filter_var($manifest['support']['documentation'], FILTER_VALIDATE_URL) === false || parse_url($manifest['support']['documentation'], PHP_URL_SCHEME) !== 'https') {
            throw new InvalidArgumentException('manifest_support');
        }
        if (array_key_exists('events', $manifest)) {
            if (! self::list($manifest['events'], 50) || array_diff($manifest['events'], self::V3_CANONICAL_EVENTS) !== []) {
                throw new InvalidArgumentException('manifest_events');
            }
        }
        if (array_key_exists('capabilities', $manifest)) {
            self::validateV3Capabilities($object->capabilities, $manifest['capabilities']);
        }
        if (array_key_exists('egress', $manifest)) {
            self::validateV3Egress($object->egress, $manifest['egress']);
        }
        if (array_key_exists('documents', $manifest)) {
            self::validateV3Documents($object->documents, $manifest['documents']);
        }
        if (array_key_exists('webhooks', $manifest)) {
            self::validateV3Webhooks($object->webhooks, $manifest['webhooks']);
        }
        if (array_key_exists('entities', $manifest)) {
            self::validateV3Entities($object->entities, $manifest['entities']);
        }
        if (array_key_exists('catalog', $manifest)) {
            self::validateV3Catalog($object->catalog, $manifest['catalog']);
        }
        if (array_key_exists('actions', $manifest)) {
            self::validateV3Actions($root, $object->actions, $manifest['actions']);
        }
        if (array_key_exists('schedules', $manifest)) {
            self::validateV3Schedules($object->schedules, $manifest['schedules']);
        }
        if (array_key_exists('api_permissions', $manifest)) {
            self::validateApiPermissions($object->api_permissions, $manifest['api_permissions'], $contract['manifest']['api_permissions']);
        }
        $credentialFields = [];
        if (property_exists($object, 'configuration_schema')) {
            $configSchema = self::resolveSchema($root, $object->configuration_schema);
            ConfigurationSchema::assertDefinition($configSchema, false, true);
        }
        if (property_exists($object, 'credential_schema')) {
            $credSchema = self::resolveSchema($root, $object->credential_schema);
            ConfigurationSchema::assertDefinition($credSchema, true, true);
            $credentialFields = array_keys(get_object_vars($credSchema->properties));
        }
        if (property_exists($object, 'sender_override_schema')) {
            $overrideSchema = self::resolveSchema($root, $object->sender_override_schema);
            ConfigurationSchema::assertDefinition($overrideSchema, false, true);
            MappingSchemaPolicy::assertSafe($overrideSchema, $credentialFields, 'sender_override_mapping');
        }
        if (property_exists($object, 'resource_schemas')) {
            if (! $object->resource_schemas instanceof stdClass || count(get_object_vars($object->resource_schemas)) > 50) {
                throw new InvalidArgumentException('resource_schemas_object');
            }
            foreach (get_object_vars($object->resource_schemas) as $name => $entry) {
                if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $name)) {
                    throw new InvalidArgumentException('resource_schema_name');
                }
                $resourceDef = self::resolveSchema($root, $entry);
                ResourceSchema::assertDefinition($resourceDef, true);
                $resourceMap[$name] = json_decode(json_encode($resourceDef, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                MappingSchemaPolicy::assertSafe($resourceDef, $credentialFields, $name);
            }
        }
        if (property_exists($object, 'connection_verification') && ! self::validConnectionVerification($object->connection_verification, $credentialFields, $manifest)) {
            throw new InvalidArgumentException('manifest_connection_verification');
        }
        if (property_exists($object, 'oauth')) {
            self::validateV3Oauth($object->oauth, $credentialFields, $manifest['egress'] ?? []);
        }
        if (property_exists($object, 'order_requirements') && ! self::validOrderRequirements($object->order_requirements, $resourceMap ?? [])) {
            throw new InvalidArgumentException('manifest_order_requirements');
        }
        StaticUi::inspect($root, $manifest);
        if (is_file($root.'/composer.json')) {
            JsonDocument::decode(file_get_contents($root.'/composer.json'), true);
        }
        if (is_file($root.'/composer.lock')) {
            JsonDocument::decode(file_get_contents($root.'/composer.lock'), true);
        }
        if (property_exists($object, 'limits') && ! $object->limits instanceof stdClass) {
            throw new InvalidArgumentException('manifest_limits');
        }
        PayloadLimits::declareV3($manifest['package_id'], $manifest['limits'] ?? []);
        // Normalize defaults so callers can safely read runtime.extensions and events.
        $manifest['runtime']['extensions'] ??= [];

        return $manifest;
    }

    private static function validateV3Capabilities(mixed $object, mixed $capabilities): void
    {
        if (! $object instanceof stdClass || ! is_array($capabilities)) {
            throw new InvalidArgumentException('manifest_capabilities');
        }
        if (array_diff(array_keys($capabilities), ['required', 'optional', 'epcs']) !== []) {
            throw new InvalidArgumentException('manifest_capabilities');
        }
        $required = $capabilities['required'] ?? [];
        $optional = $capabilities['optional'] ?? [];
        if (! self::list($required, 50) || ! self::list($optional, 50) || array_intersect($required, $optional) !== []) {
            throw new InvalidArgumentException('manifest_capabilities');
        }
        foreach ([...$required, ...$optional] as $capability) {
            if (! is_string($capability) || strlen($capability) > 100 || ! preg_match('/\A[a-z][a-z0-9_]*(?:[.:-][a-z0-9_]+)*\z/D', $capability)) {
                throw new InvalidArgumentException('manifest_capability');
            }
        }
        if (array_key_exists('epcs', $capabilities) && ! is_bool($capabilities['epcs'])) {
            throw new InvalidArgumentException('manifest_capabilities');
        }
    }

    public const array V3_DISALLOWED_WILDCARD_BASES = [
        'co.uk', 'org.uk', 'net.uk', 'gov.uk', 'ac.uk',
        'com.au', 'net.au', 'org.au', 'gov.au',
        'co.nz', 'com.br', 'co.jp', 'co.in', 'com.mx',
        'com.sg', 'com.hk', 'co.za', 'com.cn', 'com.kr',
    ];

    public const array V3_DISALLOWED_TLDS = [
        'local', 'localhost', 'internal', 'arpa', 'home', 'lan',
    ];

    /** @param list<string> $credentialFields */
    private static function validateV3Oauth(mixed $oauth, array $credentialFields, array $egress): void
    {
        $values = $oauth instanceof stdClass ? get_object_vars($oauth) : throw new InvalidArgumentException('manifest_oauth');
        if (array_diff(array_keys($values), ['authorize_url', 'token_url', 'client_id', 'client_secret', 'scopes']) !== []
            || ! in_array($values['client_id'] ?? null, $credentialFields, true) || ! in_array($values['client_secret'] ?? null, $credentialFields, true)
            || ! is_string($values['scopes'] ?? '') || preg_match('/\A[\x21\x23-\x5b\x5d-\x7e ]{0,1000}\z/D', $values['scopes'] ?? '') !== 1) {
            throw new InvalidArgumentException('manifest_oauth');
        }
        foreach (['authorize_url', 'token_url'] as $key) {
            $parts = is_string($values[$key] ?? null) && strlen($values[$key]) <= 2048 && preg_match('/[\x00-\x20\x7f\\\\]/', $values[$key]) !== 1 ? parse_url($values[$key]) : false;
            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                throw new InvalidArgumentException('manifest_oauth_url');
            }
        }
        $origin = 'https://'.strtolower($parts['host']).(isset($parts['port']) && $parts['port'] !== 443 ? ':'.$parts['port'] : '');
        foreach (['sandbox', 'production'] as $environment) {
            if (! in_array($origin, $egress[$environment] ?? [], true)) {
                throw new InvalidArgumentException('manifest_oauth_egress');
            }
        }
    }

    private static function validateV3Egress(mixed $object, mixed $egress): void
    {
        if (! $object instanceof stdClass || ! is_array($egress)) {
            throw new InvalidArgumentException('manifest_egress');
        }
        $allowedKeys = ['sandbox', 'production', 'allow_connection_configured_origin', 'config_base_url_field'];
        if (array_diff(array_keys($egress), $allowedKeys) !== []) {
            throw new InvalidArgumentException('manifest_egress');
        }
        $allowConfigured = false;
        if (array_key_exists('allow_connection_configured_origin', $egress)) {
            if (! is_bool($egress['allow_connection_configured_origin'])) {
                throw new InvalidArgumentException('manifest_egress');
            }
            $allowConfigured = $egress['allow_connection_configured_origin'];
        }
        if (array_key_exists('config_base_url_field', $egress) && $egress['config_base_url_field'] !== null) {
            $field = $egress['config_base_url_field'];
            if (! is_string($field) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $field) !== 1 || ! $allowConfigured) {
                throw new InvalidArgumentException('manifest_egress_config_field');
            }
        }
        foreach (['sandbox', 'production'] as $env) {
            if (! array_key_exists($env, $egress)) {
                continue;
            }
            $origins = $egress[$env];
            if (! is_array($origins) || ! array_is_list($origins) || count($origins) > 25) {
                throw new InvalidArgumentException('manifest_egress_origins');
            }
            $seen = [];
            foreach ($origins as $origin) {
                $canonical = self::assertEgressOriginPattern($origin);
                if (in_array($canonical, $seen, true)) {
                    throw new InvalidArgumentException('manifest_egress_duplicate');
                }
                $seen[] = $canonical;
            }
        }
    }

    /** Validate an HTTPS origin or https://*.domain.tld wildcard pattern matching host PackageEgressPolicy. */
    public static function assertEgressOriginPattern(mixed $origin): string
    {
        if (! is_string($origin) || $origin === '' || strlen($origin) > 255 || preg_match('/[\x00-\x1f\x7f\s\\\\@#?]/', $origin) === 1) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        if (preg_match('/\Ahttps:\/\/([A-Za-z0-9.*-]+)(?::([1-9][0-9]{0,4}))?\z/D', $origin, $matches) !== 1) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        $rawHost = strtolower($matches[1]);
        $port = isset($matches[2]) ? (int) $matches[2] : 443;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        if (str_starts_with($rawHost, '*.')) {
            $baseDomain = substr($rawHost, 2);
            if (str_contains($baseDomain, '*') || in_array($baseDomain, self::V3_DISALLOWED_WILDCARD_BASES, true)) {
                throw new InvalidArgumentException('manifest_egress_origin_invalid');
            }
            self::assertValidPublicDomain($baseDomain);

            return 'https://*.'.$baseDomain.($port !== 443 ? ':'.$port : '');
        }
        if (str_contains($rawHost, '*')) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        self::assertValidPublicDomain($rawHost);

        return 'https://'.$rawHost.($port !== 443 ? ':'.$port : '');
    }

    private static function assertValidPublicDomain(string $domain): void
    {
        if ($domain === '' || strlen($domain) > 253 || str_starts_with($domain, '.') || str_ends_with($domain, '.')) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
        foreach ($labels as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label) !== 1) {
                throw new InvalidArgumentException('manifest_egress_origin_invalid');
            }
        }
        $tld = $labels[count($labels) - 1];
        if (preg_match('/\A[0-9]+\z/D', $tld) === 1 || in_array($tld, self::V3_DISALLOWED_TLDS, true)) {
            throw new InvalidArgumentException('manifest_egress_origin_invalid');
        }
    }

    private static function validateV3Documents(mixed $object, mixed $documents): void
    {
        if (! $object instanceof stdClass || ! is_array($documents)) {
            throw new InvalidArgumentException('manifest_documents');
        }
        $allowedKeys = ['prescription_pdf', 'allow_package_pdf_generation', 'allowed_document_roles', 'max_documents_per_order'];
        if (array_diff(array_keys($documents), $allowedKeys) !== []) {
            throw new InvalidArgumentException('manifest_documents');
        }
        if (array_key_exists('prescription_pdf', $documents)
            && (! is_string($documents['prescription_pdf']) || ! in_array($documents['prescription_pdf'], self::V3_DOCUMENT_PRESCRIPTION_MODES, true))) {
            throw new InvalidArgumentException('manifest_documents_prescription_pdf');
        }
        $allowGeneration = false;
        if (array_key_exists('allow_package_pdf_generation', $documents)) {
            if (! is_bool($documents['allow_package_pdf_generation'])) {
                throw new InvalidArgumentException('manifest_documents_generation');
            }
            $allowGeneration = $documents['allow_package_pdf_generation'];
        }
        if (array_key_exists('allowed_document_roles', $documents)) {
            $roles = $documents['allowed_document_roles'];
            if (! self::list($roles, count(self::V3_DOCUMENT_ROLES)) || array_diff($roles, self::V3_DOCUMENT_ROLES) !== []) {
                throw new InvalidArgumentException('manifest_documents_roles');
            }
            if (! $allowGeneration && $roles !== []) {
                throw new InvalidArgumentException('manifest_documents_roles_require_generation');
            }
        }
        if (array_key_exists('max_documents_per_order', $documents)) {
            $max = $documents['max_documents_per_order'];
            if (! is_int($max) || $max < 1 || $max > self::V3_MAX_DOCUMENTS_PER_ORDER) {
                throw new InvalidArgumentException('manifest_documents_max_per_order');
            }
        }
    }

    private static function validateV3Webhooks(mixed $object, mixed $webhooks): void
    {
        if (! is_array($object) || ! is_array($webhooks) || ! array_is_list($webhooks) || count($webhooks) > 16) {
            throw new InvalidArgumentException('manifest_webhooks');
        }
        $seen = [];
        foreach ($webhooks as $index => $webhook) {
            if (! ($object[$index] ?? null) instanceof stdClass || ! is_array($webhook)) {
                throw new InvalidArgumentException('manifest_webhooks');
            }
            if (array_diff(array_keys($webhook), ['key', 'label', 'methods', 'auth', 'encryption', 'challenge', 'max_body_bytes']) !== []) {
                throw new InvalidArgumentException('manifest_webhooks');
            }
            if (! is_string($webhook['key'] ?? null) || preg_match('/\A[a-z][a-z0-9._-]{0,59}\z/D', $webhook['key']) !== 1 || isset($seen[$webhook['key']])) {
                throw new InvalidArgumentException('manifest_webhook_key');
            }
            $seen[$webhook['key']] = true;
            if (array_key_exists('label', $webhook) && ! ConfigurationSchema::isSafeText($webhook['label'], 120)) {
                throw new InvalidArgumentException('manifest_webhook_label');
            }
            if (array_key_exists('methods', $webhook)) {
                if (! self::list($webhook['methods'], 4) || $webhook['methods'] === [] || array_diff($webhook['methods'], ['GET', 'POST', 'PUT', 'PATCH']) !== []) {
                    throw new InvalidArgumentException('manifest_webhook_methods');
                }
            }
            if (! isset($webhook['auth']) || ! is_array($webhook['auth']) || ! in_array($webhook['auth']['mode'] ?? null, self::V3_WEBHOOK_AUTH_MODES, true)) {
                throw new InvalidArgumentException('manifest_webhook_auth');
            }
            if (array_key_exists('encryption', $webhook)) {
                $enc = $webhook['encryption'];
                if (! is_array($enc) || ! in_array($enc['mode'] ?? null, self::V3_WEBHOOK_ENCRYPTION_MODES, true)) {
                    throw new InvalidArgumentException('manifest_webhook_encryption');
                }
                if (array_key_exists('algorithm', $enc) && (! is_string($enc['algorithm']) || ! in_array($enc['algorithm'], self::V3_CRYPTO_ALGORITHMS, true))) {
                    throw new InvalidArgumentException('manifest_webhook_encryption');
                }
            }
            if (array_key_exists('max_body_bytes', $webhook) && (! is_int($webhook['max_body_bytes']) || $webhook['max_body_bytes'] < 1024 || $webhook['max_body_bytes'] > 1048576)) {
                throw new InvalidArgumentException('manifest_webhook_size');
            }
        }
    }

    private static function validateV3Entities(mixed $object, mixed $entities): void
    {
        if (! $object instanceof stdClass || ! is_array($entities) || array_diff(array_keys($entities), ['patient', 'prescriber']) !== []) {
            throw new InvalidArgumentException('manifest_entities');
        }
        foreach ($entities as $kind => $capabilities) {
            if (! is_array($capabilities) || array_diff(array_keys($capabilities), ['search', 'list', 'create', 'sync', 'manual_link', 'auto_suggest', 'verify']) !== []) {
                throw new InvalidArgumentException('manifest_entities');
            }
            foreach ($capabilities as $flag) {
                if (! is_bool($flag)) {
                    throw new InvalidArgumentException('manifest_entities');
                }
            }
        }
    }

    private static function validateV3Catalog(mixed $object, mixed $catalog): void
    {
        if (! $object instanceof stdClass || ! is_array($catalog) || array_diff(array_keys($catalog), ['sync', 'search', 'preview', 'discontinued_detection', 'bulk_import', 'import']) !== []) {
            throw new InvalidArgumentException('manifest_catalog');
        }
        foreach ($catalog as $key => $flag) {
            if ($key === 'import') {
                self::validateProductImport($object->import, $flag);
            } elseif (! is_bool($flag)) {
                throw new InvalidArgumentException('manifest_catalog');
            }
        }
    }

    /** How products from this system are read. */
    private static function validateProductImport(mixed $object, mixed $import): void
    {
        $text = static fn (mixed $value, int $length): bool => is_string($value) && trim($value) !== '' && mb_strlen($value) <= $length && preg_match('/[<>\x00-\x1f\x7f]/u', $value) === 0;
        $field = static fn (mixed $value): bool => is_string($value) && preg_match('/\A(?:[a-z][a-z_]{1,39}|code:[A-Za-z][A-Za-z0-9_]{0,99})\z/D', $value) === 1;
        $list = static fn (mixed $rows, int $most, callable $fits): bool => is_array($rows) && array_is_list($rows) && count($rows) <= $most && array_all($rows, $fits);
        $keys = static fn (mixed $row, array $names): bool => is_array($row) && array_diff(array_keys($row), $names) === [];
        if (! $object instanceof stdClass || ! $keys($import, ['sheet', 'columns', 'required', 'translate', 'skip']) || ! is_bool($import['sheet'] ?? true)
            || ! $list($import['required'] ?? [], 40, $field)
            || ! $list($import['columns'] ?? [], 100, static fn (mixed $row): bool => $keys($row, ['header', 'field']) && $text($row['header'] ?? null, 80) && $field($row['field'] ?? null))
            || ! $list($import['translate'] ?? [], 500, static fn (mixed $row): bool => $keys($row, ['field', 'from', 'to']) && $field($row['field'] ?? null) && $text($row['from'] ?? null, 120) && $text($row['to'] ?? null, 120))
            || ! $list($import['skip'] ?? [], 20, static fn (mixed $row): bool => $keys($row, ['field', 'is', 'value']) && $field($row['field'] ?? null) && in_array($row['is'] ?? null, ['equals', 'contains', 'empty'], true)
                && ($row['is'] === 'empty' || $text($row['value'] ?? null, 120)))) {
            throw new InvalidArgumentException('manifest_catalog_import');
        }
    }

    private static function validateV3Actions(string $root, mixed $object, mixed $actions): void
    {
        if (! is_array($object) || ! is_array($actions) || ! array_is_list($actions) || count($actions) > 64) {
            throw new InvalidArgumentException('manifest_actions');
        }
        $seen = [];
        foreach ($actions as $index => $action) {
            if (! ($object[$index] ?? null) instanceof stdClass || ! is_array($action)) {
                throw new InvalidArgumentException('manifest_actions');
            }
            if (array_diff(array_keys($action), ['key', 'label', 'slot', 'mode', 'requires_permission', 'input_schema', 'confirm']) !== []) {
                throw new InvalidArgumentException('manifest_actions');
            }
            if (! is_string($action['key'] ?? null) || strlen($action['key']) > 100 || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]+)+\z/D', $action['key']) !== 1 || isset($seen[$action['key']])) {
                throw new InvalidArgumentException('manifest_action_key');
            }
            $seen[$action['key']] = true;
            if (! ConfigurationSchema::isSafeText($action['label'] ?? null, 80)) {
                throw new InvalidArgumentException('manifest_action_label');
            }
            if (array_key_exists('slot', $action) && (! is_string($action['slot']) || ! in_array($action['slot'], StaticUi::TIER1_CANONICAL_SLOTS, true))) {
                throw new InvalidArgumentException('manifest_action_slot');
            }
            if (array_key_exists('mode', $action) && ! in_array($action['mode'], ['sync', 'async'], true)) {
                throw new InvalidArgumentException('manifest_action_mode');
            }
            if (array_key_exists('requires_permission', $action) && (! is_string($action['requires_permission']) || preg_match('/\A[a-z][a-z0-9_.]+\z/D', $action['requires_permission']) !== 1)) {
                throw new InvalidArgumentException('manifest_action_permission');
            }
            if (array_key_exists('confirm', $action) && ! is_bool($action['confirm']) && ! ConfigurationSchema::isSafeText($action['confirm'], 200)) {
                throw new InvalidArgumentException('manifest_action_confirm');
            }
            if (property_exists($object[$index], 'input_schema')) {
                $inputSchema = self::resolveSchema($root, $object[$index]->input_schema);
                ConfigurationSchema::assertDefinition($inputSchema, false, true);
            }
        }
    }

    private static function validateV3Schedules(mixed $object, mixed $schedules): void
    {
        if (! is_array($object) || ! is_array($schedules) || ! array_is_list($schedules) || count($schedules) > 16) {
            throw new InvalidArgumentException('manifest_schedules');
        }
        $seen = [];
        foreach ($schedules as $index => $schedule) {
            if (! ($object[$index] ?? null) instanceof stdClass || ! is_array($schedule)) {
                throw new InvalidArgumentException('manifest_schedules');
            }
            if (array_diff(array_keys($schedule), ['key', 'cron', 'label', 'description']) !== []) {
                throw new InvalidArgumentException('manifest_schedules');
            }
            if (! is_string($schedule['key'] ?? null) || preg_match('/\A[a-z][a-z0-9._-]{0,59}\z/D', $schedule['key']) !== 1 || isset($seen[$schedule['key']])) {
                throw new InvalidArgumentException('manifest_schedule_key');
            }
            $seen[$schedule['key']] = true;
            if (! is_string($schedule['cron'] ?? null) || strlen($schedule['cron']) > 80 || preg_match('/\A\S+(?:\s+\S+){4}\z/D', $schedule['cron']) !== 1) {
                throw new InvalidArgumentException('manifest_schedule_cron');
            }
            if (array_key_exists('label', $schedule) && ! ConfigurationSchema::isSafeText($schedule['label'], 80)) {
                throw new InvalidArgumentException('manifest_schedule_label');
            }
            if (array_key_exists('description', $schedule) && ! ConfigurationSchema::isSafeText($schedule['description'], 300, true)) {
                throw new InvalidArgumentException('manifest_schedule_description');
            }
        }
    }

    private static function validateApiPermissions(mixed $objectPermissions, mixed $permissions, array $rules): void
    {
        if (! is_array($objectPermissions) || ! is_array($permissions) || count($objectPermissions) > $rules['max_items']) {
            throw new InvalidArgumentException('manifest_api_permissions');
        }
        $seen = [];
        foreach ($permissions as $permission) {
            if (! is_array($permission) || count($permission) !== 3
                || ! is_string($permission['id'] ?? null) || ! preg_match('~\A'.$rules['id_pattern'].'\z~D', $permission['id']) || isset($seen[$permission['id']])
                || ! in_array($permission['level'] ?? null, $rules['levels'], true)
                || ! is_string($permission['purpose'] ?? null) || trim($permission['purpose']) === '' || ! preg_match('~\A'.$rules['purpose_pattern'].'\z~uD', $permission['purpose'])) {
                throw new InvalidArgumentException('manifest_api_permissions');
            }
            $seen[$permission['id']] = true;
        }
    }

    private static function tools(array &$manifest, array $contract): void
    {
        $keys = array_column($manifest['operations'], 'key');
        if (array_key_exists('health', $manifest) && $manifest['health'] !== in_array('health.probe', $keys, true)) {
            throw new InvalidArgumentException('manifest_health_declaration');
        }
        if (array_key_exists('order_fields', $manifest) && (! self::list($manifest['order_fields'], count($contract['order_fields'])) || array_diff($manifest['order_fields'], $contract['order_fields']) || ($manifest['order_fields'] && ! in_array('orders.submit', $keys, true)))) {
            throw new InvalidArgumentException('manifest_order_fields');
        }
        $schema = $contract['tool'];
        $hooks = [];
        foreach ($manifest['operations'] as &$operation) {
            if (! is_array($operation) || ! array_key_exists('tool', $operation)) {
                continue;
            }
            $operation += ['handler' => 'Tool::run', 'input_schema' => 'schemas/input.json', 'output_schema' => 'schemas/output.json', 'required_capabilities' => []];
            $tool = $operation['tool'];
            if (! is_array($tool) || in_array(null, $tool, true) || ! is_string($operation['key'] ?? null) || in_array(explode('.', $operation['key'])[0], $schema['reserved_namespaces'], true)
                || array_diff_key($tool, $schema['schema']['properties']) || ! isset($tool['label'])) {
                throw new InvalidArgumentException('manifest_tool');
            }
            foreach (['label', 'section', 'page'] as $field) {
                if (array_key_exists($field, $tool) && (! is_string($tool[$field]) || ! preg_match('/\A[^<>\x00-\x1f\x7f]{1,80}\z/uD', $tool[$field]) || trim($tool[$field]) === '')) {
                    throw new InvalidArgumentException('manifest_tool_label');
                }
            }
            $settings = $tool + $schema['defaults'];
            if (! is_bool($settings['action']) || ! is_bool($settings['queue']) || ! is_int($settings['delay']) || $settings['delay'] < 0 || $settings['delay'] > $schema['delay_max_seconds']
                || ! self::list($tool['services'] ?? [], 4) || array_diff($tool['services'] ?? [], $schema['services'])
                || (isset($tool['event']) && ! in_array($tool['event'], $schema['events'], true))
                || (isset($tool['schedule']) && (! is_string($tool['schedule']) || strlen($tool['schedule']) > 80 || ! preg_match('/\A\S+(?:\s+\S+){4}\z/D', $tool['schedule'])))
                || (isset($tool['webhook']) && (! is_string($tool['webhook']) || ! preg_match('/\A[a-z][a-z0-9._-]{0,59}\z/D', $tool['webhook']) || isset($hooks[$tool['webhook']])))
                || (isset($tool['authentication']) && (! isset($tool['webhook']) || ! in_array($tool['authentication'], $schema['schema']['properties']['authentication']['enum'], true)))
                || (! $settings['action'] && ! isset($tool['webhook']) && ! isset($tool['event']) && ! isset($tool['schedule']))) {
                throw new InvalidArgumentException('manifest_tool_trigger');
            }
            if (isset($tool['webhook'])) {
                $hooks[$tool['webhook']] = true;
            }
            if (isset($tool['input'])) {
                ConfigurationSchema::assertDefinition(self::inputSchema($tool['input']));
                if ($tool['input']['required'] && (isset($tool['webhook']) || isset($tool['event']) || isset($tool['schedule']))) {
                    throw new InvalidArgumentException('manifest_tool_background_inputs');
                }
            }
        }
    }

    public static function inputSchema(array $input): stdClass
    {
        return (object) [...$input, 'properties' => (object) array_map(static fn (array $field): object => (object) $field, $input['properties'] ?? [])];
    }

    private static function metadata(mixed $manifest, mixed $object, array $contract): void
    {
        if (! is_array($manifest) || ! $object instanceof stdClass) {
            throw new InvalidArgumentException('manifest_object_required');
        }
        foreach (['runtime', 'capabilities', 'support'] as $group) {
            if (! ($object->{$group} ?? null) instanceof stdClass) {
                throw new InvalidArgumentException('manifest_group_object');
            }
        }
        foreach ([$object->runtime->extensions ?? null, $object->operations ?? null, $object->capabilities->required ?? null, $object->capabilities->optional ?? null] as $list) {
            if (! is_array($list)) {
                throw new InvalidArgumentException('manifest_array_required');
            }
        }
        if (array_key_exists('api_permissions', $manifest)) {
            self::validateApiPermissions($object->api_permissions, $manifest['api_permissions'], $contract['manifest']['api_permissions']);
        }
        foreach (['publisher', 'integration_key', 'vendor_family'] as $field) {
            if (! is_string($manifest[$field] ?? null) || strlen($manifest[$field]) > 64 || ! preg_match('~\A'.$contract['manifest']['identifier_pattern'].'\z~D', $manifest[$field])) {
                throw new InvalidArgumentException('manifest_identifier');
            }
        }
        if (! is_string($manifest['package_id'] ?? null) || strlen($manifest['package_id']) > 150 || ! preg_match('~\A'.$contract['manifest']['package_id_pattern'].'\z~D', $manifest['package_id'])) {
            throw new InvalidArgumentException('manifest_identity');
        }
        if (! is_string($manifest['version'] ?? null) || strlen($manifest['version']) > 64 || ! preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:0|[1-9][0-9]*|[0-9]*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[a-zA-Z-][0-9a-zA-Z-]*))*)?\z/D', $manifest['version'])) {
            throw new InvalidArgumentException('manifest_version');
        }
        if (! is_string($manifest['display_name'] ?? null) || $manifest['display_name'] !== trim($manifest['display_name']) || preg_match_all('/./us', $manifest['display_name']) > 120 || ! preg_match('/\A[^<>\x00-\x1f\x7f]+\z/uD', $manifest['display_name'])) {
            throw new InvalidArgumentException('manifest_display_name');
        }
        if (in_array($manifest['integration_key'], $contract['manifest']['reserved_integration_keys'], true) || array_any($contract['manifest']['reserved_integration_key_prefixes'], static fn (string $prefix): bool => str_starts_with($manifest['integration_key'], $prefix))) {
            throw new InvalidArgumentException('manifest_reserved_integration_key');
        }
        foreach ($contract['manifest']['reserved_identities'] as $identity) {
            if (($manifest['package_id'] === $identity['package_id'] || $manifest['integration_key'] === $identity['integration_key'])
                && array_diff_assoc($identity, $manifest)) {
                throw new InvalidArgumentException('manifest_reserved_identity');
            }
        }
        if (array_diff(array_keys($manifest['runtime']), ['entrypoint', 'php', 'extensions', 'profile']) !== [] || ! self::list($manifest['runtime']['extensions'] ?? null, 32) || array_diff($manifest['runtime']['extensions'], $contract['runtime']['extensions']) !== []) {
            throw new InvalidArgumentException('manifest_runtime');
        }
        if (! is_string($manifest['runtime']['entrypoint'] ?? null) || ! str_ends_with($manifest['runtime']['entrypoint'], '.php')) {
            throw new InvalidArgumentException('manifest_entrypoint');
        }
        if (! self::list($manifest['operations'] ?? null, 100, false)) {
            throw new InvalidArgumentException('manifest_operations');
        }
        if (array_diff(array_keys($manifest['capabilities']), ['required', 'optional']) !== [] || ! self::list($manifest['capabilities']['required'] ?? null, 50) || ! self::list($manifest['capabilities']['optional'] ?? null, 50) || array_diff($manifest['capabilities']['required'], $contract['manifest']['required_capabilities']) !== [] || array_intersect($manifest['capabilities']['required'], $manifest['capabilities']['optional']) !== []) {
            throw new InvalidArgumentException('manifest_capabilities');
        }
        foreach ($manifest['capabilities']['optional'] as $capability) {
            if (! is_string($capability) || strlen($capability) > 100 || ! preg_match('/\A[a-z][a-z0-9_]*(?:[.:-][a-z0-9_]+)*\z/D', $capability)) {
                throw new InvalidArgumentException('manifest_capability');
            }
        }
        foreach ($manifest['operations'] as $index => $operation) {
            if (! ($object->operations[$index] ?? null) instanceof stdClass || array_diff(['key', 'handler', 'input_schema', 'output_schema', 'required_capabilities'], array_keys($operation)) !== [] || array_diff(array_keys($operation), ['key', 'handler', 'input_schema', 'output_schema', 'required_capabilities', ...($manifest['manifest_version'] === 2 ? ['tool'] : [])]) !== [] || ! is_string($operation['key']) || strlen($operation['key']) > 100 || ! is_string($operation['handler']) || strlen($operation['handler']) > 240 || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*::[A-Za-z_][A-Za-z0-9_]*\z/D', $operation['handler']) || ! self::list($operation['required_capabilities'], 50) || array_diff($operation['required_capabilities'], $manifest['capabilities']['required']) !== []) {
                throw new InvalidArgumentException('manifest_operation');
            }
            foreach (['input_schema', 'output_schema'] as $field) {
                if (! is_string($operation[$field]) || ! str_ends_with($operation[$field], '.json')) {
                    throw new InvalidArgumentException('manifest_operation_schema');
                }
            }
        }
        if (array_diff(array_keys($manifest['support']), ['email', 'documentation']) !== [] || ! is_string($manifest['support']['email'] ?? null) || strlen($manifest['support']['email']) > 254 || filter_var($manifest['support']['email'], FILTER_VALIDATE_EMAIL) === false || ! is_string($manifest['support']['documentation'] ?? null) || strlen($manifest['support']['documentation']) > 500 || filter_var($manifest['support']['documentation'], FILTER_VALIDATE_URL) === false || parse_url($manifest['support']['documentation'], PHP_URL_SCHEME) !== 'https') {
            throw new InvalidArgumentException('manifest_support');
        }
    }

    private static function list(mixed $value, int $maximum, bool $unique = true): bool
    {
        return is_array($value) && array_is_list($value) && count($value) <= $maximum && (! $unique || (array_all($value, static fn (mixed $entry): bool => is_string($entry)) && count(array_unique($value, SORT_REGULAR)) === count($value)));
    }

    private static function schemaFile(string $root, mixed $path, bool $credentials, bool $resource = false): void
    {
        if (! is_string($path) || ! str_ends_with($path, '.json')) {
            throw new InvalidArgumentException('configuration_schema_path');
        }
        self::path($path);
        $file = realpath($root.'/'.$path);
        $base = realpath($root);
        if ($file === false || $base === false || ! str_starts_with($file, $base.DIRECTORY_SEPARATOR) || is_link($root.'/'.$path) || ! is_file($file) || filesize($file) > 262144) {
            throw new InvalidArgumentException('configuration_schema_file');
        }
        $definition = JsonDocument::decode(file_get_contents($file));
        if ($resource) {
            ResourceSchema::assertDefinition($definition);
        } else {
            ConfigurationSchema::assertDefinition($definition, $credentials);
        }
    }

    public static function path(string $path): void
    {
        if (strlen($path) > 240 || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*(?:\/[A-Za-z0-9][A-Za-z0-9._-]*)*\z/D', $path)) {
            throw new InvalidArgumentException('unsafe_path');
        }
        foreach (explode('/', $path) as $part) {
            if (in_array($part, ['.', '..'], true) || str_ends_with($part, '.') || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/iD', $part)) {
                throw new InvalidArgumentException('unsafe_path');
            }
        }
    }

    /** @param list<string> $credentialFields */
    private static function validConnectionVerification(mixed $rule, array $credentialFields, array $manifest): bool
    {
        if (! $rule instanceof stdClass
            || array_diff(array_keys(get_object_vars($rule)), ['strategy', 'method', 'origins', 'path', 'query', 'header', 'credential', 'accepted_responses'])
            || ($rule->strategy ?? null) !== 'authenticated_http' || ($rule->method ?? null) !== 'GET'
            || ! array_intersect(['connection.test', 'connection.health_check'], $manifest['events'] ?? [])
            || ! in_array($rule->credential ?? null, $credentialFields, true)
            || ! is_string($rule->header ?? null) || ! preg_match('/\A[a-zA-Z][a-zA-Z0-9-]{0,79}\z/', $rule->header)
            || ! is_string($rule->path ?? null) || strlen($rule->path) > 512
            || ! preg_match('~\A/(?:[a-zA-Z0-9_-][a-zA-Z0-9._-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)*/?)?\z~', $rule->path)
            || ! ($rule->origins ?? null) instanceof stdClass || ! (array) $rule->origins
            || ! is_array($rule->accepted_responses ?? null) || ! $rule->accepted_responses || count($rule->accepted_responses) > 8) {
            return false;
        }

        foreach ($rule->origins as $environment => $origin) {
            if (! in_array($environment, ['sandbox', 'production'], true) || ! is_string($origin)
                || ! str_starts_with($origin, 'https://') || str_contains($origin, '*')
                || ! in_array($origin, $manifest['egress'][$environment] ?? [], true)) {
                return false;
            }
        }
        if (property_exists($rule, 'query')) {
            if (! $rule->query instanceof stdClass || count((array) $rule->query) > 8) {
                return false;
            }
            foreach ($rule->query as $key => $value) {
                if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $key)
                    || ! is_string($value) || ! preg_match('/\A[a-zA-Z0-9._-]{0,120}(?:\{connection_id\})?\z/', $value)) {
                    return false;
                }
            }
        }

        $seen = [];
        foreach ($rule->accepted_responses as $response) {
            if (! $response instanceof stdClass || array_diff(array_keys((array) $response), ['status', 'body_equals', 'json_field'])
                || ! is_int($response->status ?? null) || isset($seen[$response->status])) {
                return false;
            }
            $seen[$response->status] = true;
            $success = $response->status >= 200 && $response->status < 300;
            if (! $success && ! in_array($response->status, [400, 404, 422], true)) {
                return false;
            }
            if (property_exists($response, 'json_field') && (! is_string($response->json_field)
                || ! preg_match('/\A[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+){0,5}\z/', $response->json_field))) {
                return false;
            }
            if (! $success || property_exists($response, 'body_equals') || property_exists($response, 'json_field')) {
                $expected = $response->body_equals ?? null;
                if (! is_string($expected) || trim($expected) !== $expected || strlen($expected) < 1
                    || strlen($expected) > 256 || preg_match('/[\x00-\x1f\x7f]/', $expected)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<string, array<string, mixed>> $resources */
    private static function validOrderRequirements(mixed $definition, array $resources): bool
    {
        if (! $definition instanceof stdClass) {
            return false;
        }
        $rules = get_object_vars($definition);
        $flags = ['require_order_mapping', 'require_shipping_mapping', 'convert_packs'];
        $bindings = ['quantity_unit_field', 'catalog_ndc_field'];
        if ($rules === [] || array_diff(array_keys($rules), [...$flags, ...$bindings, 'mapping_any_of', 'max_lines', 'checks']) !== [] || in_array(null, $rules, true)) {
            return false;
        }
        foreach ($flags as $flag) {
            if (isset($rules[$flag]) && ! is_bool($rules[$flag])) {
                return false;
            }
        }
        if ((($rules['require_order_mapping'] ?? false) && ! isset($resources['order_mapping']))
            || (($rules['require_shipping_mapping'] ?? false) && ! isset($resources['shipping_mapping']))
            || (($rules['convert_packs'] ?? false) && ! ($rules['require_order_mapping'] ?? false))) {
            return false;
        }
        $fields = $resources['order_mapping']['properties'] ?? [];
        $choices = $rules['mapping_any_of'] ?? [];
        if (! is_array($choices) || (isset($rules['mapping_any_of']) && $choices === []) || count($choices) > count($fields)) {
            return false;
        }
        foreach ([...$choices, ...array_intersect_key($rules, array_flip($bindings))] as $field) {
            if (! is_string($field) || ($fields[$field]['type'] ?? null) !== 'string') {
                return false;
            }
        }
        if (count(array_unique($choices)) !== count($choices) || (isset($rules['catalog_ndc_field']) && ! in_array($rules['catalog_ndc_field'], $choices, true))) {
            return false;
        }
        if (isset($rules['max_lines']) && (! is_int($rules['max_lines']) || $rules['max_lines'] < 1 || $rules['max_lines'] > 100)) {
            return false;
        }
        if (! isset($rules['checks'])) {
            return true;
        }
        if (! $rules['checks'] instanceof stdClass || get_object_vars($rules['checks']) === []) {
            return false;
        }
        $paths = [
            'patient.first_name', 'patient.last_name', 'patient.date_of_birth', 'patient.gender', 'patient.email',
            'patient.address.line1', 'patient.address.city', 'patient.address.state', 'patient.address.postal_code',
            'patient.address.country', 'patient.phone', 'prescriber.npi', 'medication.quantity', 'medication.quantity_unit',
            'medication.days_supply', 'medication.written_date', 'medication.directions',
        ];
        foreach ($rules['checks'] as $path => $check) {
            if (! in_array($path, $paths, true) || ! match ($check) {
                'required' => true,
                'npi' => $path === 'prescriber.npi',
                'nanp' => $path === 'patient.phone',
                'positive' => in_array($path, ['medication.quantity', 'medication.days_supply'], true),
                default => false,
            }) {
                return false;
            }
        }

        return true;
    }
}
