<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use InvalidArgumentException;
use UniScript\Integration\ConfigurationSchema;

/**
 * Fluent builder & strict validator for the 15 Tier 1 declarative UI primitives.
 * Enforces plain-text/BiDi hygiene, max depth 6, max nodes 120, and max 64 KiB payload.
 */
final class UiBuilder
{
    public const int MAX_DEPTH = 6;

    public const int MAX_NODES = 120;

    public const int MAX_BYTES = 65536;

    public const array PRIMITIVE_TYPES = [
        'stack',
        'grid',
        'card',
        'banner',
        'badge',
        'key_value_list',
        'checklist',
        'data_table',
        'form',
        'entity_picker',
        'action_button',
        'action_group',
        'document_action',
        'timeline',
        'tabs',
        'navigation_link',
        'text',
        'divider',
        'empty_state',
    ];

    public const array TONES = ['neutral', 'info', 'success', 'warning', 'danger'];

    public const array BANNER_TONES = ['info', 'success', 'warning', 'danger'];

    public const array CHECKLIST_STATUSES = ['pass', 'warn', 'fail', 'pending', 'unknown'];

    public const array ENTITY_PICKER_KINDS = ['catalog_item', 'patient', 'prescriber', 'reference', 'host_resource'];

    public const array DOCUMENT_ACTION_KINDS = ['attach_host_document', 'upload_pdf', 'download_pos_document'];

    public const array NAVIGATION_TARGETS = [
        'pharmacy.connection.setup',
        'pharmacy.connection.health',
        'pharmacy.webhooks.hub',
        'pharmacy.catalog.items',
        'pharmacy.patients.index',
        'pharmacy.patients.show',
        'pharmacy.prescribers.index',
        'pharmacy.orders.show',
        'pharmacy.shipping.index',
        'package_documentation',
    ];

    /** @var list<array<string, mixed>> */
    private array $blocks = [];

    public static function make(): self
    {
        return new self;
    }

    /** @param array<string, mixed> $block */
    public function add(array $block): self
    {
        $this->blocks[] = $block;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function blocks(bool $validate = true): array
    {
        if ($validate) {
            self::validateTree($this->blocks);
        }

        return $this->blocks;
    }

    /** 1a. Stack layout. @param list<array<string, mixed>> $children */
    public static function stack(array $children, string $direction = 'column', string $gap = 'md'): array
    {
        if (! in_array($direction, ['row', 'column'], true)) {
            throw new InvalidArgumentException('ui_invalid_stack_direction');
        }
        if (! in_array($gap, ['sm', 'md', 'lg'], true)) {
            throw new InvalidArgumentException('ui_invalid_gap');
        }

        return ['type' => 'stack', 'direction' => $direction, 'gap' => $gap, 'children' => array_values($children)];
    }

    /** 1b. Grid layout (1-3 columns). @param list<array<string, mixed>> $children */
    public static function grid(array $children, int $columns = 2, string $gap = 'md'): array
    {
        if ($columns < 1 || $columns > 3) {
            throw new InvalidArgumentException('ui_invalid_grid_columns');
        }

        return ['type' => 'grid', 'columns' => $columns, 'gap' => $gap, 'children' => array_values($children)];
    }

    /**
     * 2. Card container.
     *
     * @param  list<array<string, mixed>>  $children
     * @param  array<string, mixed>|null  $badge
     * @param  list<array<string, mixed>>  $footerActions
     */
    public static function card(
        string $title,
        array $children = [],
        ?string $subtitle = null,
        ?array $badge = null,
        bool $collapsible = false,
        array $footerActions = [],
    ): array {
        self::assertSingleLine($title, 120);
        $block = [
            'type' => 'card',
            'title' => $title,
            'collapsible' => $collapsible,
            'children' => array_values($children),
        ];
        if ($subtitle !== null) {
            self::assertSingleLine($subtitle, 200);
            $block['subtitle'] = $subtitle;
        }
        if ($badge !== null) {
            $block['badge'] = $badge;
        }
        if ($footerActions !== []) {
            $block['footer_actions'] = array_values($footerActions);
        }

        return $block;
    }

    /** 3. Banner alert. @param array<string, mixed>|null $action */
    public static function banner(string $tone, string $title, string $body, ?array $action = null): array
    {
        if (! in_array($tone, self::BANNER_TONES, true)) {
            throw new InvalidArgumentException('ui_invalid_banner_tone');
        }
        self::assertSingleLine($title, 120);
        self::assertMultiLine($body, 1000);
        $block = ['type' => 'banner', 'tone' => $tone, 'title' => $title, 'body' => $body];
        if ($action !== null) {
            $block['action'] = $action;
        }

        return $block;
    }

    /** 4. Compact status badge (only primitive allowed in compact list-row slots). */
    public static function badge(string $label, string $tone = 'neutral'): array
    {
        if (! in_array($tone, self::TONES, true)) {
            throw new InvalidArgumentException('ui_invalid_badge_tone');
        }
        self::assertSingleLine($label, 60);

        return ['type' => 'badge', 'label' => $label, 'tone' => $tone];
    }

    /** 5. Key-value list. @param list<array<string, mixed>> $items */
    public static function keyValueList(array $items): array
    {
        if (count($items) > 50) {
            throw new InvalidArgumentException('ui_key_value_limit');
        }
        $normalized = [];
        foreach ($items as $item) {
            self::assertSingleLine((string) ($item['label'] ?? ''), 120);
            self::assertSingleLine((string) ($item['value'] ?? ''), 300);
            $entry = ['label' => $item['label'], 'value' => $item['value']];
            if (isset($item['tone'])) {
                if (! in_array($item['tone'], self::TONES, true)) {
                    throw new InvalidArgumentException('ui_invalid_tone');
                }
                $entry['tone'] = $item['tone'];
            }
            foreach (['copyable', 'masked'] as $flag) {
                if (array_key_exists($flag, $item)) {
                    $entry[$flag] = (bool) $item[$flag];
                }
            }
            if (isset($item['badge']) && is_array($item['badge'])) {
                $entry['badge'] = $item['badge'];
            }
            if (isset($item['help']) && is_string($item['help'])) {
                self::assertMultiLine($item['help'], 300);
                $entry['help'] = $item['help'];
            }
            $normalized[] = $entry;
        }

        return ['type' => 'key_value_list', 'items' => $normalized];
    }

    /** 6. Health/preflight checklist. @param list<array<string, mixed>> $items */
    public static function checklist(array $items): array
    {
        if (count($items) > 64) {
            throw new InvalidArgumentException('ui_checklist_limit');
        }
        $normalized = [];
        foreach ($items as $item) {
            self::assertSingleLine((string) ($item['label'] ?? ''), 120);
            $status = $item['status'] ?? null;
            if (! is_string($status) || ! in_array($status, self::CHECKLIST_STATUSES, true)) {
                throw new InvalidArgumentException('ui_invalid_checklist_status');
            }
            $entry = ['label' => $item['label'], 'status' => $status];
            if (isset($item['detail']) && is_string($item['detail'])) {
                self::assertMultiLine($item['detail'], 500);
                $entry['detail'] = $item['detail'];
            }
            if (isset($item['level']) && is_string($item['level'])) {
                if (! in_array($item['level'], ['required', 'recommended', 'optional'], true)) {
                    throw new InvalidArgumentException('ui_invalid_checklist_level');
                }
                $entry['level'] = $item['level'];
            }
            $normalized[] = $entry;
        }

        return ['type' => 'checklist', 'items' => $normalized];
    }

    /**
     * 7. Paginated Data Table (<= 100 rows/page; bulk_actions MUST be mode: async & <= 50 max_batch).
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $options
     */
    public static function dataTable(array $columns, array $rows, array $options = []): array
    {
        if ($columns === [] || count($columns) > 20 || count($rows) > 100) {
            throw new InvalidArgumentException('ui_data_table_bounds');
        }
        foreach ($columns as $col) {
            self::assertSingleLine((string) ($col['key'] ?? ''), 64);
            self::assertSingleLine((string) ($col['label'] ?? ''), 80);
        }
        $block = ['type' => 'data_table', 'columns' => array_values($columns), 'rows' => array_values($rows)];
        if (isset($options['filter_bar']) && is_array($options['filter_bar'])) {
            $block['filter_bar'] = $options['filter_bar'];
        }
        if (isset($options['pagination']) && is_array($options['pagination'])) {
            $block['pagination'] = $options['pagination'];
        }
        if (isset($options['row_actions']) && is_array($options['row_actions'])) {
            $block['row_actions'] = array_values($options['row_actions']);
        }
        if (isset($options['bulk_actions']) && is_array($options['bulk_actions'])) {
            $bulk = [];
            foreach ($options['bulk_actions'] as $action) {
                if (($action['mode'] ?? 'async') !== 'async') {
                    throw new InvalidArgumentException('ui_bulk_action_must_be_async');
                }
                $maxItems = (int) ($action['max_items'] ?? 50);
                if ($maxItems < 1 || $maxItems > 50) {
                    throw new InvalidArgumentException('ui_bulk_action_batch_limit');
                }
                $bulk[] = [...$action, 'mode' => 'async', 'max_items' => $maxItems];
            }
            $block['bulk_actions'] = $bulk;
        }

        return $block;
    }

    /**
     * 8. Declarative Form.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>|null  $confirm
     */
    public static function form(string $formId, string $actionKey, array $fields, string $submitLabel = 'Submit', ?array $confirm = null): array
    {
        self::assertSingleLine($formId, 64);
        self::assertActionKey($actionKey);
        self::assertSingleLine($submitLabel, 60);
        $block = [
            'type' => 'form',
            'form_id' => $formId,
            'action_key' => $actionKey,
            'fields' => array_values($fields),
            'submit_label' => $submitLabel,
        ];
        if ($confirm !== null) {
            $block['confirm'] = $confirm;
        }

        return $block;
    }

    /** 9. Unified Entity Mapping Picker. @param array<string, mixed> $options */
    public static function entityPicker(string $name, string $entityKind, string $label, array $options = []): array
    {
        if (! in_array($entityKind, self::ENTITY_PICKER_KINDS, true)) {
            throw new InvalidArgumentException('ui_invalid_entity_picker_kind');
        }
        self::assertSingleLine($name, 64);
        self::assertSingleLine($label, 120);
        $block = ['type' => 'entity_picker', 'name' => $name, 'entity_kind' => $entityKind, 'label' => $label];
        foreach (['multiple', 'auto_suggest', 'allow_manual_override', 'allow_create'] as $flag) {
            if (array_key_exists($flag, $options)) {
                $block[$flag] = (bool) $options[$flag];
            }
        }
        foreach (['exclude_field', 'placeholder', 'action_key', 'selected_label', 'selected_id'] as $strField) {
            if (isset($options[$strField]) && is_string($options[$strField])) {
                self::assertSingleLine($options[$strField], 160);
                $block[$strField] = $options[$strField];
            }
        }

        return $block;
    }

    /** 10a. Action Button. @param array<string, mixed> $options */
    public static function actionButton(string $actionKey, string $label, array $options = []): array
    {
        self::assertActionKey($actionKey);
        self::assertSingleLine($label, 80);
        $variant = (string) ($options['variant'] ?? 'secondary');
        if (! in_array($variant, ['primary', 'secondary', 'outline', 'destructive', 'ghost'], true)) {
            throw new InvalidArgumentException('ui_invalid_button_variant');
        }
        $mode = (string) ($options['mode'] ?? 'sync');
        if (! in_array($mode, ['sync', 'async'], true)) {
            throw new InvalidArgumentException('ui_invalid_action_mode');
        }
        $block = [
            'type' => 'action_button',
            'action_key' => $actionKey,
            'label' => $label,
            'variant' => $variant,
            'mode' => $mode,
        ];
        if (array_key_exists('disabled', $options)) {
            $block['disabled'] = (bool) $options['disabled'];
        }
        if (isset($options['confirm']) && is_array($options['confirm'])) {
            $block['confirm'] = $options['confirm'];
        }
        if (isset($options['modal_form']) && is_array($options['modal_form'])) {
            $block['modal_form'] = $options['modal_form'];
        }

        return $block;
    }

    /** 10b. Action Group. @param list<array<string, mixed>> $actions */
    public static function actionGroup(array $actions): array
    {
        return ['type' => 'action_group', 'actions' => array_values($actions)];
    }

    /** 11. Document Action (<= 8 MiB host streaming/multipart). @param array<string, mixed> $options */
    public static function documentAction(string $kind, string $label, array $options = []): array
    {
        if (! in_array($kind, self::DOCUMENT_ACTION_KINDS, true)) {
            throw new InvalidArgumentException('ui_invalid_document_action_kind');
        }
        self::assertSingleLine($label, 80);
        $block = ['type' => 'document_action', 'kind' => $kind, 'label' => $label];
        if (isset($options['action_key']) && is_string($options['action_key'])) {
            self::assertActionKey($options['action_key']);
            $block['action_key'] = $options['action_key'];
        }
        if (isset($options['document_handle']) && is_string($options['document_handle'])) {
            self::assertSingleLine($options['document_handle'], 120);
            $block['document_handle'] = $options['document_handle'];
        }
        if (isset($options['max_bytes']) && is_int($options['max_bytes'])) {
            if ($options['max_bytes'] < 1 || $options['max_bytes'] > 8388608) {
                throw new InvalidArgumentException('ui_document_size_limit');
            }
            $block['max_bytes'] = $options['max_bytes'];
        }

        return $block;
    }

    /** 12. Timeline. @param list<array<string, mixed>> $steps */
    public static function timeline(array $steps): array
    {
        $normalized = [];
        foreach ($steps as $step) {
            self::assertSingleLine((string) ($step['label'] ?? ''), 120);
            $status = (string) ($step['status'] ?? 'pending');
            if (! in_array($status, ['completed', 'current', 'pending', 'failed', 'skipped'], true)) {
                throw new InvalidArgumentException('ui_invalid_timeline_status');
            }
            $entry = ['label' => $step['label'], 'status' => $status];
            if (isset($step['timestamp']) && is_string($step['timestamp'])) {
                self::assertSingleLine($step['timestamp'], 64);
                $entry['timestamp'] = $step['timestamp'];
            }
            if (isset($step['detail']) && is_string($step['detail'])) {
                self::assertMultiLine($step['detail'], 500);
                $entry['detail'] = $step['detail'];
            }
            $normalized[] = $entry;
        }

        return ['type' => 'timeline', 'steps' => $normalized];
    }

    /** 13. Tabs (max 6 sub-tabs). @param list<array{key: string, label: string, children: list<array<string, mixed>>}> $tabs */
    public static function tabs(array $tabs): array
    {
        if ($tabs === [] || count($tabs) > 6) {
            throw new InvalidArgumentException('ui_tabs_limit');
        }
        $normalized = [];
        foreach ($tabs as $tab) {
            self::assertSingleLine((string) ($tab['key'] ?? ''), 64);
            self::assertSingleLine((string) ($tab['label'] ?? ''), 60);
            $normalized[] = [
                'key' => $tab['key'],
                'label' => $tab['label'],
                'children' => array_values($tab['children'] ?? []),
            ];
        }

        return ['type' => 'tabs', 'tabs' => $normalized];
    }

    /** 14. Closed-enum Navigation Link. @param array<string, string> $params */
    public static function navigationLink(string $target, string $label, array $params = []): array
    {
        if (! in_array($target, self::NAVIGATION_TARGETS, true)) {
            throw new InvalidArgumentException('ui_invalid_navigation_target');
        }
        self::assertSingleLine($label, 120);
        $block = ['type' => 'navigation_link', 'target' => $target, 'label' => $label];
        if ($params !== []) {
            foreach ($params as $key => $value) {
                if ($key === 'anchor' && preg_match('/\A#[A-Za-z0-9._-]{1,120}\z/D', (string) $value) !== 1) {
                    throw new InvalidArgumentException('ui_invalid_anchor');
                }
                self::assertSingleLine((string) $value, 120);
            }
            $block['params'] = $params;
        }

        return $block;
    }

    /** 15a. Text primitive. */
    public static function text(string $content, string $variant = 'body'): array
    {
        if (! in_array($variant, ['heading', 'subheading', 'body', 'muted', 'code'], true)) {
            throw new InvalidArgumentException('ui_invalid_text_variant');
        }
        self::assertMultiLine($content, 2000);

        return ['type' => 'text', 'variant' => $variant, 'content' => $content];
    }

    /** 15b. Divider primitive. */
    public static function divider(): array
    {
        return ['type' => 'divider'];
    }

    /** 15c. Empty state primitive. @param array<string, mixed>|null $action */
    public static function emptyState(string $title, ?string $description = null, ?array $action = null): array
    {
        self::assertSingleLine($title, 120);
        $block = ['type' => 'empty_state', 'title' => $title];
        if ($description !== null) {
            self::assertMultiLine($description, 500);
            $block['description'] = $description;
        }
        if ($action !== null) {
            $block['action'] = $action;
        }

        return $block;
    }

    /** Validate a full Tier 1 block list against depth, node count, byte size, and primitive allowlist. */
    public static function validateTree(array $blocks): void
    {
        if (strlen(json_encode($blocks, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
            throw new InvalidArgumentException('ui_tree_bytes_exceeded');
        }
        $nodes = 0;
        foreach ($blocks as $block) {
            self::validateNode($block, 1, $nodes);
        }
    }

    private static function validateNode(mixed $node, int $depth, int &$nodes): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('ui_tree_depth_exceeded');
        }
        if (++$nodes > self::MAX_NODES) {
            throw new InvalidArgumentException('ui_tree_nodes_exceeded');
        }
        if (! is_array($node) || ! is_string($node['type'] ?? null) || ! in_array($node['type'], self::PRIMITIVE_TYPES, true)) {
            throw new InvalidArgumentException('ui_invalid_primitive');
        }
        foreach (['children', 'footer_actions', 'actions', 'row_actions'] as $childKey) {
            if (isset($node[$childKey]) && is_array($node[$childKey])) {
                foreach ($node[$childKey] as $child) {
                    self::validateNode($child, $depth + 1, $nodes);
                }
            }
        }
        if (isset($node['tabs']) && is_array($node['tabs'])) {
            foreach ($node['tabs'] as $tab) {
                foreach ($tab['children'] ?? [] as $child) {
                    self::validateNode($child, $depth + 1, $nodes);
                }
            }
        }
        if (isset($node['action']) && is_array($node['action'])) {
            self::validateNode($node['action'], $depth + 1, $nodes);
        }
        if (isset($node['badge']) && is_array($node['badge'])) {
            self::validateNode($node['badge'], $depth + 1, $nodes);
        }
    }

    private static function assertSingleLine(string $text, int $maxLength): void
    {
        if (! ConfigurationSchema::isSafeText($text, $maxLength, false)) {
            throw new InvalidArgumentException('ui_unsafe_text');
        }
    }

    private static function assertMultiLine(string $text, int $maxLength): void
    {
        if (! ConfigurationSchema::isSafeText($text, $maxLength, true)) {
            throw new InvalidArgumentException('ui_unsafe_text');
        }
    }

    private static function assertActionKey(string $actionKey): void
    {
        if (preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]+)+\z/D', $actionKey) !== 1 || strlen($actionKey) > 100) {
            throw new InvalidArgumentException('ui_invalid_action_key');
        }
    }
}
