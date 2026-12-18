<?php

declare(strict_types=1);

namespace UniScript\Integration;

use InvalidArgumentException;

final class Manifest
{
    public static function read(string $root): array
    {
        $json = file_get_contents($root.'/integration.json');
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
            $keys = [...$keys, 'configuration_schema', 'credential_schema', 'resource_schemas', 'ui', 'health', 'order_fields', 'api_permissions', 'bridge'];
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
                if (! $object->resource_schemas instanceof \stdClass || count(get_object_vars($object->resource_schemas)) > 50) {
                    throw new InvalidArgumentException('resource_schemas_object');
                }
                foreach (get_object_vars($object->resource_schemas) as $name => $path) {
                    if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $name)) {
                        throw new InvalidArgumentException('resource_schema_name');
                    }self::schemaFile($root, $path, false, true);
                    MappingSchemaPolicy::assertSafe(JsonDocument::decode(file_get_contents($root.'/'.$path)), array_keys(get_object_vars(JsonDocument::decode(file_get_contents($root.'/'.$manifest['credential_schema']))->properties)), $name);
                }
            }
        }
        StaticUi::inspect($root, $manifest);
        $requirements = HostRequirements::read($root);
        if (($requirements['contract_version'] ?? 1) === 2 && $requirements['package_id'] !== $manifest['package_id']) {
            throw new InvalidArgumentException('host_requirements_package_ownership');
        }
        if (array_key_exists('bridge', $manifest)) {
            self::bridge($root, $manifest, $requirements['transport_profiles'] ?? [], $contract['manifest']['bridge']);
        }
        foreach (['composer.json', 'composer.lock'] as $file) {
            JsonDocument::decode(file_get_contents($root.'/'.$file), true);
        }

        return $manifest;
    }

    private static function bridge(string $root, array $manifest, array $profiles, array $contract): void
    {
        $path = realpath($root).'/'.$contract['path'];
        if ($manifest['bridge'] !== $contract['path'] || realpath($path) !== $path || ! is_file($path) || filesize($path) > $contract['maximum_bytes']) {
            throw new InvalidArgumentException('manifest_bridge_file');
        }
        $bridge = JsonDocument::decode(file_get_contents($path));
        if (! $bridge instanceof \stdClass || array_diff(array_keys((array) $bridge), $contract['required'])
            || ! in_array($bridge->profile ?? null, $profiles, true) || ! in_array($bridge->operation ?? null, array_column($manifest['operations'], 'key'), true)
            || ! self::bridgeKey($bridge->default ?? null) || ! self::bridgeText($bridge->notice ?? null, 500) || ! ($bridge->controls ?? null) instanceof \stdClass) {
            throw new InvalidArgumentException('manifest_bridge_definition');
        }
        foreach ($bridge->controls as $operation => $controls) {
            if (! self::bridgeKey($operation) || ! $controls instanceof \stdClass) {
                throw new InvalidArgumentException('manifest_bridge_controls');
            }
            foreach ($controls as $field => $control) {
                if (! self::bridgeKey($field, true) || ! $control instanceof \stdClass
                    || array_diff(array_keys((array) $control), ['label', 'type', 'source', 'multiple', 'optional', 'exclude', 'options'])
                    || in_array(null, (array) $control, true) || ! self::bridgeText($control->label ?? null)
                    || ! in_array($control->type ?? 'text', ['text', 'tel', 'email', 'pdf'], true)
                    || (isset($control->source) && ! in_array($control->source, ['patient', 'prescription', 'webhook', 'order'], true))
                    || ! is_bool($control->multiple ?? false) || ! is_bool($control->optional ?? false)
                    || (isset($control->exclude) && ! self::bridgeKey($control->exclude, true))
                    || (isset($control->options) && (! is_array($control->options) || ! array_all($control->options, static fn (mixed $option): bool => self::bridgeText($option))))) {
                    throw new InvalidArgumentException('manifest_bridge_field');
                }
            }
        }
    }

    private static function bridgeKey(mixed $key, bool $path = false): bool
    {
        return is_string($key) && preg_match($path ? '/\A[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*\z/D' : '/\A[A-Za-z][A-Za-z0-9_]*\z/D', $key)
            && ! array_intersect(explode('.', $key), ['__proto__', 'constructor', 'prototype']);
    }

    private static function bridgeText(mixed $text, int $maximum = 120): bool
    {
        return is_string($text) && trim($text) !== '' && preg_match('/\A[^<>\x00-\x1f\x7f]{1,'.$maximum.'}\z/uD', $text) === 1;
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

    public static function inputSchema(array $input): \stdClass
    {
        return (object) [...$input, 'properties' => (object) array_map(static fn (array $field): object => (object) $field, $input['properties'] ?? [])];
    }

    private static function metadata(mixed $manifest, mixed $object, array $contract): void
    {
        if (! is_array($manifest) || ! $object instanceof \stdClass) {
            throw new InvalidArgumentException('manifest_object_required');
        }
        foreach (['runtime', 'capabilities', 'support'] as $group) {
            if (! ($object->{$group} ?? null) instanceof \stdClass) {
                throw new InvalidArgumentException('manifest_group_object');
            }
        }
        foreach ([$object->runtime->extensions ?? null, $object->operations ?? null, $object->capabilities->required ?? null, $object->capabilities->optional ?? null] as $list) {
            if (! is_array($list)) {
                throw new InvalidArgumentException('manifest_array_required');
            }
        }
        if (array_key_exists('api_permissions', $manifest)) {
            $rules = $contract['manifest']['api_permissions'];
            if (! is_array($object->api_permissions) || count($object->api_permissions) > $rules['max_items']) {
                throw new InvalidArgumentException('manifest_api_permissions');
            }
            $seen = [];
            foreach ($manifest['api_permissions'] as $permission) {
                if (! is_array($permission) || count($permission) !== 3
                    || ! is_string($permission['id'] ?? null) || ! preg_match('~\A'.$rules['id_pattern'].'\z~D', $permission['id']) || isset($seen[$permission['id']])
                    || ! in_array($permission['level'] ?? null, $rules['levels'], true)
                    || ! is_string($permission['purpose'] ?? null) || trim($permission['purpose']) === '' || ! preg_match('~\A'.$rules['purpose_pattern'].'\z~uD', $permission['purpose'])) {
                    throw new InvalidArgumentException('manifest_api_permissions');
                }
                $seen[$permission['id']] = true;
            }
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
            if (! ($object->operations[$index] ?? null) instanceof \stdClass || array_diff(['key', 'handler', 'input_schema', 'output_schema', 'required_capabilities'], array_keys($operation)) !== [] || array_diff(array_keys($operation), ['key', 'handler', 'input_schema', 'output_schema', 'required_capabilities', ...($manifest['manifest_version'] === 2 ? ['tool'] : [])]) !== [] || ! is_string($operation['key']) || strlen($operation['key']) > 100 || ! is_string($operation['handler']) || strlen($operation['handler']) > 240 || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*::[A-Za-z_][A-Za-z0-9_]*\z/D', $operation['handler']) || ! self::list($operation['required_capabilities'], 50) || array_diff($operation['required_capabilities'], $manifest['capabilities']['required']) !== []) {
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
}
