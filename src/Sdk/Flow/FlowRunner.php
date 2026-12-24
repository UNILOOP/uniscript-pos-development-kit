<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Flow;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use UniScript\Integration\Result;
use UniScript\PosSdk\Client\HttpResponse;
use UniScript\PosSdk\Client\TokenHandle;
use UniScript\PosSdk\Events\ActionEvent;
use UniScript\PosSdk\Events\CatalogSyncEvent;
use UniScript\PosSdk\Events\EntitySearchEvent;
use UniScript\PosSdk\Events\Event;
use UniScript\PosSdk\Events\OrderEvent;
use UniScript\PosSdk\Events\WebhookEvent;
use UniScript\PosSdk\Host;
use UniScript\PosSdk\Outcomes\ActionResult;
use UniScript\PosSdk\Outcomes\CatalogPageSynced;
use UniScript\PosSdk\Outcomes\ConnectionUnhealthy;
use UniScript\PosSdk\Outcomes\ConnectionVerified;
use UniScript\PosSdk\Outcomes\EntityCandidates;
use UniScript\PosSdk\Outcomes\OrderAccepted;
use UniScript\PosSdk\Outcomes\OrderCancellationAccepted;
use UniScript\PosSdk\Outcomes\OrderCancellationDenied;
use UniScript\PosSdk\Outcomes\OrderCancelledByPos;
use UniScript\PosSdk\Outcomes\OrderHoldReported;
use UniScript\PosSdk\Outcomes\OrderOutcomeUnknown;
use UniScript\PosSdk\Outcomes\OrderRejected;
use UniScript\PosSdk\Outcomes\OrderRejectedByPos;
use UniScript\PosSdk\Outcomes\OrderShipmentUpdated;
use UniScript\PosSdk\Outcomes\OrderStatusUpdated;
use UniScript\PosSdk\Outcomes\Outcome;
use UniScript\PosSdk\Outcomes\ReferenceSynced;
use UniScript\PosSdk\Support\SafeErrorBuilder;
use UniScript\PosSdk\Support\UiBuilder;
use UniScript\PosSdk\Support\XmlHelper;

/** Runs the visual flows of one package for one event. Holds no state between events. */
final class FlowRunner
{
    private const int ORDERS_PER_POLL = 10;

    private const array CONTROLLED_SCHEDULES = ['2', '3', '4', '5', 'II', 'III', 'IV', 'V', 'CII', 'CIII', 'CIV', 'CV'];

    /** @var array<string, array<string, mixed>|null> */
    private array $references = [];

    private ?TokenHandle $token = null;

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, Closure>  $functions
     */
    public function __construct(private readonly array $definition, private readonly array $functions, private readonly Event $event, private readonly Host $host, private readonly ?Closure $onRequest = null) {}

    public function submit(): Outcome|Result
    {
        $flow = $this->flow($this->event->name() === 'order.reship' ? 'order.reship' : 'order.submit');
        $data = $this->data();
        $accepted = null;
        $documents = [];
        $incomplete = [];
        try {
            $this->assertOrderAllowed($data);
            foreach ($flow['steps'] ?? [] as $step) {
                try {
                    $response = $this->step($step, $data, $documents);
                } catch (FlowStop $stop) {
                    if ($accepted === null) {
                        throw $stop;
                    }
                    // The pharmacy system already has the order, so a later problem must never look like a refusal.
                    $incomplete[] = (string) $step['id'];

                    continue;
                }
                if ($response !== null && ($step['effect'] ?? null) === 'submit') {
                    $accepted = $this->accepted($flow, $data, $response, $documents);
                }
            }
        } catch (FlowStop $stop) {
            return $stop->kind === FlowStop::REJECTED
                ? new OrderRejected($stop->reasonCode, $stop->fieldErrors)
                : new OrderOutcomeUnknown($stop->reasonCode, $stop->attemptId);
        }
        if ($accepted === null) {
            return new OrderRejected('flow.order_not_sent');
        }

        return $incomplete === [] ? $accepted : new OrderAccepted(
            $accepted->externalOrderReference, $accepted->attemptId, $accepted->prescriptionReferences, $accepted->transmittedDocuments, ['incomplete_steps' => $incomplete],
        );
    }

    public function validate(): Result
    {
        $data = $this->data();
        $errors = [];
        $reason = null;
        try {
            $this->assertOrderAllowed($data);
            foreach ($this->flow('order.submit')['steps'] ?? [] as $step) {
                if (($step['type'] ?? 'request') === 'check') {
                    if (! $this->dependsOnResponses($step)) {
                        try {
                            $this->step($step, $data);
                        } catch (FlowStop $stop) {
                            // Show every problem at once instead of one per attempt.
                            $reason ??= $stop->reasonCode;
                            $errors = [...$errors, ...$stop->fieldErrors];
                        }
                    }

                    continue;
                }
                if (($step['type'] ?? 'request') !== 'request' || ($this->dependsOnResponses($step['when'] ?? []) === false && is_array($step['when'] ?? null) && ! $data->matches($step['when']))) {
                    continue;
                }
                $scope = $data->with([]);
                foreach (['headers', 'query', 'body'] as $part) {
                    if (! is_string($step['each'] ?? null)) {
                        $scope->build($step[$part] ?? []);
                    }
                }
                // Information from an earlier response does not exist yet when an order is only being checked.
                $errors = [...$errors, ...array_filter($scope->missing(), static fn (array $error): bool => ! preg_match('/\A(?:steps|saved|response)\./', $error['path']))];
            }
        } catch (FlowStop $stop) {
            return Result::v2('validation_rejection', $stop->reasonCode, [], $stop->fieldErrors);
        }

        return $errors === []
            ? Result::v2('success', 'order.valid', ['valid' => true])
            : Result::v2('validation_rejection', $reason ?? 'flow.missing_information', [], array_values(array_unique($errors, SORT_REGULAR)));
    }

    public function cancel(): Outcome
    {
        $reference = $this->event instanceof OrderEvent ? $this->event->externalReference() : null;
        if ($reference === null) {
            return new OrderCancellationDenied('order.reference_missing');
        }
        try {
            $response = $this->steps($this->flow('order.cancel'), $this->data());
        } catch (FlowStop $stop) {
            return $stop->kind === FlowStop::REJECTED ? new OrderCancellationDenied($stop->reasonCode, $reference, $stop->attemptId) : new OrderOutcomeUnknown($stop->reasonCode, $stop->attemptId);
        }

        return $response?->attemptId() === null
            ? new OrderOutcomeUnknown('order.cancellation_unconfirmed')
            : new OrderCancellationAccepted($reference, $response->attemptId());
    }

    /** @return Outcome|list<Outcome>|Result */
    public function reconcile(): Outcome|array|Result
    {
        $reference = $this->event instanceof OrderEvent ? $this->event->externalReference() : null;
        if ($reference === null) {
            return new OrderOutcomeUnknown('order.reference_missing', action: 'operator_review');
        }
        $data = $this->data();
        $flow = $this->flow('order.reconcile');
        try {
            $response = $this->steps($flow, $data);
        } catch (FlowStop $stop) {
            return new OrderOutcomeUnknown($stop->reasonCode, $stop->attemptId);
        }
        $outcomes = $this->updates($flow['updates'] ?? [], $data, $reference, null, $response?->attemptId());

        if ($outcomes !== []) {
            return $outcomes;
        }

        // They answered, but with a status nobody matched. That is no news, not a problem with the order.
        return $response?->attemptId() === null
            ? new OrderOutcomeUnknown('order.reconciliation_unconfirmed')
            : Result::v2('success', 'order.reconcile.unchanged', ['external_order_reference' => $reference, 'attempt_id' => $response->attemptId()]);
    }

    /** Refills, amendments and other changes to an existing order. */
    public function change(): Outcome|Result
    {
        $event = $this->event->name();
        $data = $this->data();
        $documents = [];
        try {
            $response = $this->steps($this->flow($event), $data, $documents);
        } catch (FlowStop $stop) {
            return $stop->kind === FlowStop::REJECTED
                ? Result::v2('validation_rejection', $stop->reasonCode, [], $stop->fieldErrors)
                : Result::v2('unknown_remote_outcome', $stop->reasonCode, [], [], ['action' => 'reconcile', 'resubmit_allowed' => false]);
        }
        if ($event === 'order.refill' && $response !== null) {
            return $this->accepted($this->flow($event), $data, $response, $documents);
        }

        return Result::v2('success', $event.'.succeeded', array_filter([
            'external_order_reference' => $this->event instanceof OrderEvent ? $this->event->externalReference() : null,
            'attempt_id' => $response?->attemptId(),
            'transmitted_documents' => $documents,
        ]));
    }

    public function testConnection(): Outcome
    {
        $test = $this->definition['connection']['test'] ?? null;
        if (! is_array($test)) {
            return new ConnectionUnhealthy('connection.test_missing', 'This package has no connection test yet.', false);
        }
        try {
            $response = $this->request(['id' => 'connection_test', 'effect' => 'read', ...$test], $this->data());
        } catch (FlowStop $stop) {
            return match (true) {
                in_array($stop->status, [401, 403], true) => new ConnectionUnhealthy('vendor.authentication_failed', 'The sign-in details were refused. Check them and try again.', false),
                $stop->status === null || $stop->status >= 500 => new ConnectionUnhealthy('vendor.unavailable', 'The pharmacy system did not answer.'),
                default => new ConnectionUnhealthy('vendor.verification_failed', 'The pharmacy system answered, but not in the way we expected.', false),
            };
        }

        $permissions = [['id' => 'account.verify', 'status' => 'verified']];
        foreach ($this->definition['connection']['also_check'] ?? [] as $check) {
            try {
                $this->request([...$check, 'effect' => 'read'], $this->data());
                $status = 'pass';
            } catch (FlowStop $stop) {
                $status = $stop->status === null || $stop->status >= 500 ? 'unknown' : 'fail';
            }
            $permissions[] = ['id' => (string) $check['id'], 'status' => $status];
        }

        return new ConnectionVerified('Connection works.', $permissions, array_filter([$response->attemptId()]));
    }

    /** @return Result|list<Outcome> */
    public function webhook(): Result|array
    {
        /** @var WebhookEvent $webhook */
        $webhook = $this->event;
        if (! $webhook->authenticatedReceipt() || $webhook->receiptHandle() === '') {
            return Result::v2('validation_rejection', 'webhook.unauthenticated_receipt');
        }
        $definitions = $this->definition['webhooks'] ?? [];
        $definition = $definitions[$webhook->endpointKey() ?? ''] ?? $definitions['default']
            ?? ($webhook->endpointKey() === null && count($definitions) === 1 ? reset($definitions) : null);
        $body = $this->decode($webhook->decryptedBody() ?? $webhook->rawBody());
        if (! is_array($definition) || ! is_array($body)) {
            return Result::v2('validation_rejection', 'webhook.invalid_payload');
        }
        $all = $this->data(['message' => $body]);
        // Vendors often send one update on its own and several as a list.
        $listed = is_array($all->get((string) ($definition['list'] ?? '')));
        $messages = $listed ? $all->items($definition['list']) : (array_is_list($body) ? $body : [$body]);
        if ($messages === [] || count($messages) > 100) {
            return Result::v2('validation_rejection', 'webhook.invalid_payload');
        }
        $outcomes = [];
        foreach ($messages as $index => $message) {
            $data = $all->with(['message' => $message, 'delivery' => $body]);
            if (is_array($definition['ignore'] ?? null) && ($definition['ignore']['rules'] ?? []) !== [] && $data->matches($definition['ignore'])) {
                continue;
            }
            $reference = Formats::text($data->value($definition['reference'] ?? []));
            if ($reference === '' || strlen($reference) > 100) {
                return Result::v2('validation_rejection', 'webhook.order_reference_missing', [], [['path' => 'events.'.$index, 'reason_code' => 'required']]);
            }
            $outcomes = [...$outcomes, ...$this->updates($definition, $data, $reference, $webhook->receiptHandle(), null)];
        }

        return $outcomes === [] ? Result::v2('success', 'webhook.ignored') : $outcomes;
    }

    /** @return Outcome|list<Outcome>|Result */
    public function action(string $key): Outcome|array|Result
    {
        $flow = $this->flow('action:'.$key);
        $data = $this->data();
        try {
            $response = $this->steps($flow, $data);
        } catch (FlowStop $stop) {
            return new ActionResult('rejected', $stop->reasonCode, $stop->staffMessage ?? $this->message($stop), fieldErrors: $stop->fieldErrors);
        }
        $reference = Formats::text($data->get('order.external_reference'));
        $updates = $reference === '' ? [] : $this->updates($flow['updates'] ?? [], $data, $reference, null, $response?->attemptId());
        $message = $data->fill((string) ($flow['message'] ?? 'Done.'));

        return [...$updates, new ActionResult('succeeded', 'action.succeeded', mb_substr($message, 0, 500), reload: true)];
    }

    public function schedule(string $key): Result|array
    {
        $flow = $this->flow('schedule:'.$key);
        if (($flow['poll'] ?? false) === true) {
            return $this->pollOpenOrders();
        }
        // A calendar rule cannot say "every 25 days", so the last good run is remembered. A failed run is tried again the next time.
        $days = max(0, (int) ($flow['every_days'] ?? 0));
        $remembered = 'flow.task.'.substr(hash('sha256', $key), 0, 16);
        $last = $days === 0 ? 0 : (int) $this->host->storage()->getValue($remembered, 0);
        if ($last > 0 && $this->event->get('cursor') !== 'run_now' && time() - $last < $days * 86400 - 3600) {
            return Result::v2('success', 'schedule.not_due');
        }
        try {
            $this->steps($flow, $this->data());
        } catch (FlowStop $stop) {
            return Result::v2('temporary_failure', $stop->reasonCode);
        }
        if ($days > 0) {
            $this->host->storage()->put($remembered, time());
        }

        return Result::v2('success', 'schedule.succeeded');
    }

    /**
     * Ask about a few open orders at a time. The next run continues where this one stopped.
     *
     * @return list<Outcome>|Result
     */
    private function pollOpenOrders(): array|Result
    {
        $storage = $this->host->storage();
        $page = $this->host->resources()->openOrders($storage->getValue('flow.poll_cursor') ?: null, self::ORDERS_PER_POLL);
        $flow = $this->flow('order.reconcile');
        $outcomes = [];
        foreach ($page['records'] as $record) {
            $reference = Formats::text($record['external_reference'] ?? null);
            if ($reference === '') {
                continue;
            }
            $data = $this->data(['order' => ['order_id' => $record['order_handle'] ?? null, 'external_reference' => $reference, 'status' => $record['status'] ?? null]]);
            try {
                $response = $this->steps($flow, $data);
            } catch (FlowStop) {
                // One order that cannot be read must not stop the others.
                continue;
            }
            $outcomes = [...$outcomes, ...$this->updates($flow['updates'] ?? [], $data, $reference, null, $response?->attemptId())];
        }
        $storage->put('flow.poll_cursor', $page['next_cursor'] ?? '');

        return $outcomes === [] ? Result::v2('success', 'schedule.succeeded') : $outcomes;
    }

    /**
     * Find or list products, patients or prescribers in the pharmacy system.
     *
     * One definition answers both. "search.text" is empty when staff browse or when all products are copied.
     */
    public function search(): Outcome|Result
    {
        /** @var CatalogSyncEvent|EntitySearchEvent $event */
        $event = $this->event;
        $kind = $event instanceof EntitySearchEvent ? $event->entityKind() : 'product';
        $search = $this->definition['searches'][$kind] ?? null;
        if (! is_array($search)) {
            return Result::v2('unsupported_operation', 'entity.search_unsupported');
        }
        $text = $event->query();
        $page = max(1, (int) $event->cursor());
        $data = $this->data(['search' => [
            ...$event->filters(), 'text' => $text, 'limit' => $event->limit(), 'cursor' => $event->cursor(), 'page' => $page, 'offset' => ($page - 1) * $event->limit(),
        ]]);
        try {
            $response = $this->request([...$search['request'], 'id' => 'search_'.$kind, 'effect' => 'read'], $data);
        } catch (FlowStop $stop) {
            return Result::v2($stop->kind === FlowStop::REJECTED ? 'permanent_failure' : 'temporary_failure', $stop->reasonCode);
        }
        $scope = $data->with(['response' => $this->decode($response->body())]);
        $list = $scope->items((string) ($search['list'] ?? 'response'));
        $found = [];
        foreach (array_slice($list, 0, 500) as $item) {
            $row = $scope->with(['item' => $item]);
            $id = Formats::text($row->value($search['reference'] ?? []));
            if ($id !== '') {
                $details = array_map(static fn (mixed $value): string|bool => is_bool($value) ? $value : Formats::text($value), array_filter($row->build($search['details'] ?? []), is_scalar(...)));
                $values = $kind === 'product' ? $row->build($search['values'] ?? []) : [];
                $found[] = [
                    $kind === 'product' ? 'remote_id' : 'external_reference' => $id, 'display_name' => Formats::text($row->value($search['name'] ?? [])) ?: $id,
                    ...$details, ...($values === [] ? [] : ['mapping_values' => $values]),
                ];
            }
        }
        $asked = json_encode($search['request'], JSON_THROW_ON_ERROR);
        if ($text !== null) {
            if (! str_contains($asked, 'search.text')) {
                // Their system can only list, so look through the list here.
                $found = array_values(array_filter($found, static fn (array $item): bool => array_any($item, static fn (mixed $value): bool => is_string($value) && mb_stripos($value, $text) !== false)));
            }
            $found = array_slice($found, 0, $event->limit());
        }
        $next = match ($search['paging'] ?? null) {
            'pages' => $list !== [] && (! str_contains($asked, 'search.limit') || count($list) >= $event->limit()) ? (string) ($page + 1) : '',
            'cursor' => Formats::text($scope->value($search['next'] ?? [])),
            default => '',
        };
        if ($kind !== 'product') {
            return new EntityCandidates($kind, $found, $next === '' ? null : $next, $response->attemptId());
        }

        return $event->name() === 'catalog.sync'
            ? new CatalogPageSynced($found, $next === '' ? null : $next, $next !== '', attemptId: $response->attemptId())
            : Result::v2('success', 'catalog.searched', ['items' => $found]);
    }

    public function shippingOptions(): ReferenceSynced
    {
        return new ReferenceSynced('shipping_services', array_map(static fn (array $option): array => array_filter([
            'vendor_code' => (string) ($option['code'] ?? ''), 'label' => $option['label'] ?? null,
        ]), $this->definition['shipping_options'] ?? []));
    }

    /** Suggest product matches from the pharmacy's own catalog rows. */
    public function matchProducts(): Result
    {
        /** @var CatalogSyncEvent $event */
        $event = $this->event;
        $match = $this->definition['product_match'] ?? [];
        $proposals = [];
        // One answer for each record, in the same order. The host refuses a shorter list.
        foreach (array_values($event->records()) as $index => $record) {
            $record = is_array($record) ? $record : [];
            $id = Formats::text($record['source_key'] ?? $record['id'] ?? $record['handle'] ?? null);
            $source = $id !== '' ? $id : 'row-'.($index + 1);
            $scope = $this->data(['item' => $record]);
            $values = $scope->build($match['rows'] ?? []);
            $complete = $scope->missing() === [] && $values !== [] && (($match['must']['rules'] ?? []) === [] || $scope->matches($match['must']));
            $proposals[] = [
                'source_key' => $source,
                'display_name' => Formats::text($record['display_name'] ?? $record['name'] ?? null) ?: $source,
                'canonical_item_handle' => $record['canonical_item_handle'] ?? $record['handle'] ?? null,
                'mapping_values' => $complete ? $values : null,
                'warnings' => [...($id === '' ? ['flow.product_id_missing'] : []), ...($complete ? [] : ['flow.product_information_missing'])],
            ];
        }

        return Result::v2('success', 'catalog.previewed', ['items' => $proposals, 'proposals' => $proposals, 'applied' => false]);
    }

    /** @return list<array<string, mixed>> */
    public function card(string $slot): array
    {
        $data = $this->data();
        $blocks = [];
        foreach ($this->definition['cards'][$slot] ?? [] as $block) {
            if (is_array($block['when'] ?? null) && ($block['when']['rules'] ?? []) !== [] && ! $data->matches($block['when'])) {
                continue;
            }
            $built = $this->block($block, $data);
            if ($built !== null) {
                $blocks[] = $built;
            }
        }

        return $blocks;
    }

    /** @param array<string, mixed> $block @return array<string, mixed>|null */
    private function block(array $block, FlowData $data): ?array
    {
        $words = static fn (string $key, int $length = 500): string => mb_substr(trim($data->fill((string) ($block[$key] ?? ''))), 0, $length);

        switch ($block['type'] ?? '') {
            case 'message':
                return UiBuilder::banner((string) ($block['tone'] ?? 'info'), $words('title', 120), $words('body'));
            case 'details':
                $rows = [];
                foreach ($block['rows'] ?? [] as $row) {
                    $value = Formats::text($data->value($row['value'] ?? []));
                    if ($value !== '' || isset($row['empty'])) {
                        $rows[] = ['label' => (string) ($row['label'] ?? ''), 'value' => mb_substr($value !== '' ? $value : (string) $row['empty'], 0, 200)];
                    }
                }

                return $rows === [] ? null : UiBuilder::keyValueList($rows);
            case 'badge':
                return $words('label', 80) === '' ? null : UiBuilder::badge($words('label', 80), (string) ($block['tone'] ?? 'neutral'));
            case 'text':
                return $words('body') === '' ? null : UiBuilder::text($words('body'));
            case 'button':
                return UiBuilder::actionButton((string) $block['action'], $words('label', 80), $words('confirm') === '' ? [] : ['confirm' => ['title' => $words('label', 80), 'body' => $words('confirm')]]);
            default:
                throw new InvalidArgumentException('flow_card_block_unknown');
        }
    }

    /**
     * Turn a vendor status answer or message into order updates.
     *
     * @param  array<string, mixed>  $definition
     * @return list<Outcome>
     */
    private function updates(array $definition, FlowData $data, string $reference, ?string $receipt, ?string $attempt): array
    {
        [$status, $vendorStatus, $occurred] = $this->status($definition['status'] ?? [], $data);
        if ($status === null) {
            return [];
        }
        $optional = static fn (string $key, int $length): ?string => is_array($definition[$key] ?? null) && ($text = Formats::text($data->value($definition[$key]))) !== '' ? mb_substr($text, 0, $length) : null;
        $evidence = ['receiptHandle' => $receipt, 'attemptId' => $attempt, 'eventId' => $optional('event_id', 200), 'occurredAt' => $optional('occurred_at', 100) ?? $occurred];
        $prescription = $optional('prescription', 200);
        $outcomes = [match ($status) {
            'cancelled' => new OrderCancelledByPos($reference, ...$evidence, prescriptionReference: $prescription),
            'rejected' => new OrderRejectedByPos($reference, ...$evidence, prescriptionReference: $prescription),
            'on_hold', 'hold_released' => new OrderHoldReported($reference, 'vendor.hold', $status === 'on_hold', ...$evidence),
            default => new OrderStatusUpdated($reference, $status, $vendorStatus, $prescription === null ? 'order' : 'prescription', $prescription, ...$evidence),
        }];
        $tracking = in_array($status, ['shipped', 'delivered'], true) ? $optional('tracking', 100) : null;
        if ($tracking !== null) {
            $outcomes[] = new OrderShipmentUpdated($reference, $tracking, $optional('carrier', 100), $status, prescriptionReference: $prescription, receiptHandle: $receipt, attemptId: $attempt, eventId: $evidence['eventId']);
        }

        return $outcomes;
    }

    /** @param array<string, mixed> $definition @return array{0: ?string, 1: ?string, 2: ?string} */
    private function status(array $definition, FlowData $data): array
    {
        foreach ($definition['milestones'] ?? [] as $milestone) {
            $value = Formats::text($data->get((string) ($milestone['field'] ?? '')));
            if ($value !== '') {
                return [(string) $milestone['status'], null, Formats::apply(['name' => 'date', 'to' => 'Y-m-d\TH:i:s\Z'], $value)];
            }
        }
        $value = is_array($definition['value'] ?? null) ? Formats::text($data->value($definition['value'])) : '';
        foreach ($definition['matches'] ?? [] as $match) {
            if ($value !== '' && mb_strtolower(Formats::text($match['from'] ?? null)) === mb_strtolower($value)) {
                return [(string) $match['to'], mb_substr($value, 0, 100), null];
            }
        }

        // An unknown status is ignored unless the builder chose what it means.
        return [is_string($definition['otherwise'] ?? null) && $definition['otherwise'] !== '' ? $definition['otherwise'] : null, $value === '' ? null : mb_substr($value, 0, 100), null];
    }

    /** @param array<string, mixed> $flow @param list<string> $documents */
    private function accepted(array $flow, FlowData $data, HttpResponse $response, array $documents): OrderAccepted
    {
        $scope = $data->with(['response' => $this->decode($response->body())]);
        $reference = Formats::text($scope->value($flow['result']['reference'] ?? []));
        $attempt = $response->attemptId();
        if ($reference === '' || strlen($reference) > 255 || $attempt === null) {
            throw new FlowStop(FlowStop::UNKNOWN, 'order.reference_missing', attemptId: $attempt);
        }
        if ($this->event->name() === 'order.reship' && $this->event instanceof OrderEvent && $reference === $this->event->externalReference()) {
            throw new FlowStop(FlowStop::UNKNOWN, 'order.reshipment_reference_reused', attemptId: $attempt);
        }
        $lines = [];
        $definition = $flow['result']['lines'] ?? null;
        if (is_array($definition)) {
            $medications = $scope->items('order.medications');
            foreach ($scope->items((string) $definition['list']) as $index => $item) {
                $row = $scope->with(['item' => $item]);
                $line = is_array($definition['line'] ?? null) ? Formats::text($row->value($definition['line'])) : Formats::text($medications[$index]['line_key'] ?? null);
                $id = Formats::text($row->value($definition['reference'] ?? []));
                if ($line !== '' && $id !== '') {
                    $lines[$line] = $id;
                }
            }
            // An order with a missing prescription must be checked by a person, not shown as sent.
            if (count($lines) !== count($medications)) {
                throw new FlowStop(FlowStop::UNKNOWN, 'order.prescriptions_incomplete', attemptId: $attempt);
            }
        }

        return new OrderAccepted($reference, $attempt, $lines, array_values(array_unique($documents)));
    }

    /** @param array<string, mixed> $flow @param list<string> $documents */
    private function steps(array $flow, FlowData $data, array &$documents = []): ?HttpResponse
    {
        $last = null;
        foreach ($flow['steps'] ?? [] as $step) {
            $last = $this->step($step, $data, $documents) ?? $last;
        }

        return $last;
    }

    /** @param array<string, mixed> $step @param list<string> $documents */
    private function step(array $step, FlowData $data, array &$documents = []): ?HttpResponse
    {
        $id = (string) ($step['id'] ?? '');
        if (is_array($step['when'] ?? null) && ($step['when']['rules'] ?? []) !== [] && ! $data->matches($step['when'])) {
            $data->put('steps', $id, ['skipped' => true]);

            return null;
        }
        switch ($step['type'] ?? 'request') {
            case 'check':
                $scopes = is_string($step['each'] ?? null) ? $data->each($step['each']) : [$data];
                foreach ($scopes as $scope) {
                    if (is_array($step['only'] ?? null) && ! $scope->matches($step['only'])) {
                        continue;
                    }
                    if (! $scope->matches($step['must'] ?? [])) {
                        $field = $scope->absolute((string) ($step['field'] ?? $step['must']['rules'][0]['field'] ?? 'order'));
                        throw new FlowStop(FlowStop::REJECTED, 'flow.'.$id, [['path' => $field, 'reason_code' => 'check_failed']], staffMessage: $step['message'] ?? null);
                    }
                }

                return null;
            case 'function':
                $data->put('steps', $id, ['response' => $data->callFunction((string) ($step['name'] ?? ''), $data, $this->host)]);

                return null;
            case 'request':
                break;
            default:
                throw new InvalidArgumentException('flow_step_unknown');
        }
        if (! is_string($step['each'] ?? null)) {
            return $this->reusableRequest($step, $data, $documents, $id);
        }
        $last = null;
        $results = [];
        foreach ($data->each($step['each']) as $index => $scope) {
            $item = $scope->get('item');
            if (is_array($step['only'] ?? null) && ($step['only']['rules'] ?? []) !== [] && ! $scope->matches($step['only'])) {
                continue;
            }
            $key = is_array($item) && is_string($item['line_key'] ?? null) ? $item['line_key'] : (string) $index;
            $last = $this->reusableRequest($step, $scope, $documents, $id.':'.$key) ?? $last;
            $results[] = $scope->get('steps.'.$id) ?? ['skipped' => true];
        }
        $data->put('steps', $id, ['items' => $results]);

        return $last;
    }

    /** @param array<string, mixed> $step @param list<string> $documents */
    private function reusableRequest(array $step, FlowData $data, array &$documents, string $key): ?HttpResponse
    {
        $saves = array_values(array_filter($step['save'] ?? [], is_array(...)));
        if ($saves !== [] && ($step['reuse'] ?? true) === true && array_all($saves, static fn (array $save): bool => ! FlowData::blank($data->get('saved.'.$save['kind'].'.id')))) {
            $data->put('steps', (string) $step['id'], ['skipped' => true]);

            return null;
        }
        $response = $this->request($step, $data, $documents, $key);
        $body = $this->decode($response->body());
        $data->put('steps', (string) $step['id'], ['status' => $response->status(), 'response' => $body]);
        $scope = $data->with(['response' => $body]);
        foreach ($saves as $save) {
            $id = Formats::text($scope->first((array) $save['id']));
            if ($id === '') {
                throw new FlowStop(FlowStop::UNKNOWN, 'flow.'.$step['id'].'.id_missing', attemptId: $response->attemptId());
            }
            $record = ['id' => $id];
            foreach ($save['data'] ?? [] as $name => $path) {
                $record[$name] = $scope->get((string) $path);
            }
            $data->remember((string) $save['kind'], $record);
            $this->references[$save['kind'].'|'.$this->entity($save, $data)] = $record;
        }

        return $response;
    }

    /** @param array<string, mixed> $step @param list<string> $documents */
    private function request(array $step, FlowData $data, array &$documents = [], ?string $key = null): HttpResponse
    {
        $id = (string) $step['id'];
        $effect = $step['effect'] ?? 'read';
        $method = strtoupper((string) ($step['method'] ?? 'GET'));
        $scope = $data->with([]);
        $connection = $this->definition['connection'] ?? [];
        $signIn = ($step['sign_in'] ?? true) === true;
        $common = $signIn ? [...($connection['headers'] ?? [])] : [];
        $headers = $scope->build([...$common, ...($step['headers'] ?? [])]);
        $query = $scope->build([...($signIn ? $connection['query'] ?? [] : []), ...($step['query'] ?? [])]);
        $body = in_array($method, ['GET', 'HEAD'], true) ? [] : $scope->build([...($signIn ? [...($connection['body'] ?? []), ...$this->signInFields()] : []), ...($step['body'] ?? [])]);
        $path = $scope->fill((string) ($step['path'] ?? ''), true);
        if ($scope->missing() !== []) {
            throw new FlowStop(FlowStop::REJECTED, 'flow.missing_information', $scope->missing());
        }
        $documents = [...$documents, ...$scope->documents()];
        $url = preg_match('/\Ahttps?:\/\//', $path) ? $path : $this->address().'/'.ltrim($path, '/');
        $options = ['headers' => array_map(Formats::text(...), $headers)];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($body !== []) {
            $options += $this->encode($step, $body);
        }
        if ($effect !== 'read') {
            $options['idempotency_step'] = substr((string) preg_replace('/[^a-zA-Z0-9._:-]/', '-', $key ?? $id), 0, 100);
        }
        $options['mutating'] = $effect !== 'read';
        $options['effect'] = $effect;
        $rejects = array_values(array_filter($step['failures'] ?? [], static fn (array $failure): bool => ($failure['nothing_created'] ?? true) === true && ($failure['when']['rules'] ?? []) !== []));
        if ($rejects !== []) {
            $options['reject_when'] = array_map(static fn (array $failure): array => $failure['when'], $rejects);
        }
        if (is_array($step['success']['statuses'] ?? null) && $effect === 'prepare') {
            $options['accept_statuses'] = array_values($step['success']['statuses']);
        }
        if (($step['save'] ?? []) !== []) {
            $options['capture_reference'] = array_map(fn (array $save): array => array_filter([
                'kind' => $save['kind'], 'entity' => $this->entity($save, $data), 'id_paths' => array_map(self::responsePath(...), array_values((array) $save['id'])),
                'data' => array_map(self::responsePath(...), $save['data'] ?? []),
            ], static fn (mixed $value): bool => $value !== []), $step['save']);
        }
        if (($step['renews'] ?? []) !== []) {
            // The new key goes straight into the vault. This package never sees it.
            $options['capture_secret'] = array_map(static fn (array $renew): array => ['field' => $renew['secret'], 'json_path' => self::responsePath((string) $renew['from'])], array_values($step['renews']));
        }
        if (isset($step['timeout'])) {
            $options['timeout_seconds'] = min(20, max(1, (int) $step['timeout']));
        }
        if ($this->onRequest !== null) {
            ($this->onRequest)($id);
        }
        try {
            $response = $this->send($method, $url, $options, $signIn);
        } catch (FlowStop $stop) {
            throw $stop;
        } catch (RuntimeException) {
            // Reading again is always safe. Anything else may have reached the pharmacy system.
            throw new FlowStop($effect === 'read' ? FlowStop::REJECTED : FlowStop::UNKNOWN, 'vendor.unavailable');
        }
        $this->assertSucceeded($step, $response, $scope);
        if (($step['renews'] ?? []) !== [] && ! $response->secretRotated()) {
            throw new FlowStop(FlowStop::UNKNOWN, 'flow.'.$id.'.key_missing', attemptId: $response->attemptId());
        }

        return $response;
    }

    /** @param array<string, mixed> $step */
    private function assertSucceeded(array $step, HttpResponse $response, FlowData $data): void
    {
        $status = $response->status();
        $scope = $data->with(['response' => $this->decode($response->body()), 'response_status' => $status]);
        $statuses = $step['success']['statuses'] ?? null;
        $expected = is_array($statuses) && $statuses !== [] ? in_array($status, $statuses, true) : $status >= 200 && $status < 300 && $status !== 207;
        foreach ($step['failures'] ?? [] as $failure) {
            $statusMatches = ! is_array($failure['statuses'] ?? null) || $failure['statuses'] === [] || in_array($status, $failure['statuses'], true);
            $hasRules = ($failure['when']['rules'] ?? []) !== [];
            $applies = $statusMatches && ($hasRules ? $scope->matches($failure['when']) : ! $expected);
            if ($applies && $status !== 408 && $status < 500) {
                throw new FlowStop(($failure['nothing_created'] ?? true) === true ? FlowStop::REJECTED : FlowStop::UNKNOWN, 'flow.'.$step['id'].'.'.($failure['id'] ?? 'failed'),
                    is_string($failure['field'] ?? null) && $failure['field'] !== '' ? [['path' => $failure['field'], 'reason_code' => 'rejected_by_pharmacy_system']] : [], $response->attemptId(), $status, $failure['message'] ?? null);
            }
        }
        if ($expected && ($step['success']['when']['rules'] ?? []) !== []) {
            $expected = $scope->matches($step['success']['when']);
        }
        if ($expected) {
            return;
        }
        $refused = $status >= 400 && $status < 500 && $status !== 408;
        $readable = ($step['effect'] ?? 'read') === 'read';
        throw new FlowStop($refused || $readable ? FlowStop::REJECTED : FlowStop::UNKNOWN, $status >= 400 ? SafeErrorBuilder::mapVendorError($status) : 'flow.'.$step['id'].'.unconfirmed', [], $response->attemptId(), $status);
    }

    /** @param array<string, mixed> $options */
    private function send(string $method, string $url, array $options, bool $signIn): HttpResponse
    {
        $auth = $signIn ? ($this->definition['connection']['auth'] ?? ['type' => 'none']) : ['type' => 'none'];
        $attempt = function (bool $fresh) use ($method, $url, $options, $auth): HttpResponse {
            return $this->host->http()->send($method, $url, $this->authorize($options, $auth, $fresh, $method, $url));
        };
        $response = $attempt(false);
        if ($response->status() === 401 && in_array($auth['type'] ?? null, ['token', 'oauth'], true)) {
            $this->token = null;
            if ($auth['type'] === 'token') {
                $this->host->http()->invalidateToken($this->tokenKey($auth));
            }
            if ($method === 'GET') {
                return $attempt(true);
            }
        }

        return $response;
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $auth @return array<string, mixed> */
    private function authorize(array $options, array $auth, bool $fresh, string $method, string $url): array
    {
        $send = static function (string $value) use (&$options, $auth): void {
            $in = $auth['in'] ?? 'header';
            if (! in_array($in, ['header', 'query'], true)) {
                return;
            }
            $options[$in === 'query' ? 'query' : 'headers'][$auth['name'] ?? 'Authorization'] = ($auth['prefix'] ?? ($in === 'query' ? '' : 'Bearer ')).$value;
        };
        $options = $this->fillSignIn($options, $fresh);
        switch ($auth['type'] ?? 'none') {
            case 'none':
                break;
            case 'api_key':
                foreach ($auth['keys'] ?? [] as $key) {
                    if (($key['in'] ?? 'header') === 'body') {
                        continue;
                    }
                    $options[($key['in'] ?? 'header') === 'query' ? 'query' : 'headers'][$key['name']] = FlowData::secretPlaceholder((string) $key['secret'], (string) ($key['prefix'] ?? ''));
                }
                break;
            case 'bearer':
                $send(FlowData::secretPlaceholder((string) $auth['secret']));
                break;
            case 'basic':
                $options['headers']['Authorization'] = 'Basic {{vault_basic:'.$auth['username'].':'.$auth['password'].'}}';
                break;
            case 'oauth':
                $send($fresh ? '{{oauth.fresh_access_token}}' : '{{oauth.access_token}}');
                break;
            case 'token':
                if (in_array($auth['in'] ?? 'header', ['header', 'query'], true)) {
                    $send($this->signedIn($auth, $fresh)->placeholder());
                }
                break;
            case 'signature':
                $timestamp = (string) time();
                $payload = is_string($options['body'] ?? null) ? $options['body'] : (isset($options['json']) ? json_encode($options['json'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '');
                if (isset($options['json'])) {
                    unset($options['json']);
                    $options += ['content_type' => 'json', 'body' => $payload];
                }
                $signed = strtr((string) ($auth['message'] ?? '{timestamp}.{body}'), ['{timestamp}' => $timestamp, '{method}' => $method, '{path}' => (string) parse_url($url, PHP_URL_PATH), '{body}' => $payload]);
                $options['headers'][$auth['name'] ?? 'X-Signature'] = ($auth['prefix'] ?? '').$this->host->crypto()->hmac((string) $auth['secret'], $signed, (string) ($auth['algorithm'] ?? 'sha256'), (string) ($auth['encoding'] ?? 'hex'));
                if (is_string($auth['timestamp_name'] ?? null) && $auth['timestamp_name'] !== '') {
                    $options['headers'][$auth['timestamp_name']] = $timestamp;
                }
                break;
            case 'function':
                $extra = $this->functions[(string) ($auth['name'] ?? '')] ?? throw new InvalidArgumentException('flow_function_missing');
                $options = $extra($options, $this->host, $method, $url);
                break;
            default:
                throw new InvalidArgumentException('flow_sign_in_unknown');
        }

        return $options;
    }

    /**
     * Keys and tokens that this system wants between the other fields.
     *
     * @return list<array<string, mixed>>
     */
    private function signInFields(): array
    {
        $auth = $this->definition['connection']['auth'] ?? [];
        $field = static fn (array $from, string $source, string $path): array => ['to' => (string) $from['name'], 'value' => ['source' => $source, 'path' => $path, 'prefix' => (string) ($from['prefix'] ?? '')]];
        if (($auth['type'] ?? null) === 'api_key') {
            return array_values(array_map(static fn (array $key): array => $field($key, 'secret', (string) $key['secret']),
                array_filter($auth['keys'] ?? [], static fn (array $key): bool => ($key['in'] ?? 'header') === 'body')));
        }

        return ($auth['in'] ?? 'header') !== 'body' ? [] : match ($auth['type'] ?? null) {
            'bearer' => [$field($auth, 'secret', (string) $auth['secret'])],
            'token', 'oauth' => [$field($auth, 'token', 'token')],
            default => [],
        };
    }

    /**
     * Put the token, or anything else kept from signing in, where a step asked for it.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function fillSignIn(array $options, bool $fresh): array
    {
        $auth = $this->definition['connection']['auth'] ?? [];
        array_walk_recursive($options, function (mixed &$value) use ($auth, $fresh): void {
            if (! is_string($value) || ! str_contains($value, '{{sign_in.')) {
                return;
            }
            $value = (string) preg_replace_callback('/\{\{sign_in\.([a-z0-9_]+)\}\}/', fn (array $match): string => match (true) {
                ($auth['type'] ?? null) === 'oauth' && $match[1] === 'token' => $fresh ? '{{oauth.fresh_access_token}}' : '{{oauth.access_token}}',
                ($auth['type'] ?? null) !== 'token' => throw new InvalidArgumentException('flow_sign_in_value_unknown'),
                $match[1] === 'token' => $this->signedIn($auth, $fresh)->placeholder(),
                default => $this->signedIn($auth, $fresh)->valuePlaceholder($match[1]),
            }, $value);
        });

        return $options;
    }

    /** @param array<string, mixed> $auth */
    private function signedIn(array $auth, bool $fresh): TokenHandle
    {
        return $this->token ??= $this->acquireToken($auth, $fresh);
    }

    /** @param array<string, mixed> $auth */
    private function acquireToken(array $auth, bool $fresh): TokenHandle
    {
        $data = $this->data();
        $request = $auth['request'] ?? [];
        $path = $data->fill((string) ($request['path'] ?? ''), true);
        $arguments = [
            'method' => strtoupper((string) ($request['method'] ?? 'POST')),
            'url' => preg_match('/\Ahttps?:\/\//', $path) ? $path : $this->address().'/'.ltrim($path, '/'),
            'headers' => $data->build($request['headers'] ?? []),
            'query' => $data->build($request['query'] ?? []),
            'content_type' => ($request['body_type'] ?? 'form') === 'json' ? 'json' : 'form',
            'body' => $data->build($request['body'] ?? []),
            'token_path' => self::responsePath((string) ($auth['token'] ?? 'response.access_token')),
            'cache_key' => $this->tokenKey($auth),
        ];
        if (is_string($auth['expires_in'] ?? null) && $auth['expires_in'] !== '') {
            $arguments['expires_in_path'] = self::responsePath($auth['expires_in']);
        }
        if (isset($auth['minutes'])) {
            $arguments['ttl_seconds'] = max(60, min(86400, (int) $auth['minutes'] * 60));
        }
        if ($fresh) {
            $arguments['force_refresh'] = true;
        }
        foreach ($auth['values'] ?? [] as $value) {
            $arguments['values'][(string) $value['key']] = self::responsePath((string) $value['from']);
        }
        if ($arguments['method'] === 'GET') {
            unset($arguments['body'], $arguments['content_type']);
        }
        $arguments = array_filter($arguments, static fn (mixed $value, string $key): bool => $value !== [] || $key === 'body', ARRAY_FILTER_USE_BOTH);
        try {
            return $this->host->http()->acquireToken($arguments);
        } catch (RuntimeException $exception) {
            // No order data has been sent while signing in, so this is always safe to try again.
            $denied = in_array($exception->getCode(), [401, 403], true);
            throw new FlowStop(FlowStop::REJECTED, $denied ? 'vendor.authentication_failed' : 'vendor.sign_in_unavailable', status: $denied ? $exception->getCode() : null);
        }
    }

    /**
     * A pharmacy that changes its settings signs in again, because they may be part of the sign-in.
     *
     * @param  array<string, mixed>  $auth
     */
    private function tokenKey(array $auth): string
    {
        return 'flow:'.substr(hash('sha256', $this->address().json_encode([$auth, $this->host->config()], JSON_THROW_ON_ERROR)), 0, 40);
    }

    /** @param array<string, mixed> $step @param array<int|string, mixed> $body @return array<string, mixed> */
    private function encode(array $step, array $body): array
    {
        return match ($step['body_type'] ?? 'json') {
            'json' => ['json' => $body],
            'form' => ['form' => $body],
            'xml' => ['xml' => XmlHelper::build((string) ($step['xml_root'] ?? 'request'), $body)],
            'files' => ['multipart' => array_map(static function (int|string $name, mixed $value): array {
                $text = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : Formats::text($value);

                return preg_match('/\A\{\{doc_base64:([^}]+)\}\}\z/D', $text, $document)
                    ? ['name' => (string) $name, 'doc_handle' => $document[1]]
                    : ['name' => (string) $name, 'contents' => $text];
            }, array_keys($body), array_values($body))],
            default => throw new InvalidArgumentException('flow_body_type_unknown'),
        };
    }

    private function decode(string $body): mixed
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true, 64);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
        if ($trimmed[0] === '<') {
            try {
                return XmlHelper::parse($trimmed);
            } catch (\Throwable) {
                return $trimmed;
            }
        }

        return $trimmed;
    }

    private function address(): string
    {
        $address = $this->definition['connection']['address'] ?? [];
        $setting = $address['setting'] ?? null;
        $configured = is_string($setting) && $setting !== '' ? $this->host->config($setting) : null;
        $url = is_string($configured) && $configured !== '' ? $configured : ($address[$this->host->environment()] ?? null);
        if (! is_string($url) || $url === '') {
            throw new FlowStop(FlowStop::REJECTED, 'connection.address_missing');
        }

        return rtrim($url, '/');
    }

    private function assertOrderAllowed(FlowData $data): void
    {
        $rules = $this->definition['rules'] ?? [];
        $medications = $data->items('order.medications');
        if (Formats::text($data->get('order.reference_id')) === '' || $medications === []) {
            throw new FlowStop(FlowStop::REJECTED, 'flow.missing_information', [['path' => $medications === [] ? 'order.medications' : 'order.order_id', 'reason_code' => 'required']]);
        }
        if (($rules['patient_delivery_only'] ?? true) === true && ($data->get('order.shipping.recipient_type') ?? 'patient') !== 'patient') {
            throw new FlowStop(FlowStop::REJECTED, 'order.unsupported_recipient', [['path' => 'order.shipping.recipient_type', 'reason_code' => 'patient_required']]);
        }
        if (($rules['allow_controlled'] ?? false) === true) {
            return;
        }
        foreach ($medications as $index => $line) {
            $schedules = array_map(static fn (mixed $value): string => strtoupper(Formats::text($value)), [$line['mapping']['schedule_code'] ?? null, $line['schedule_code'] ?? null, $line['dea_schedule'] ?? null]);
            if (($line['controlled'] ?? $line['is_controlled'] ?? false) === true || array_intersect($schedules, self::CONTROLLED_SCHEDULES) !== []) {
                throw new FlowStop(FlowStop::REJECTED, 'order.controlled_substances_prohibited', [['path' => 'order.medications.'.$index, 'reason_code' => 'controlled_substances_prohibited']]);
            }
        }
    }

    /** @param array<string, mixed> $extra */
    private function data(array $extra = []): FlowData
    {
        return new FlowData([
            'order' => FlowOrder::from($this->event, $this->host, $this->definition),
            'settings' => $this->host->config(),
            'request' => $this->event->input(),
            'form' => $this->event instanceof ActionEvent ? $this->event->payload() : [],
            'steps' => [],
            'now' => gmdate('Y-m-d\TH:i:s\Z'),
            'environment' => $this->host->environment(),
            ...$extra,
        ], $this->loadSaved(...), $this->functions);
    }

    /** @return array<string, mixed>|null */
    private function loadSaved(string $kind, FlowData $data): ?array
    {
        $save = null;
        foreach ($this->definition['flows'] ?? [] as $flow) {
            foreach ($flow['steps'] ?? [] as $step) {
                foreach ($step['save'] ?? [] as $candidate) {
                    if (($candidate['kind'] ?? null) === $kind) {
                        $save = $candidate;
                    }
                }
            }
        }
        $entity = $this->entity($save ?? ['kind' => $kind], $data);
        if ($entity === '') {
            return null;
        }
        $cacheKey = $kind.'|'.$entity;
        if (array_key_exists($cacheKey, $this->references)) {
            return $this->references[$cacheKey];
        }
        $known = $data->get('order.'.$kind.'.external_reference');
        $details = $data->get('order.'.$kind.'.external_refs.0.data');
        if (is_string($known) && $known !== '') {
            return $this->references[$cacheKey] = ['id' => $known, ...(is_array($details) ? $details : [])];
        }
        if ($this->event->name() === 'order.validate') {
            return null;
        }
        try {
            $records = $this->host->resources()->references(['kind' => $kind, 'entity_handle' => $entity]);
            $record = end($records) ?: null;
        } catch (RuntimeException) {
            $record = null;
        }

        return $this->references[$cacheKey] = is_array($record) ? ['id' => (string) $record['external_reference'], ...(is_array($record['data'] ?? null) ? $record['data'] : [])] : null;
    }

    /** Which UniScript record the saved information belongs to. @param array<string, mixed> $save */
    private function entity(array $save, FlowData $data): string
    {
        if (is_array($save['entity'] ?? null)) {
            return substr(Formats::text($data->value($save['entity'])), 0, 120);
        }
        $value = match ($save['kind'] ?? '') {
            'patient' => $data->get('order.patient.patient_handle') ?? $data->get('order.patient.entity_handle'),
            'prescriber' => $data->get('order.prescriber.entity_handle') ?? $data->get('order.prescriber.prescriber_handle'),
            'prescription' => $data->get('item.line_key'),
            // A changed address or allergy is a different record, so its contents are its identity.
            'address' => ($address = $data->get('order.delivery_address')) === null ? null : Formats::stableId(Formats::text($data->get('order.patient.patient_handle')).json_encode($address, JSON_THROW_ON_ERROR)),
            'allergy', 'custom' => ($item = $data->get('item')) === null ? $data->get('order.patient.patient_handle') : Formats::stableId(Formats::text($data->get('order.patient.patient_handle')).json_encode($item, JSON_THROW_ON_ERROR)),
            'insurance' => $data->get('order.patient.patient_handle'),
            default => $data->get('order.order_id'),
        };

        return substr(Formats::text($value), 0, 120);
    }

    /** @return array<string, mixed> */
    private function flow(string $key): array
    {
        $flow = $this->definition['flows'][$key] ?? [];
        if ($key === 'order.reship' && $flow === []) {
            return $this->flow('order.submit');
        }

        return is_string($flow['same_as'] ?? null) ? $this->flow($flow['same_as']) : $flow;
    }

    private function dependsOnResponses(mixed $part): bool
    {
        return (bool) preg_match('/"(?:field|path|list|each)":"(?:steps|saved|response)\./', (string) json_encode($part, JSON_UNESCAPED_SLASHES));
    }

    private function message(FlowStop $stop): string
    {
        return $stop->reasonCode === 'flow.missing_information' ? 'Some required information is missing.' : 'The pharmacy system did not complete this.';
    }

    private static function responsePath(string $path): string
    {
        return str_starts_with($path, 'response.') ? substr($path, 9) : $path;
    }
}
