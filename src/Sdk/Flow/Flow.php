<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Flow;

use Closure;
use InvalidArgumentException;
use UniScript\PosSdk\Events\Event;
use UniScript\PosSdk\Host;
use UniScript\PosSdk\Package;

/**
 * Turns flows.json into package handlers.
 *
 * Handlers written in PHP always win, so a developer can replace any single part of a visual package.
 */
final class Flow
{
    public const int VERSION = 1;

    private const array CHANGES = ['order.refill', 'order.amend_status', 'order.amend_shipping', 'order.document_attach'];

    /** @param array<string, callable> $functions Named PHP steps and values that the visual editor can use. */
    public static function package(string $root, array $functions = []): Package
    {
        return self::extend(Package::define(), $root, $functions);
    }

    /** @param array<string, callable> $functions */
    public static function extend(Package $package, string $root, array $functions = []): Package
    {
        $contents = @file_get_contents($root.'/flows.json');

        return self::define($package, $contents === false ? null : json_decode($contents, true, 64), $functions);
    }

    /**
     * @param  array<string, callable>  $functions
     * @param  ?Closure(string): void  $onRequest  Called with the step id before each request, so a test run can name it.
     */
    public static function define(Package $package, mixed $definition, array $functions = [], ?Closure $onRequest = null): Package
    {
        if (! is_array($definition) || ($definition['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('flow_definition_invalid');
        }
        $functions = array_map(static fn (callable $function): Closure => Closure::fromCallable($function), $functions);
        $run = static fn (Closure $handler): Closure => static fn (Event $event, Host $host): mixed => $handler(new FlowRunner($definition, $functions, $event, $host, $onRequest));
        $add = static function (string $event, Closure $handler) use ($package, $run): void {
            if (! $package->handles($event)) {
                $package->on($event, $run($handler));
            }
        };
        $flows = $definition['flows'] ?? [];

        if (isset($definition['connection']['test'])) {
            $add('connection.test', static fn (FlowRunner $flow): mixed => $flow->testConnection());
            $add('connection.health_check', static fn (FlowRunner $flow): mixed => $flow->testConnection());
        }
        if (isset($flows['order.submit'])) {
            $add('order.validate', static fn (FlowRunner $flow): mixed => $flow->validate());
            $add('order.submit', static fn (FlowRunner $flow): mixed => $flow->submit());
            $add('order.reship', static fn (FlowRunner $flow): mixed => $flow->submit());
        }
        if (isset($flows['order.cancel'])) {
            $add('order.cancel', static fn (FlowRunner $flow): mixed => $flow->cancel());
        }
        if (isset($flows['order.reconcile'])) {
            $add('order.reconcile', static fn (FlowRunner $flow): mixed => $flow->reconcile());
        }
        foreach (self::CHANGES as $event) {
            if (isset($flows[$event])) {
                $add($event, static fn (FlowRunner $flow): mixed => $flow->change());
            }
        }
        if (($definition['webhooks'] ?? []) !== []) {
            $add('webhook.received', static fn (FlowRunner $flow): mixed => $flow->webhook());
        }
        foreach (array_keys($definition['searches'] ?? []) as $kind) {
            foreach ($kind === 'product' ? ['catalog.search', 'catalog.sync'] : ['entity.search', 'entity.list'] as $event) {
                $add($event, static fn (FlowRunner $flow): mixed => $flow->search());
            }
        }
        if (($definition['shipping_options'] ?? []) !== []) {
            $add('reference.sync', static fn (FlowRunner $flow): mixed => $flow->shippingOptions());
        }
        if (($definition['product_match'] ?? []) !== []) {
            $add('catalog.preview', static fn (FlowRunner $flow): mixed => $flow->matchProducts());
        }
        foreach (array_keys($definition['cards'] ?? []) as $slot) {
            if (! $package->handles('ui.render', $slot)) {
                $package->onUiRender($run(static fn (FlowRunner $flow): mixed => $flow->card($slot)), $slot);
            }
        }
        foreach (array_keys($flows) as $key) {
            [$type, $name] = [...explode(':', $key, 2), ''];
            if ($type === 'action' && ! $package->handles('action.invoke', $name)) {
                $package->onAction($run(static fn (FlowRunner $flow): mixed => $flow->action($name)), $name);
            }
            if ($type === 'schedule' && ! $package->handles('schedule.tick', $name)) {
                $package->onSchedule($run(static fn (FlowRunner $flow): mixed => $flow->schedule($name)), $name);
            }
        }

        return $package;
    }
}
