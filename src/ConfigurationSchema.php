<?php

declare(strict_types=1);

namespace UniScript\Integration;

use InvalidArgumentException;
use stdClass;

/** Host-compatible scalar configuration, credential and resource profile (v2 strict + v3 x_ui). */
final class ConfigurationSchema
{
    public const array UI_HINT_KEYS = ['group', 'field_order', 'widget', 'option_labels', 'placeholder', 'help_text', 'advanced', 'visible_when', 'read_only', 'copyable'];

    public const array UI_WIDGETS = ['text', 'textarea', 'number', 'integer', 'checkbox', 'switch', 'select', 'radio', 'url', 'email', 'tel', 'date', 'timezone', 'catalog_picker', 'reference_picker', 'entity_picker', 'document_upload'];

    private const string SINGLE_LINE_FORBIDDEN = '/[<>\x00-\x1f\x7f\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private const string MULTI_LINE_FORBIDDEN = '/[<>\x00-\x09\x0b-\x1f\x7f\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public static function isSafeText(mixed $text, int $maxLength = 120, bool $multiline = false, bool $allowEmpty = false): bool
    {
        if (! is_string($text)) {
            return false;
        }
        if (! $allowEmpty && trim($text) === '') {
            return false;
        }
        $length = preg_match_all('/./us', $text);
        if ($length === false || $length > $maxLength) {
            return false;
        }

        return preg_match($multiline ? self::MULTI_LINE_FORBIDDEN : self::SINGLE_LINE_FORBIDDEN, $text) === 0;
    }

    public static function assertDefinition(mixed $schema, bool $credentials = false, bool $allowUiHints = false): void
    {
        $rootAllowed = ['type', 'title', 'description', 'properties', 'required', 'additionalProperties'];
        if ($allowUiHints) {
            $rootAllowed = [...$rootAllowed, 'x_ui', 'notices', 'error_guidance'];
        }
        if (! $schema instanceof stdClass
            || array_diff(array_keys(get_object_vars($schema)), $rootAllowed) !== []
            || ($schema->type ?? null) !== 'object'
            || ($schema->additionalProperties ?? null) !== false
            || ! ($schema->properties ?? null) instanceof stdClass
            || count(get_object_vars($schema->properties)) > 50
            || ! is_array($schema->required ?? null)
            || count(array_unique($schema->required, SORT_REGULAR)) !== count($schema->required)) {
            throw new InvalidArgumentException('configuration_schema_unsupported');
        }
        self::labels($schema);
        if ($allowUiHints) {
            self::assertRootUiMetadata($schema);
        }
        $fieldAllowed = ['type', 'title', 'description', 'enum', 'minLength', 'maxLength', 'minimum', 'maximum', 'pattern'];
        if ($allowUiHints) {
            $fieldAllowed[] = 'x_ui';
        }
        foreach (get_object_vars($schema->properties) as $name => $field) {
            if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $name)
                || ! $field instanceof stdClass
                || array_diff(array_keys(get_object_vars($field)), $fieldAllowed) !== []
                || ! in_array($field->type ?? null, $credentials ? ['string'] : ['string', 'boolean', 'integer', 'number'], true)) {
                throw new InvalidArgumentException('configuration_field_unsupported');
            }
            self::labels($field);
            if (property_exists($field, 'pattern') && ($field->type !== 'string' || ! is_string($field->pattern)
                || ! str_starts_with($field->pattern, '^') || ! str_ends_with($field->pattern, '$')
                || strlen($field->pattern) > 256 || preg_match('/[~\x00-\x1f\x7f]/', $field->pattern)
                || @preg_match(self::boundedPattern($field->pattern), '') === false)) {
                throw new InvalidArgumentException('configuration_string_pattern');
            }
            foreach (['minLength', 'maxLength'] as $key) {
                if (property_exists($field, $key) && ($field->type !== 'string' || ! is_int($field->{$key}) || $field->{$key} < 0 || $field->{$key} > 4096)) {
                    throw new InvalidArgumentException('configuration_string_bound');
                }
            }
            foreach (['minimum', 'maximum'] as $key) {
                if (property_exists($field, $key) && (! in_array($field->type, ['integer', 'number'], true) || ! self::type($field->{$key}, 'number'))) {
                    throw new InvalidArgumentException('configuration_number_bound');
                }
            }
            if (($field->minLength ?? 0) > ($field->maxLength ?? 4096) || (isset($field->minimum, $field->maximum) && $field->minimum > $field->maximum)) {
                throw new InvalidArgumentException('configuration_bounds_order');
            }
            if (property_exists($field, 'enum')) {
                if (! is_array($field->enum) || count($field->enum) < 1 || count($field->enum) > 100) {
                    throw new InvalidArgumentException('configuration_enum');
                }
                foreach ($field->enum as $value) {
                    if (! self::value($value, $field, false)) {
                        throw new InvalidArgumentException('configuration_enum_value');
                    }
                }
            }
            if ($allowUiHints && property_exists($field, 'x_ui')) {
                self::assertFieldUiHints($field->x_ui, $credentials);
            }
        }
        foreach ($schema->required as $name) {
            if (! is_string($name) || ! property_exists($schema->properties, $name)) {
                throw new InvalidArgumentException('configuration_required');
            }
        }
    }

    public static function validateValues(stdClass $schema, array $values, bool $credentials = false, bool $allowUiHints = false): void
    {
        self::assertDefinition($schema, $credentials, $allowUiHints);
        if (! JsonValue::object($values)) {
            throw new InvalidArgumentException('configuration_values_object');
        }
        foreach ($schema->required as $name) {
            if (! array_key_exists($name, $values)) {
                throw new InvalidArgumentException('configuration_value_required');
            }
        }
        foreach ($values as $name => $value) {
            if (! property_exists($schema->properties, $name) || ! self::value($value, $schema->properties->{$name})) {
                throw new InvalidArgumentException('configuration_value_invalid');
            }
        }
    }

    public static function assertFieldUiHints(mixed $hints, bool $isCredentialField = false): void
    {
        if (! $hints instanceof stdClass) {
            throw new InvalidArgumentException('configuration_x_ui_invalid');
        }
        $vars = get_object_vars($hints);
        if (array_diff(array_keys($vars), self::UI_HINT_KEYS) !== []) {
            throw new InvalidArgumentException('configuration_x_ui_key_unsupported');
        }
        if (array_key_exists('group', $vars) && ! self::isSafeText($vars['group'], 80)) {
            throw new InvalidArgumentException('configuration_x_ui_group');
        }
        if (array_key_exists('field_order', $vars)) {
            if (! is_array($vars['field_order']) || ! array_is_list($vars['field_order']) || count($vars['field_order']) > 50) {
                throw new InvalidArgumentException('configuration_x_ui_field_order');
            }
            $seen = [];
            foreach ($vars['field_order'] as $fieldName) {
                if (! is_string($fieldName) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $fieldName) !== 1 || in_array($fieldName, $seen, true)) {
                    throw new InvalidArgumentException('configuration_x_ui_field_order');
                }
                $seen[] = $fieldName;
            }
        }
        if (array_key_exists('widget', $vars) && (! is_string($vars['widget']) || ! in_array($vars['widget'], self::UI_WIDGETS, true))) {
            throw new InvalidArgumentException('configuration_x_ui_widget');
        }
        if (array_key_exists('option_labels', $vars)) {
            if (! $vars['option_labels'] instanceof stdClass || count(get_object_vars($vars['option_labels'])) > 100) {
                throw new InvalidArgumentException('configuration_x_ui_option_labels');
            }
            foreach (get_object_vars($vars['option_labels']) as $key => $label) {
                if (! is_string($key) || ! self::isSafeText($label, 120)) {
                    throw new InvalidArgumentException('configuration_x_ui_option_labels');
                }
            }
        }
        if (array_key_exists('placeholder', $vars) && ! self::isSafeText($vars['placeholder'], 120)) {
            throw new InvalidArgumentException('configuration_x_ui_placeholder');
        }
        if (array_key_exists('help_text', $vars) && ! self::isSafeText($vars['help_text'], 500, true)) {
            throw new InvalidArgumentException('configuration_x_ui_help_text');
        }
        foreach (['advanced', 'read_only', 'copyable'] as $flag) {
            if (array_key_exists($flag, $vars) && ! is_bool($vars[$flag])) {
                throw new InvalidArgumentException('configuration_x_ui_flag');
            }
        }
        if ($isCredentialField && ($vars['copyable'] ?? false) === true) {
            throw new InvalidArgumentException('configuration_x_ui_credential_copyable');
        }
        if (array_key_exists('visible_when', $vars)) {
            $rule = $vars['visible_when'];
            if (! $rule instanceof stdClass) {
                throw new InvalidArgumentException('configuration_x_ui_visible_when');
            }
            $ruleVars = get_object_vars($rule);
            if (array_diff(array_keys($ruleVars), ['field', 'equals', 'in']) !== []
                || ! is_string($ruleVars['field'] ?? null)
                || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $ruleVars['field'])
                || (array_key_exists('equals', $ruleVars) === array_key_exists('in', $ruleVars))) {
                throw new InvalidArgumentException('configuration_x_ui_visible_when');
            }
            if (array_key_exists('in', $ruleVars) && (! is_array($ruleVars['in']) || ! array_is_list($ruleVars['in']) || $ruleVars['in'] === [] || count($ruleVars['in']) > 50)) {
                throw new InvalidArgumentException('configuration_x_ui_visible_when');
            }
        }
    }

    public static function assertRootUiMetadata(stdClass $schema): void
    {
        if (property_exists($schema, 'x_ui')) {
            if (! $schema->x_ui instanceof stdClass) {
                throw new InvalidArgumentException('configuration_x_ui_invalid');
            }
            $vars = get_object_vars($schema->x_ui);
            if (array_diff(array_keys($vars), ['groups', 'field_order', 'submit_label']) !== []) {
                throw new InvalidArgumentException('configuration_x_ui_root_invalid');
            }
            if (array_key_exists('groups', $vars)) {
                if (! is_array($vars['groups']) || ! array_is_list($vars['groups']) || count($vars['groups']) > 20) {
                    throw new InvalidArgumentException('configuration_x_ui_groups');
                }
                foreach ($vars['groups'] as $group) {
                    if (! $group instanceof stdClass || array_diff(array_keys(get_object_vars($group)), ['key', 'title', 'description', 'advanced']) !== []
                        || ! is_string($group->key ?? null) || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $group->key)
                        || ! self::isSafeText($group->title ?? null, 120)
                        || (property_exists($group, 'description') && ! self::isSafeText($group->description, 500, true))
                        || (property_exists($group, 'advanced') && ! is_bool($group->advanced))) {
                        throw new InvalidArgumentException('configuration_x_ui_groups');
                    }
                }
            }
            if (array_key_exists('field_order', $vars)) {
                if (! is_array($vars['field_order']) || ! array_is_list($vars['field_order']) || count($vars['field_order']) > 50) {
                    throw new InvalidArgumentException('configuration_x_ui_field_order');
                }
                foreach ($vars['field_order'] as $fieldName) {
                    if (! is_string($fieldName) || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $fieldName)) {
                        throw new InvalidArgumentException('configuration_x_ui_field_order');
                    }
                }
            }
            if (array_key_exists('submit_label', $vars) && ! self::isSafeText($vars['submit_label'], 80)) {
                throw new InvalidArgumentException('configuration_x_ui_submit_label');
            }
        }
        if (property_exists($schema, 'notices')) {
            self::assertNotices($schema->notices);
        }
        if (property_exists($schema, 'error_guidance')) {
            self::assertErrorGuidance($schema->error_guidance);
        }
    }

    public static function assertNotices(mixed $notices): void
    {
        if (! is_array($notices) || ! array_is_list($notices) || count($notices) > 20) {
            throw new InvalidArgumentException('configuration_notices_invalid');
        }
        $seenIds = [];
        foreach ($notices as $notice) {
            if (! $notice instanceof stdClass) {
                throw new InvalidArgumentException('configuration_notices_invalid');
            }
            $vars = get_object_vars($notice);
            if (array_diff(array_keys($vars), ['id', 'tone', 'title', 'body', 'anchor', 'slot']) !== []
                || (array_key_exists('id', $vars) && (! is_string($vars['id']) || preg_match('/\A[a-z][a-z0-9._-]{0,99}\z/D', $vars['id']) !== 1 || in_array($vars['id'], $seenIds, true)))
                || ! in_array($vars['tone'] ?? null, ['info', 'success', 'warning', 'danger'], true)
                || ! self::isSafeText($vars['title'] ?? null, 120)
                || ! self::isSafeText($vars['body'] ?? null, 1000, true)
                || (array_key_exists('anchor', $vars) && (! is_string($vars['anchor']) || preg_match('/\A#[A-Za-z0-9._-]{1,120}\z/D', $vars['anchor']) !== 1))
                || (array_key_exists('slot', $vars) && (! is_string($vars['slot']) || $vars['slot'] === 'sender.order.fulfillment' || ! in_array($vars['slot'], StaticUi::TIER1_CANONICAL_SLOTS, true)))) {
                throw new InvalidArgumentException('configuration_notices_invalid');
            }
            if (array_key_exists('id', $vars)) {
                $seenIds[] = $vars['id'];
            }
        }
    }

    public static function assertErrorGuidance(mixed $guidance): void
    {
        if (! $guidance instanceof stdClass || count(get_object_vars($guidance)) > 100) {
            throw new InvalidArgumentException('configuration_error_guidance_invalid');
        }
        foreach (get_object_vars($guidance) as $reasonCode => $entry) {
            if (! is_string($reasonCode) || preg_match('/\A[a-z][a-z0-9._-]{0,99}\z/D', $reasonCode) !== 1 || ! $entry instanceof stdClass) {
                throw new InvalidArgumentException('configuration_error_guidance_invalid');
            }
            $vars = get_object_vars($entry);
            if (array_diff(array_keys($vars), ['title', 'guidance', 'suggested_action', 'anchor']) !== []
                || ! self::isSafeText($vars['title'] ?? null, 120)
                || ! self::isSafeText($vars['guidance'] ?? null, 1000, true)
                || (array_key_exists('suggested_action', $vars) && $vars['suggested_action'] !== null && (! is_string($vars['suggested_action']) || preg_match('/\A[a-z][a-z0-9._-]{0,99}\z/D', $vars['suggested_action']) !== 1))
                || (array_key_exists('anchor', $vars) && $vars['anchor'] !== null && (! is_string($vars['anchor']) || preg_match('/\A#[A-Za-z0-9._-]{1,120}\z/D', $vars['anchor']) !== 1))) {
                throw new InvalidArgumentException('configuration_error_guidance_invalid');
            }
        }
    }

    private static function boundedPattern(string $pattern): string
    {
        return '~(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)'.$pattern.'~uD';
    }

    private static function value(mixed $value, stdClass $field, bool $withEnum = true): bool
    {
        if (! self::type($value, $field->type)) {
            return false;
        }
        if (is_string($value) && (($length = preg_match_all('/./us', $value)) === false || $length < ($field->minLength ?? 0) || $length > ($field->maxLength ?? 4096))) {
            return false;
        }
        if (isset($field->pattern) && preg_match(self::boundedPattern($field->pattern), $value) !== 1) {
            return false;
        }
        if ((is_int($value) || is_float($value)) && ((isset($field->minimum) && $value < $field->minimum) || (isset($field->maximum) && $value > $field->maximum))) {
            return false;
        }

        return ! $withEnum || ! property_exists($field, 'enum') || in_array($value, $field->enum, true);
    }

    private static function type(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            default => false,
        };
    }

    private static function labels(stdClass $definition): void
    {
        foreach (['title' => 120, 'description' => 500] as $key => $limit) {
            if (property_exists($definition, $key) && (! is_string($definition->{$key}) || preg_match_all('/./us', $definition->{$key}) > $limit || preg_match(self::SINGLE_LINE_FORBIDDEN, $definition->{$key}) !== 0)) {
                throw new InvalidArgumentException('configuration_label');
            }
        }
    }
}
