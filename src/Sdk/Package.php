<?php

declare(strict_types=1);

namespace UniScript\PosSdk;

use Closure;
use InvalidArgumentException;
use UniScript\Integration\Invocation;
use UniScript\Integration\PayloadLimits;
use UniScript\Integration\Result;
use UniScript\Integration\Runtime;
use UniScript\Integration\Services;
use UniScript\PosSdk\Events\ActionEvent;
use UniScript\PosSdk\Events\CatalogSyncEvent;
use UniScript\PosSdk\Events\ConnectionTestEvent;
use UniScript\PosSdk\Events\EntitySearchEvent;
use UniScript\PosSdk\Events\Event;
use UniScript\PosSdk\Events\OrderEvent;
use UniScript\PosSdk\Events\ScheduleEvent;
use UniScript\PosSdk\Events\UiRenderEvent;
use UniScript\PosSdk\Events\WebhookEvent;
use UniScript\PosSdk\Outcomes\Outcome;
use UniScript\PosSdk\Outcomes\UiBlocks;
use UniScript\PosSdk\Support\UiBuilder;

/** Fluent PHP 8.4 POS SDK v2 package builder and Protocol v2 dispatcher. */
final class Package
{
    /** @var array<string, Closure> */
    private array $handlers = [];

    /** @var array<string, Closure> */
    private array $uiSlotHandlers = [];

    /** @var array<string, Closure> */
    private array $actionHandlers = [];

    /** @var array<string, Closure> */
    private array $scheduleHandlers = [];

    private function __construct() {}

    public static function define(): self
    {
        return new self;
    }

    public function on(string $event, callable $handler): self
    {
        $this->handlers[$event] = $handler instanceof Closure ? $handler : Closure::fromCallable($handler);

        return $this;
    }

    public function onDescribe(callable $handler): self
    {
        return $this->on('package.describe', $handler);
    }

    public function onConnectionValidate(callable $handler): self
    {
        return $this->on('connection.validate', $handler);
    }

    public function onConnectionTest(callable $handler): self
    {
        return $this->on('connection.test', $handler);
    }

    public function onHealthCheck(callable $handler): self
    {
        return $this->on('connection.health_check', $handler);
    }

    public function onOrderValidate(callable $handler): self
    {
        return $this->on('order.validate', $handler);
    }

    public function onOrderSubmit(callable $handler): self
    {
        return $this->on('order.submit', $handler);
    }

    public function onOrderReship(callable $handler): self
    {
        return $this->on('order.reship', $handler);
    }

    public function onOrderCancel(callable $handler): self
    {
        return $this->on('order.cancel', $handler);
    }

    public function onOrderRefill(callable $handler): self
    {
        return $this->on('order.refill', $handler);
    }

    public function onOrderTransfer(callable $handler): self
    {
        return $this->on('order.transfer', $handler);
    }

    public function onOrderAmendStatus(callable $handler): self
    {
        return $this->on('order.amend_status', $handler);
    }

    public function onOrderAmendShipping(callable $handler): self
    {
        return $this->on('order.amend_shipping', $handler);
    }

    public function onOrderDocumentAttach(callable $handler): self
    {
        return $this->on('order.document_attach', $handler);
    }

    public function onOrderHoldChanged(callable $handler): self
    {
        return $this->on('order.hold_changed', $handler);
    }

    public function onOrderReconcile(callable $handler): self
    {
        return $this->on('order.reconcile', $handler);
    }

    public function onWebhook(callable $handler): self
    {
        return $this->on('webhook.received', $handler);
    }

    public function onWebhookAuthenticate(callable $handler): self
    {
        return $this->on('webhook.authenticate', $handler);
    }

    public function onCatalogSync(callable $handler): self
    {
        return $this->on('catalog.sync', $handler);
    }

    public function onCatalogSearch(callable $handler): self
    {
        return $this->on('catalog.search', $handler);
    }

    public function onCatalogPreview(callable $handler): self
    {
        return $this->on('catalog.preview', $handler);
    }

    public function onEntitySearch(callable $handler): self
    {
        return $this->on('entity.search', $handler);
    }

    public function onEntityList(callable $handler): self
    {
        return $this->on('entity.list', $handler);
    }

    public function onEntityCreate(callable $handler): self
    {
        return $this->on('entity.create', $handler);
    }

    public function onEntitySync(callable $handler): self
    {
        return $this->on('entity.sync', $handler);
    }

    public function onReferenceSync(callable $handler): self
    {
        return $this->on('reference.sync', $handler);
    }

    public function onPricingQuote(callable $handler): self
    {
        return $this->on('pricing.quote', $handler);
    }

    public function onSchedule(callable $handler, ?string $scheduleKey = null): self
    {
        $closure = $handler instanceof Closure ? $handler : Closure::fromCallable($handler);
        if ($scheduleKey !== null) {
            $this->scheduleHandlers[$scheduleKey] = $closure;

            return $this;
        }

        return $this->on('schedule.tick', $closure);
    }

    public function onDomainEvent(callable $handler): self
    {
        return $this->on('domain.event', $handler);
    }

    public function onUiRender(callable $handler, ?string $slot = null): self
    {
        $closure = $handler instanceof Closure ? $handler : Closure::fromCallable($handler);
        if ($slot !== null) {
            $this->uiSlotHandlers[$slot] = $closure;

            return $this;
        }

        return $this->on('ui.render', $closure);
    }

    public function onAction(callable $handler, ?string $actionKey = null): self
    {
        $closure = $handler instanceof Closure ? $handler : Closure::fromCallable($handler);
        if ($actionKey !== null) {
            $this->actionHandlers[$actionKey] = $closure;

            return $this;
        }

        return $this->on('action.invoke', $closure);
    }

    /** @return list<string> */
    public function registeredEvents(): array
    {
        $events = array_keys($this->handlers);
        if ($this->uiSlotHandlers !== []) {
            $events[] = 'ui.render';
        }
        if ($this->actionHandlers !== []) {
            $events[] = 'action.invoke';
        }
        if ($this->scheduleHandlers !== []) {
            $events[] = 'schedule.tick';
        }

        return array_values(array_unique($events));
    }

    public function hasHandler(string $event): bool
    {
        return in_array($event, $this->registeredEvents(), true);
    }

    /** Whether PHP code already handles an event, or one slot, action or schedule of it. */
    public function handles(string $event, ?string $key = null): bool
    {
        $keyed = match ($event) {
            'ui.render' => $this->uiSlotHandlers,
            'action.invoke' => $this->actionHandlers,
            'schedule.tick' => $this->scheduleHandlers,
            default => [],
        };

        return isset($this->handlers[$event]) || ($key !== null && isset($keyed[$key]));
    }

    /**
     * Compile this package into a runtime handler map compatible with UniScript\Integration\Runtime.
     *
     * @return array<string, Closure(Invocation, Services): Result>
     */
    public function toRuntimeMap(?array $manifest = null, ?string $packageRoot = null): array
    {
        $map = [];
        $events = array_values(array_unique(['package.describe', 'connection.validate', ...$this->registeredEvents()]));
        foreach ($events as $event) {
            $map[$event] = fn (Invocation $invocation, Services $services): Result => $this->handle($invocation, $services, $manifest, $packageRoot);
        }

        return $map;
    }

    public function handle(Invocation $invocation, Services $services, ?array $manifest = null, ?string $packageRoot = null, bool $emitOverWire = false): Result
    {
        $eventName = $invocation->event();
        $host = new Host($invocation, $services, $emitOverWire);
        $event = self::buildEvent($invocation);

        if ($eventName === 'ui.render') {
            return $this->handleUiRender($event, $host);
        }
        if ($eventName === 'action.invoke') {
            return $this->handleAction($event, $host);
        }
        if ($eventName === 'schedule.tick') {
            return $this->handleSchedule($event, $host);
        }
        $handler = $this->handlers[$eventName] ?? null;
        if ($handler === null) {
            if ($eventName === 'package.describe' && $manifest !== null) {
                return Runtime::defaultDescribe($manifest);
            }
            if ($eventName === 'connection.validate' && $manifest !== null && $packageRoot !== null) {
                return Runtime::defaultConnectionValidate($manifest, $invocation, $packageRoot);
            }

            return Result::v2('unsupported_operation', 'event.unsupported');
        }

        return $this->finalizeResult($eventName, $handler($event, $host), $host);
    }

    private function handleUiRender(Event $event, Host $host): Result
    {
        if (! $event instanceof UiRenderEvent) {
            return Result::v2('permanent_failure', 'ui.invalid_event');
        }
        $requestedSlots = $event->slots();
        if ($requestedSlots !== [] && $this->uiSlotHandlers !== []) {
            $rendered = [];
            foreach ($requestedSlots as $slot) {
                $handler = $this->uiSlotHandlers[$slot] ?? ($this->handlers['ui.render'] ?? null);
                if ($handler === null) {
                    continue;
                }
                $slotOut = $handler($event, $host, $slot);
                $slotPayload = self::extractSlotPayload($slotOut, $slot);
                if ($slot === 'sender.order.fulfillment') {
                    UiBuilder::validateSenderFulfillment($slotPayload);
                } else {
                    UiBuilder::validateTree($slotPayload);
                }
                $rendered[$slot] = $slotPayload;
            }
            if ($rendered !== []) {
                $singleMode = count($requestedSlots) === 1 && $event->slot() !== null && ! array_key_exists('slots', $event->invocation()->envelope) && ! array_key_exists('slots', $event->input());
                if ($singleMode) {
                    $onlySlot = $requestedSlots[0];
                    $outcome = $onlySlot === 'sender.order.fulfillment'
                        ? UiBlocks::structured($rendered[$onlySlot])
                        : new UiBlocks(blocks: $rendered[$onlySlot]);
                } else {
                    $outcome = UiBlocks::forSlots($rendered);
                }

                return $this->finalizeResult('ui.render', $outcome, $host);
            }
        }
        $handler = $this->handlers['ui.render'] ?? null;
        if ($handler === null) {
            return Result::v2('unsupported_operation', 'event.unsupported');
        }
        $returned = $handler($event, $host);
        if ($returned instanceof UiBuilder) {
            $returned = new UiBlocks(blocks: $returned->blocks());
        } elseif ($returned instanceof UiBlocks) {
            if ($returned->slots !== []) {
                foreach ($returned->slots as $slotName => $slotPayload) {
                    if ($slotName === 'sender.order.fulfillment') {
                        UiBuilder::validateSenderFulfillment($slotPayload);
                    } else {
                        UiBuilder::validateTree($slotPayload);
                    }
                }
            } elseif ($returned->structuredPayload !== null) {
                UiBuilder::validateSenderFulfillment($returned->structuredPayload);
            } else {
                UiBuilder::validateTree($returned->blocks);
            }
        }

        return $this->finalizeResult('ui.render', $returned, $host);
    }

    private function handleAction(Event $event, Host $host): Result
    {
        if (! $event instanceof ActionEvent) {
            return Result::v2('permanent_failure', 'action.invalid_event');
        }
        $actionKey = $event->actionKey();
        $handler = ($actionKey !== '' ? ($this->actionHandlers[$actionKey] ?? null) : null) ?? ($this->handlers['action.invoke'] ?? null);
        if ($handler === null) {
            return Result::v2('unsupported_operation', 'action.unsupported');
        }

        return $this->finalizeResult('action.invoke', $handler($event, $host), $host);
    }

    private function handleSchedule(Event $event, Host $host): Result
    {
        if (! $event instanceof ScheduleEvent) {
            return Result::v2('permanent_failure', 'schedule.invalid_event');
        }
        $scheduleKey = $event->scheduleKey();
        $handler = ($scheduleKey !== '' ? ($this->scheduleHandlers[$scheduleKey] ?? null) : null) ?? ($this->handlers['schedule.tick'] ?? null);
        if ($handler === null) {
            return Result::v2('unsupported_operation', 'schedule.unsupported');
        }

        return $this->finalizeResult('schedule.tick', $handler($event, $host), $host);
    }

    private function finalizeResult(string $eventName, mixed $returned, Host $host): Result
    {
        $emitted = $host->emittedOutcomes();
        $maxBytes = PayloadLimits::responseForPackage($host->packageId());
        if ($returned instanceof Result) {
            $mergedOutcomes = [
                ...array_map(static fn (Outcome $o): array => $o->toArray(), $emitted),
                ...$returned->outcomes,
            ];

            return Result::v2(
                kind: $returned->kind,
                reasonCode: $returned->reasonCode,
                data: $returned->data,
                fieldErrors: $returned->fieldErrors,
                recovery: $returned->recovery,
                outcomes: $mergedOutcomes,
                maxBytes: $maxBytes,
            );
        }
        $allOutcomes = $emitted;
        $rawData = null;
        if ($returned instanceof Outcome) {
            if (! in_array($returned, $allOutcomes, true)) {
                $allOutcomes[] = $returned;
            }
        } elseif ($returned instanceof UiBuilder) {
            $allOutcomes[] = new UiBlocks(blocks: $returned->blocks());
        } elseif (is_array($returned)) {
            if (array_is_list($returned) && $returned !== [] && array_all($returned, static fn (mixed $item): bool => $item instanceof Outcome)) {
                foreach ($returned as $item) {
                    if (! in_array($item, $allOutcomes, true)) {
                        $allOutcomes[] = $item;
                    }
                }
            } else {
                $rawData = $returned;
            }
        } elseif ($returned !== null) {
            return Result::v2('permanent_failure', 'handler.invalid_result');
        }

        $serializedOutcomes = array_map(static fn (Outcome $o): array => $o->toArray(), $allOutcomes);
        if ($allOutcomes === []) {
            return Result::v2('success', $eventName.'.succeeded', $rawData ?? [], maxBytes: $maxBytes);
        }

        $primary = self::selectPrimaryOutcome($allOutcomes);
        $data = $rawData ?? $primary->payload();

        return Result::v2(
            kind: $primary->resultKind(),
            reasonCode: $primary->reasonCode(),
            data: $data,
            fieldErrors: $primary->fieldErrors(),
            recovery: $primary->recovery(),
            outcomes: $serializedOutcomes,
            maxBytes: $maxBytes,
        );
    }

    /** @param list<Outcome> $outcomes */
    private static function selectPrimaryOutcome(array $outcomes): Outcome
    {
        $priority = [
            'unknown_remote_outcome' => 6,
            'permanent_failure' => 5,
            'temporary_failure' => 4,
            'validation_rejection' => 3,
            'remote_acceptance' => 2,
            'unsupported_operation' => 1,
            'success' => 0,
        ];
        $best = $outcomes[count($outcomes) - 1];
        $bestScore = $priority[$best->resultKind()] ?? 0;
        foreach ($outcomes as $outcome) {
            $score = $priority[$outcome->resultKind()] ?? 0;
            if ($score > $bestScore) {
                $best = $outcome;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @return array<int|string, mixed> */
    private static function extractSlotPayload(mixed $value, string $slot): array
    {
        if ($slot === 'sender.order.fulfillment') {
            if ($value instanceof UiBlocks) {
                if (isset($value->slots[$slot]) && is_array($value->slots[$slot])) {
                    return $value->slots[$slot];
                }
                if ($value->structuredPayload !== null) {
                    return $value->structuredPayload;
                }
            }
            if (is_array($value) && ($value === [] || ! array_is_list($value))) {
                return $value;
            }

            throw new InvalidArgumentException('ui_sender_fulfillment_structured_object_required');
        }
        if ($value instanceof UiBuilder) {
            return $value->blocks();
        }
        if ($value instanceof UiBlocks) {
            if (isset($value->slots[$slot])) {
                return $value->slots[$slot];
            }

            return $value->blocks;
        }
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }

        throw new InvalidArgumentException('ui_handler_invalid_blocks');
    }

    public static function buildEvent(Invocation $invocation): Event
    {
        $name = $invocation->event();

        return match (true) {
            in_array($name, ['connection.test', 'connection.health_check'], true) => new ConnectionTestEvent($invocation),
            str_starts_with($name, 'order.') => new OrderEvent($invocation),
            str_starts_with($name, 'webhook.') => new WebhookEvent($invocation),
            str_starts_with($name, 'catalog.') => new CatalogSyncEvent($invocation),
            str_starts_with($name, 'entity.') => new EntitySearchEvent($invocation),
            $name === 'ui.render' => new UiRenderEvent($invocation),
            $name === 'action.invoke' => new ActionEvent($invocation),
            $name === 'schedule.tick' => new ScheduleEvent($invocation),
            default => new Event($invocation),
        };
    }
}
