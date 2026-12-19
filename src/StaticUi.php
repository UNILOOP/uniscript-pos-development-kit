<?php

declare(strict_types=1);

namespace UniScript\Integration;

use InvalidArgumentException;

final class StaticUi
{
    public const array TIER2_ALLOWED_SLOTS = [
        'connection.setup.config',
        'catalog.item.mapping',
        'connection.catalog.browser',
        'connection.reference.mappings',
        'connection.workbench',
    ];

    public const array TIER1_CANONICAL_SLOTS = [
        'connection.setup.banner',
        'connection.setup.config',
        'connection.sender_override',
        'connection.health.panel',
        'connection.sync.jobs',
        'connection.workbench',
        'location.pos.strip',
        'connection.webhooks.setup',
        'connection.webhooks.subscriptions',
        'connection.webhooks.receipt',
        'catalog.list.badge',
        'connection.catalog.browser',
        'catalog.item.mapping',
        'catalog.pack.mapping',
        'catalog.formula.mapping',
        'catalog.sync.toolbar',
        'connection.reference.mappings',
        'catalog.availability.sync',
        'pricing.quotes.lookup',
        'patients.list.badge',
        'connection.patients.directory',
        'patients.show.pos_mapping',
        'patients.order.link_card',
        'connection.prescribers.directory',
        'prescribers.show.pos_mapping',
        'prescribers.order.link_card',
        'orders.list.badge',
        'orders.detail.banner',
        'orders.detail.fulfillment',
        'orders.detail.actions',
        'orders.detail.medication_line',
        'orders.detail.clinical_context',
        'orders.detail.documents',
        'orders.detail.billing',
        'orders.detail.pre_submit_and_diagnostics',
        'shipping.order.panel',
        'shipping.console.pos_labels',
        'shipping.providers.mapping',
        'reshipments.request.panel',
        'cancellations.order.panel',
        'reroutes.order.precheck',
        'sender.order.fulfillment',
    ];

    public static function inspect(string $root, array $manifest): array
    {
        if (! array_key_exists('ui', $manifest)) {
            return ['sha256' => hash('sha256', ''), 'files' => []];
        }
        $ui = $manifest['ui'];
        if (($manifest['manifest_version'] ?? null) === 3) {
            return self::inspectV3($root, $ui);
        }
        if (($manifest['manifest_version'] ?? null) !== 2 || ! is_array($ui) || array_diff(array_keys($ui), ['profile', 'entrypoint', 'surfaces']) !== [] || ($ui['profile'] ?? null) !== 'static-v1' || ! is_string($ui['entrypoint'] ?? null) || ! str_ends_with($ui['entrypoint'], '.html')) {
            throw new InvalidArgumentException('ui_contract');
        }
        if (array_key_exists('surfaces', $ui)) {
            $surfaces = $ui['surfaces'];
            $allowed = ['connection.setup', 'catalog.item.mapping', 'pharmacy.order.details', 'sender.order.details'];
            if (! is_array($surfaces) || ! array_is_list($surfaces) || count($surfaces) < 1 || count($surfaces) > 4) {
                throw new InvalidArgumentException('ui_surfaces');
            }
            $seen = [];
            foreach ($surfaces as $surface) {
                if (! is_string($surface) || ! in_array($surface, $allowed, true) || in_array($surface, $seen, true)) {
                    throw new InvalidArgumentException('ui_surfaces');
                }
                $seen[] = $surface;
            }
        }

        return self::inspectStaticFiles($root, $ui['entrypoint']);
    }

    private static function inspectV3(string $root, mixed $ui): array
    {
        if (! is_array($ui) || array_diff(array_keys($ui), ['profile', 'slots', 'static_slots', 'entrypoint', 'notices', 'error_guidance']) !== []) {
            throw new InvalidArgumentException('ui_contract');
        }
        $profile = $ui['profile'] ?? null;
        if (! in_array($profile, ['declarative-v2', 'static-v2'], true)) {
            throw new InvalidArgumentException('ui_contract');
        }
        if (array_key_exists('slots', $ui)) {
            self::assertSlotList($ui['slots'], $profile === 'static-v2' && ! array_key_exists('static_slots', $ui) ? self::TIER2_ALLOWED_SLOTS : self::TIER1_CANONICAL_SLOTS, $profile === 'static-v2' && ! array_key_exists('static_slots', $ui) ? 'ui_tier2_slot_forbidden' : 'ui_slots');
        }
        if (array_key_exists('notices', $ui)) {
            ConfigurationSchema::assertNotices(json_decode(json_encode($ui['notices'], JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR));
        }
        if (array_key_exists('error_guidance', $ui)) {
            ConfigurationSchema::assertErrorGuidance(json_decode(json_encode($ui['error_guidance'], JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR));
        }
        if ($profile === 'declarative-v2') {
            if (array_key_exists('entrypoint', $ui) || array_key_exists('static_slots', $ui)) {
                throw new InvalidArgumentException('ui_contract');
            }

            return ['sha256' => hash('sha256', ''), 'files' => []];
        }
        // Tier 2 (static-v2): strictly restricted to the 5 clean zero-PHI Pharmacy slots.
        $staticSlots = $ui['static_slots'] ?? ($ui['slots'] ?? null);
        self::assertSlotList($staticSlots, self::TIER2_ALLOWED_SLOTS, 'ui_tier2_slot_forbidden');
        if (! is_string($ui['entrypoint'] ?? null) || ! str_ends_with($ui['entrypoint'], '.html')) {
            throw new InvalidArgumentException('ui_contract');
        }

        return self::inspectStaticFiles($root, $ui['entrypoint']);
    }

    private static function assertSlotList(mixed $slots, array $allowed, string $errorCode): void
    {
        if (! is_array($slots) || ! array_is_list($slots) || $slots === [] || count($slots) > 50) {
            throw new InvalidArgumentException($errorCode);
        }
        $seen = [];
        foreach ($slots as $slot) {
            if (! is_string($slot) || ! in_array($slot, $allowed, true) || in_array($slot, $seen, true)) {
                throw new InvalidArgumentException($errorCode);
            }
            $seen[] = $slot;
        }
    }

    private static function inspectStaticFiles(string $root, string $entrypoint): array
    {
        self::assertPath($entrypoint);
        $base = realpath($root.'/ui');
        if ($base === false || is_link($root.'/ui') || ! is_file($root.'/'.$entrypoint)) {
            throw new InvalidArgumentException('ui_entrypoint');
        }
        $files = [];
        $bytes = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($base) + 1);
            self::assertPath('ui/'.$relative);
            if (! $file->isFile() || $file->isLink() || ($bytes += $file->getSize()) > 2097152 || count($files) >= 100) {
                throw new InvalidArgumentException('ui_bounds');
            }
            $files[$relative] = hash_file('sha256', $file->getPathname());
        }
        if ($files === []) {
            throw new InvalidArgumentException('ui_empty');
        }
        ksort($files, SORT_STRING);

        return ['sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), 'files' => $files];
    }

    public static function isPath(string $path): bool
    {
        static $contract;
        $contract ??= HostContract::read()['ui'];

        return strlen($path) <= $contract['asset_path_max_bytes'] && preg_match('~\A'.$contract['asset_path_pattern'].'\z~D', $path) === 1;
    }

    public static function assertPath(string $path): void
    {
        if (! self::isPath($path)) {
            throw new InvalidArgumentException('ui_path');
        }
    }
}
