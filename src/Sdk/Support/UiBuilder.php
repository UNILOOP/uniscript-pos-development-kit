<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use InvalidArgumentException;
use UniScript\Integration\ConfigurationSchema;

/**
 * Fluent builder & strict validator for the 15 Tier 1 declarative UI primitives (19 concrete types)
 * and the strict structured allowlist for sender.order.fulfillment.
 * Matches host PackageUiBlockValidator closed keys, enums, icons, depth 6, 120 nodes, and 64 KiB budget.
 */
final class UiBuilder
{
    public const int MAX_DEPTH = 6;

    public const int MAX_NODES = 120;

    public const int MAX_BYTES = 65536;

    public const array ALLOWED_ICONS = [
        'activity',
        'alert-circle',
        'alert-triangle',
        'arrow-right',
        'building-2',
        'calendar',
        'check',
        'check-circle',
        'clipboard-check',
        'clock',
        'copy',
        'download',
        'external-link',
        'file-text',
        'filter',
        'info',
        'key',
        'link',
        'loader',
        'lock',
        'mail',
        'package',
        'pill',
        'plus',
        'refresh-cw',
        'search',
        'send',
        'settings',
        'shield-check',
        'stethoscope',
        'truck',
        'upload',
        'user',
        'users',
        'webhook',
        'x-circle',
    ];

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

    public const array BUTTON_VARIANTS = ['primary', 'secondary', 'outline', 'ghost', 'destructive'];

    public const array CHECKLIST_STATUSES = ['pass', 'warn', 'fail', 'pending', 'unknown'];

    public const array TIMELINE_STATUSES = ['completed', 'current', 'pending', 'warning', 'failed', 'cancelled'];

    public const array ENTITY_PICKER_KINDS = ['catalog_item', 'patient', 'prescriber', 'reference', 'host_resource'];

    public const array DOCUMENT_OPERATIONS = ['attach_host_document', 'upload_pdf', 'download_pos_document'];

    public const array NAVIGATION_TARGETS = [
        'connection.setup',
        'connection.health',
        'connection.webhooks',
        'connection.catalog',
        'connection.patients',
        'connection.prescribers',
        'connection.references',
        'connection.workbench',
        'orders.index',
        'orders.show',
        'patients.index',
        'patients.show',
        'prescribers.index',
        'prescribers.show',
        'catalog.index',
        'catalog.item',
        'shipping.index',
        'webhooks.index',
        'package_documentation',
    ];

    private const string IDENTIFIER_PATTERN = '/\A[a-z][a-z0-9._-]{0,99}\z/D';

    private const string FIELD_NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/D';

    private const string TOKEN_PATTERN = '/\A[a-z][a-z0-9._-]{0,63}\z/D';

    private const string CARRIER_TOKEN_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9 _-]{0,39}\z/D';

    private const string HANDLE_PATTERN = '/\A[A-Za-z0-9._-]{1,120}\z/D';

    private const string ANCHOR_PATTERN = '/\A#[A-Za-z0-9._-]{1,120}\z/D';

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

    /**
     * Strict structured allowlist payload for sender.order.fulfillment (zero arbitrary dynamic text).
     *
     * @return array<string, mixed>
     */
    public static function senderFulfillment(
        string $milestoneCode,
        bool $trackingPresent,
        bool $shipped,
        bool $delivered,
        ?string $carrier = null,
        ?string $date = null,
        ?string $noticeCode = null,
    ): array {
        $payload = [
            'milestone_code' => $milestoneCode,
            'tracking_present' => $trackingPresent,
            'shipped' => $shipped,
            'delivered' => $delivered,
        ];
        if ($carrier !== null) {
            $payload['carrier'] = $carrier;
        }
        if ($date !== null) {
            $payload['date'] = $date;
        }
        if ($noticeCode !== null) {
            $payload['notice_code'] = $noticeCode;
        }
        self::validateSenderFulfillment($payload);

        return $payload;
    }

    /** Validate a strict structured sender.order.fulfillment payload. @param array<string, mixed> $payload */
    public static function validateSenderFulfillment(array $payload): void
    {
        $allowed = ['milestone_code', 'carrier', 'tracking_present', 'shipped', 'delivered', 'date', 'notice_code'];
        if (($payload !== [] && array_is_list($payload)) || array_diff(array_keys($payload), $allowed) !== []) {
            throw new InvalidArgumentException('ui_sender_fulfillment_keys');
        }
        $milestone = $payload['milestone_code'] ?? null;
        if (! is_string($milestone) || preg_match(self::TOKEN_PATTERN, $milestone) !== 1) {
            throw new InvalidArgumentException('ui_sender_fulfillment_milestone');
        }
        foreach (['tracking_present', 'shipped', 'delivered'] as $boolField) {
            if (! array_key_exists($boolField, $payload) || ! is_bool($payload[$boolField])) {
                throw new InvalidArgumentException('ui_sender_fulfillment_bool');
            }
        }
        if (array_key_exists('carrier', $payload) && $payload['carrier'] !== null) {
            $carrier = $payload['carrier'];
            if (! is_string($carrier) || $carrier !== trim($carrier) || preg_match(self::CARRIER_TOKEN_PATTERN, $carrier) !== 1) {
                throw new InvalidArgumentException('ui_sender_fulfillment_carrier');
            }
        }
        if (array_key_exists('date', $payload) && $payload['date'] !== null) {
            $date = $payload['date'];
            if (! is_string($date) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new InvalidArgumentException('ui_sender_fulfillment_date');
            }
        }
        if (array_key_exists('notice_code', $payload) && $payload['notice_code'] !== null) {
            $notice = $payload['notice_code'];
            if (! is_string($notice) || preg_match(self::TOKEN_PATTERN, $notice) !== 1) {
                throw new InvalidArgumentException('ui_sender_fulfillment_notice');
            }
        }
    }

    /** 1a. Stack layout. @param list<array<string, mixed>> $children */
    public static function stack(array $children, string $direction = 'column', string $gap = 'md', ?string $align = null): array
    {
        if (! in_array($direction, ['row', 'column'], true)) {
            throw new InvalidArgumentException('ui_invalid_stack_direction');
        }
        if (! in_array($gap, ['none', 'xs', 'sm', 'md', 'lg'], true)) {
            throw new InvalidArgumentException('ui_invalid_gap');
        }
        $block = ['type' => 'stack', 'direction' => $direction, 'gap' => $gap, 'children' => array_values($children)];
        if ($align !== null) {
            if (! in_array($align, ['start', 'center', 'end', 'stretch'], true)) {
                throw new InvalidArgumentException('ui_invalid_align');
            }
            $block['align'] = $align;
        }

        return $block;
    }

    /** 1b. Grid layout (1-3 columns). @param list<array<string, mixed>> $children */
    public static function grid(array $children, int $columns = 2, string $gap = 'md'): array
    {
        if ($columns < 1 || $columns > 3) {
            throw new InvalidArgumentException('ui_invalid_grid_columns');
        }
        if (! in_array($gap, ['none', 'xs', 'sm', 'md', 'lg'], true)) {
            throw new InvalidArgumentException('ui_invalid_gap');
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
        ?string $icon = null,
        ?bool $defaultOpen = null,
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
            $block['badge'] = self::normalizeInlineBadge($badge);
        }
        if ($icon !== null) {
            self::assertIcon($icon);
            $block['icon'] = $icon;
        }
        if ($defaultOpen !== null) {
            $block['default_open'] = $defaultOpen;
        }
        if ($footerActions !== []) {
            $block['footer_actions'] = array_values($footerActions);
        }

        return $block;
    }

    /** 3. Banner alert. @param array<string, mixed>|null $action */
    public static function banner(string $tone, string $title, string $body, ?array $action = null, ?string $icon = null): array
    {
        if (! in_array($tone, self::BANNER_TONES, true)) {
            throw new InvalidArgumentException('ui_invalid_banner_tone');
        }
        self::assertSingleLine($title, 120);
        self::assertMultiLine($body, 1000);
        $block = ['type' => 'banner', 'tone' => $tone, 'title' => $title, 'body' => $body];
        if ($icon !== null) {
            self::assertIcon($icon);
            $block['icon'] = $icon;
        }
        if ($action !== null) {
            $block['action'] = $action;
        }

        return $block;
    }

    /** 4a. Standalone badge block (only primitive allowed in compact list-row slots). */
    public static function badge(string $label, string $tone = 'neutral', ?string $icon = null): array
    {
        if (! in_array($tone, self::TONES, true)) {
            throw new InvalidArgumentException('ui_invalid_badge_tone');
        }
        self::assertSingleLine($label, 60);
        $block = ['type' => 'badge', 'label' => $label, 'tone' => $tone];
        if ($icon !== null) {
            self::assertIcon($icon);
            $block['icon'] = $icon;
        }

        return $block;
    }

    /** 4b. Inline badge object (without 'type') for embedding inside card, key_value_list, data_table cell, or tabs. */
    public static function inlineBadge(string $label, string $tone = 'neutral', ?string $icon = null): array
    {
        if (! in_array($tone, self::TONES, true)) {
            throw new InvalidArgumentException('ui_invalid_badge_tone');
        }
        self::assertSingleLine($label, 60);
        $badge = ['label' => $label, 'tone' => $tone];
        if ($icon !== null) {
            self::assertIcon($icon);
            $badge['icon'] = $icon;
        }

        return $badge;
    }

    /** 5. Key-value list. @param list<array<string, mixed>> $items */
    public static function keyValueList(array $items): array
    {
        if ($items === [] || count($items) > 50) {
            throw new InvalidArgumentException('ui_key_value_limit');
        }
        $normalized = [];
        foreach ($items as $item) {
            self::assertSingleLine((string) ($item['label'] ?? ''), 80);
            self::assertSingleLine((string) ($item['value'] ?? ''), 240);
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
                $entry['badge'] = self::normalizeInlineBadge($item['badge']);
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
        if ($items === [] || count($items) > 64) {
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
     * 7. Paginated Data Table (<= 100 rows/page; bulk_actions MUST be mode: async & max_batch_size <= 50).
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
            $colKey = (string) ($col['key'] ?? '');
            if (preg_match(self::FIELD_NAME_PATTERN, $colKey) !== 1) {
                throw new InvalidArgumentException('ui_data_table_column_key');
            }
            self::assertSingleLine((string) ($col['label'] ?? ''), 80);
        }
        $normalizedRows = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || preg_match(self::HANDLE_PATTERN, $row['id']) !== 1) {
                throw new InvalidArgumentException('ui_data_table_row_id');
            }
            if (array_key_exists('cells', $row) && is_array($row['cells'])) {
                $cells = $row['cells'];
            } else {
                $cells = array_diff_key($row, ['id' => true]);
            }
            foreach ($cells as $cKey => $cVal) {
                if (is_array($cVal)) {
                    $cells[$cKey] = self::normalizeInlineBadge($cVal);
                }
            }
            $normalizedRows[] = ['id' => $row['id'], 'cells' => $cells];
        }
        $block = ['type' => 'data_table', 'columns' => array_values($columns), 'rows' => $normalizedRows];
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
                $maxBatch = $action['max_batch_size'] ?? ($action['max_items'] ?? 50);
                if (! is_int($maxBatch) || $maxBatch < 1 || $maxBatch > 50) {
                    throw new InvalidArgumentException('ui_bulk_action_batch_limit');
                }
                self::assertIdentifier((string) ($action['action_key'] ?? ''));
                self::assertSingleLine((string) ($action['label'] ?? ''), 80);
                $entry = [
                    'action_key' => $action['action_key'],
                    'label' => $action['label'],
                    'mode' => 'async',
                    'max_batch_size' => $maxBatch,
                ];
                if (isset($action['variant'])) {
                    if (! in_array($action['variant'], self::BUTTON_VARIANTS, true)) {
                        throw new InvalidArgumentException('ui_invalid_button_variant');
                    }
                    $entry['variant'] = $action['variant'];
                }
                if (isset($action['icon'])) {
                    self::assertIcon((string) $action['icon']);
                    $entry['icon'] = $action['icon'];
                }
                if (isset($action['confirm']) && is_array($action['confirm'])) {
                    $entry['confirm'] = $action['confirm'];
                }
                $bulk[] = $entry;
            }
            $block['bulk_actions'] = $bulk;
        }
        if (isset($options['empty_message']) && is_string($options['empty_message'])) {
            self::assertSingleLine($options['empty_message'], 200);
            $block['empty_message'] = $options['empty_message'];
        }

        return $block;
    }

    /**
     * 8. Declarative Form.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>|null  $confirm
     */
    public static function form(string $formId, string $actionKey, array $fields, string $submitLabel = 'Submit', ?array $confirm = null, ?string $mode = null): array
    {
        self::assertIdentifier($formId);
        self::assertIdentifier($actionKey);
        self::assertSingleLine($submitLabel, 60);
        if ($fields === [] || count($fields) > 50) {
            throw new InvalidArgumentException('ui_form_fields_limit');
        }
        $block = [
            'type' => 'form',
            'form_id' => $formId,
            'action_key' => $actionKey,
            'fields' => array_values($fields),
            'submit_label' => $submitLabel,
        ];
        if ($mode !== null) {
            if (! in_array($mode, ['sync', 'async'], true)) {
                throw new InvalidArgumentException('ui_invalid_action_mode');
            }
            $block['mode'] = $mode;
        }
        if ($confirm !== null) {
            $block['confirm'] = $confirm;
        }

        return $block;
    }

    /** 9. Unified Entity Mapping Picker. @param array<string, mixed> $options */
    public static function entityPicker(string $name, string $entityKind, string $label, array $options = []): array
    {
        if (preg_match(self::FIELD_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('ui_invalid_entity_picker_name');
        }
        if (! in_array($entityKind, self::ENTITY_PICKER_KINDS, true)) {
            throw new InvalidArgumentException('ui_invalid_entity_picker_kind');
        }
        self::assertSingleLine($label, 120);
        $allowedOptionKeys = ['action_key', 'multiple', 'exclude_field', 'auto_suggest', 'allow_manual_override', 'allow_create', 'placeholder', 'help_text', 'min_chars'];
        if (array_diff(array_keys($options), $allowedOptionKeys) !== []) {
            throw new InvalidArgumentException('ui_entity_picker_option_unsupported');
        }
        $block = ['type' => 'entity_picker', 'name' => $name, 'label' => $label, 'entity_kind' => $entityKind];
        if (isset($options['action_key'])) {
            self::assertIdentifier((string) $options['action_key']);
            $block['action_key'] = $options['action_key'];
        }
        foreach (['multiple', 'auto_suggest', 'allow_manual_override', 'allow_create'] as $flag) {
            if (array_key_exists($flag, $options)) {
                $block[$flag] = (bool) $options[$flag];
            }
        }
        if (isset($options['exclude_field'])) {
            if (! is_string($options['exclude_field']) || preg_match(self::FIELD_NAME_PATTERN, $options['exclude_field']) !== 1) {
                throw new InvalidArgumentException('ui_invalid_exclude_field');
            }
            $block['exclude_field'] = $options['exclude_field'];
        }
        if (isset($options['placeholder'])) {
            self::assertSingleLine((string) $options['placeholder'], 120);
            $block['placeholder'] = $options['placeholder'];
        }
        if (isset($options['help_text'])) {
            self::assertMultiLine((string) $options['help_text'], 500);
            $block['help_text'] = $options['help_text'];
        }
        if (isset($options['min_chars'])) {
            if (! is_int($options['min_chars']) || $options['min_chars'] < 1 || $options['min_chars'] > 10) {
                throw new InvalidArgumentException('ui_invalid_min_chars');
            }
            $block['min_chars'] = $options['min_chars'];
        }

        return $block;
    }

    /** 10a. Action Button. @param array<string, mixed> $options */
    public static function actionButton(string $actionKey, string $label, array $options = []): array
    {
        self::assertIdentifier($actionKey);
        self::assertSingleLine($label, 80);
        $variant = (string) ($options['variant'] ?? 'secondary');
        if (! in_array($variant, self::BUTTON_VARIANTS, true)) {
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
        if (isset($options['icon'])) {
            self::assertIcon((string) $options['icon']);
            $block['icon'] = $options['icon'];
        }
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
    public static function actionGroup(array $actions, ?string $label = null): array
    {
        if ($actions === [] || count($actions) > 10) {
            throw new InvalidArgumentException('ui_action_group_bounds');
        }
        $block = ['type' => 'action_group', 'actions' => array_values($actions)];
        if ($label !== null) {
            self::assertSingleLine($label, 80);
            $block['label'] = $label;
        }

        return $block;
    }

    /** 11. Document Action (<= 8 MiB PDF host streaming/multipart). @param array<string, mixed> $options */
    public static function documentAction(string $operation, string $actionKey, string $label, array $options = []): array
    {
        if (! in_array($operation, self::DOCUMENT_OPERATIONS, true)) {
            throw new InvalidArgumentException('ui_invalid_document_action_operation');
        }
        self::assertIdentifier($actionKey);
        self::assertSingleLine($label, 80);
        $allowedOptionKeys = ['max_bytes', 'accept_mime_types', 'document_handle', 'variant', 'icon'];
        if (array_diff(array_keys($options), $allowedOptionKeys) !== []) {
            throw new InvalidArgumentException('ui_document_action_option_unsupported');
        }
        $block = [
            'type' => 'document_action',
            'operation' => $operation,
            'action_key' => $actionKey,
            'label' => $label,
        ];
        if (isset($options['max_bytes'])) {
            if (! is_int($options['max_bytes']) || $options['max_bytes'] < 1 || $options['max_bytes'] > 8388608) {
                throw new InvalidArgumentException('ui_document_size_limit');
            }
            $block['max_bytes'] = $options['max_bytes'];
        }
        if (isset($options['accept_mime_types'])) {
            $mimes = $options['accept_mime_types'];
            if (! is_array($mimes) || ! array_is_list($mimes) || $mimes === [] || array_diff($mimes, ['application/pdf']) !== []) {
                throw new InvalidArgumentException('ui_document_mime_invalid');
            }
            $block['accept_mime_types'] = $mimes;
        }
        if (isset($options['document_handle'])) {
            if (! is_string($options['document_handle']) || preg_match(self::HANDLE_PATTERN, $options['document_handle']) !== 1) {
                throw new InvalidArgumentException('ui_document_handle_invalid');
            }
            $block['document_handle'] = $options['document_handle'];
        }
        if (isset($options['variant'])) {
            if (! in_array($options['variant'], self::BUTTON_VARIANTS, true)) {
                throw new InvalidArgumentException('ui_invalid_button_variant');
            }
            $block['variant'] = $options['variant'];
        }
        if (isset($options['icon'])) {
            self::assertIcon((string) $options['icon']);
            $block['icon'] = $options['icon'];
        }

        return $block;
    }

    /** 12. Timeline. @param list<array<string, mixed>> $steps */
    public static function timeline(array $steps): array
    {
        if ($steps === [] || count($steps) > 50) {
            throw new InvalidArgumentException('ui_timeline_bounds');
        }
        $normalized = [];
        foreach ($steps as $step) {
            self::assertSingleLine((string) ($step['label'] ?? ''), 120);
            $status = (string) ($step['status'] ?? 'pending');
            if (! in_array($status, self::TIMELINE_STATUSES, true)) {
                throw new InvalidArgumentException('ui_invalid_timeline_status');
            }
            $entry = ['label' => $step['label'], 'status' => $status];
            if (isset($step['timestamp']) && is_string($step['timestamp'])) {
                self::assertSingleLine($step['timestamp'], 40);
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

    /**
     * 13. Tabs (max 6 sub-tabs; each tab uses closed keys id, label, icon?, badge?, children).
     *
     * @param  list<array<string, mixed>>  $tabs
     */
    public static function tabs(array $tabs, ?string $defaultTab = null): array
    {
        if ($tabs === [] || count($tabs) > 6) {
            throw new InvalidArgumentException('ui_tabs_limit');
        }
        $normalized = [];
        $ids = [];
        foreach ($tabs as $tab) {
            $id = (string) ($tab['id'] ?? '');
            self::assertIdentifier($id);
            if (in_array($id, $ids, true)) {
                throw new InvalidArgumentException('ui_tabs_duplicate_id');
            }
            $ids[] = $id;
            self::assertSingleLine((string) ($tab['label'] ?? ''), 60);
            $entry = [
                'id' => $id,
                'label' => $tab['label'],
                'children' => array_values($tab['children'] ?? []),
            ];
            if (isset($tab['icon'])) {
                self::assertIcon((string) $tab['icon']);
                $entry['icon'] = $tab['icon'];
            }
            if (isset($tab['badge']) && is_array($tab['badge'])) {
                $entry['badge'] = self::normalizeInlineBadge($tab['badge']);
            }
            $normalized[] = $entry;
        }
        $block = ['type' => 'tabs', 'tabs' => $normalized];
        if ($defaultTab !== null) {
            if (! in_array($defaultTab, $ids, true)) {
                throw new InvalidArgumentException('ui_tabs_invalid_default');
            }
            $block['default_tab'] = $defaultTab;
        }

        return $block;
    }

    /** 14. Closed-enum Navigation Link. @param array<string, string|int> $params */
    public static function navigationLink(string $target, string $label, array $params = [], ?string $anchor = null, ?string $icon = null): array
    {
        if (! in_array($target, self::NAVIGATION_TARGETS, true)) {
            throw new InvalidArgumentException('ui_invalid_navigation_target');
        }
        self::assertSingleLine($label, 80);
        $block = ['type' => 'navigation_link', 'target' => $target, 'label' => $label];
        if ($anchor !== null) {
            if ($target !== 'package_documentation' || preg_match(self::ANCHOR_PATTERN, $anchor) !== 1) {
                throw new InvalidArgumentException('ui_invalid_anchor');
            }
            $block['anchor'] = $anchor;
        }
        if ($icon !== null) {
            self::assertIcon($icon);
            $block['icon'] = $icon;
        }
        if ($params !== []) {
            if (count($params) > 5 || array_is_list($params)) {
                throw new InvalidArgumentException('ui_invalid_navigation_params');
            }
            foreach ($params as $key => $value) {
                if (! is_string($key) || preg_match(self::FIELD_NAME_PATTERN, $key) !== 1) {
                    throw new InvalidArgumentException('ui_invalid_navigation_params');
                }
                if (! is_int($value) && (! is_string($value) || preg_match(self::HANDLE_PATTERN, $value) !== 1)) {
                    throw new InvalidArgumentException('ui_invalid_navigation_params');
                }
            }
            $block['params'] = $params;
        }

        return $block;
    }

    /** 15a. Text primitive (closed keys: type, content, tone?, size?, weight?). */
    public static function text(string $content, ?string $tone = null, ?string $size = null, ?string $weight = null): array
    {
        self::assertMultiLine($content, 2000);
        $block = ['type' => 'text', 'content' => $content];
        if ($tone !== null) {
            if (! in_array($tone, self::TONES, true)) {
                throw new InvalidArgumentException('ui_invalid_text_tone');
            }
            $block['tone'] = $tone;
        }
        if ($size !== null) {
            if (! in_array($size, ['xs', 'sm', 'base', 'lg'], true)) {
                throw new InvalidArgumentException('ui_invalid_text_size');
            }
            $block['size'] = $size;
        }
        if ($weight !== null) {
            if (! in_array($weight, ['normal', 'medium', 'semibold'], true)) {
                throw new InvalidArgumentException('ui_invalid_text_weight');
            }
            $block['weight'] = $weight;
        }

        return $block;
    }

    /** 15b. Divider primitive (closed keys: type, label?). */
    public static function divider(?string $label = null): array
    {
        $block = ['type' => 'divider'];
        if ($label !== null) {
            self::assertSingleLine($label, 60);
            $block['label'] = $label;
        }

        return $block;
    }

    /** 15c. Empty state primitive (closed keys: type, title, body?, icon?, action?). @param array<string, mixed>|null $action */
    public static function emptyState(string $title, ?string $body = null, ?array $action = null, ?string $icon = null): array
    {
        self::assertSingleLine($title, 120);
        $block = ['type' => 'empty_state', 'title' => $title];
        if ($body !== null) {
            self::assertMultiLine($body, 500);
            $block['body'] = $body;
        }
        if ($icon !== null) {
            self::assertIcon($icon);
            $block['icon'] = $icon;
        }
        if ($action !== null) {
            $block['action'] = $action;
        }

        return $block;
    }

    /** Validate a full Tier 1 block list against depth, node count, byte size, inline badges, and primitive allowlist. */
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
                if (isset($tab['badge'])) {
                    self::validateInlineBadge($tab['badge']);
                }
                foreach ($tab['children'] ?? [] as $child) {
                    self::validateNode($child, $depth + 1, $nodes);
                }
            }
        }
        if (isset($node['action']) && is_array($node['action'])) {
            self::validateNode($node['action'], $depth + 1, $nodes);
        }
        if (isset($node['modal_form']) && is_array($node['modal_form'])) {
            self::validateNode($node['modal_form'], $depth + 1, $nodes);
        }
        if (isset($node['badge'])) {
            self::validateInlineBadge($node['badge']);
        }
    }

    /** @param array<string, mixed> $badge @return array<string, mixed> */
    private static function normalizeInlineBadge(array $badge): array
    {
        if (($badge['type'] ?? null) === 'badge') {
            unset($badge['type']);
        }
        self::validateInlineBadge($badge);

        return $badge;
    }

    private static function validateInlineBadge(mixed $badge): void
    {
        if (! is_array($badge) || array_diff(array_keys($badge), ['label', 'tone', 'icon']) !== []) {
            throw new InvalidArgumentException('ui_invalid_inline_badge');
        }
        self::assertSingleLine((string) ($badge['label'] ?? ''), 60);
        if (! is_string($badge['tone'] ?? null) || ! in_array($badge['tone'], self::TONES, true)) {
            throw new InvalidArgumentException('ui_invalid_badge_tone');
        }
        if (array_key_exists('icon', $badge)) {
            self::assertIcon((string) $badge['icon']);
        }
    }

    private static function assertIcon(string $icon): void
    {
        if (! in_array($icon, self::ALLOWED_ICONS, true)) {
            throw new InvalidArgumentException('ui_invalid_icon');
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

    private static function assertIdentifier(string $id): void
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('ui_invalid_identifier');
        }
    }
}
