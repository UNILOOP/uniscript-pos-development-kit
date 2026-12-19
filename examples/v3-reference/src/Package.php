<?php

declare(strict_types=1);

use UniScript\Integration\Result;
use UniScript\PosSdk\Events\ActionEvent;
use UniScript\PosSdk\Events\CatalogSyncEvent;
use UniScript\PosSdk\Events\ConnectionTestEvent;
use UniScript\PosSdk\Events\EntitySearchEvent;
use UniScript\PosSdk\Events\Event;
use UniScript\PosSdk\Events\OrderEvent;
use UniScript\PosSdk\Events\UiRenderEvent;
use UniScript\PosSdk\Events\WebhookEvent;
use UniScript\PosSdk\Host;
use UniScript\PosSdk\Outcomes\ActionResult;
use UniScript\PosSdk\Outcomes\CatalogPageSynced;
use UniScript\PosSdk\Outcomes\ConnectionUnhealthy;
use UniScript\PosSdk\Outcomes\ConnectionVerified;
use UniScript\PosSdk\Outcomes\EntityCandidates;
use UniScript\PosSdk\Outcomes\EntityLinked;
use UniScript\PosSdk\Outcomes\OrderAccepted;
use UniScript\PosSdk\Outcomes\OrderCancellationAccepted;
use UniScript\PosSdk\Outcomes\OrderCancellationDenied;
use UniScript\PosSdk\Outcomes\OrderCancelledByPos;
use UniScript\PosSdk\Outcomes\OrderHoldReported;
use UniScript\PosSdk\Outcomes\OrderNotFound;
use UniScript\PosSdk\Outcomes\OrderOutcomeUnknown;
use UniScript\PosSdk\Outcomes\OrderRejected;
use UniScript\PosSdk\Outcomes\OrderRejectedByPos;
use UniScript\PosSdk\Outcomes\OrderShipmentUpdated;
use UniScript\PosSdk\Outcomes\OrderStatusUpdated;
use UniScript\PosSdk\Outcomes\UiProjections;
use UniScript\PosSdk\Outcomes\WebhookAuthenticated;
use UniScript\PosSdk\Package;
use UniScript\PosSdk\Support\DateHelper;
use UniScript\PosSdk\Support\PdfDocumentBuilder;
use UniScript\PosSdk\Support\SafeErrorBuilder;
use UniScript\PosSdk\Support\UiBuilder;

$baseUrl = static fn (Host $host): string => $host->environment() === 'production'
    ? 'https://api.reference-pos.example'
    : 'https://sandbox.reference-pos.example';

$authHeaders = static fn (Host $host): array => [
    'Authorization' => 'Bearer {{vault.api_key}}',
    'X-Store-Code' => (string) $host->config('store_code', ''),
];

$normalizeStatus = static fn (string $vendorStatus): string => match (strtolower(trim($vendorStatus))) {
    'received', 'new' => 'received',
    'accepted', 'queued' => 'accepted',
    'filling', 'in_progress', 'processing' => 'in_progress',
    'ready', 'ready_for_pickup', 'shipped' => 'ready',
    'delivered', 'completed' => 'completed',
    'cancelled', 'canceled' => 'cancelled',
    'rejected' => 'rejected',
    default => 'in_progress',
};

return Package::define()
    ->onConnectionValidate(static function (Event $event): Result {
        $config = $event->input()['config'] ?? $event->input();
        if (! is_array($config)) {
            return Result::v2('validation_rejection', 'configuration.invalid', [], [['path' => 'config', 'reason_code' => 'configuration.object_required']]);
        }
        $errors = SafeErrorBuilder::make();
        $allowed = ['store_code', 'region', 'auto_create_patient', 'include_cover_sheet', 'timezone'];
        foreach (array_keys($config) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors->field('config.'.$key, 'field.unexpected');
            }
        }
        $storeCode = $config['store_code'] ?? null;
        if (! is_string($storeCode) || strlen(trim($storeCode)) < 2 || strlen($storeCode) > 40) {
            $errors->field('config.store_code', 'field.invalid');
        }
        $region = $config['region'] ?? null;
        if (! is_string($region) || ! in_array($region, ['us-east', 'us-west'], true)) {
            $errors->field('config.region', 'field.invalid');
        }
        if (array_key_exists('auto_create_patient', $config) && ! is_bool($config['auto_create_patient'])) {
            $errors->field('config.auto_create_patient', 'field.invalid');
        }
        if (array_key_exists('include_cover_sheet', $config) && ! is_bool($config['include_cover_sheet'])) {
            $errors->field('config.include_cover_sheet', 'field.invalid');
        }
        if (array_key_exists('timezone', $config) && (! is_string($config['timezone']) || ! DateHelper::isValidTimezone($config['timezone']))) {
            $errors->field('config.timezone', 'field.invalid_timezone');
        }
        if ($errors->hasErrors()) {
            return Result::v2('validation_rejection', 'configuration.invalid', [], $errors->fieldErrors());
        }

        return Result::v2('success', 'connection.valid', ['valid' => true]);
    })

    ->onConnectionTest(static function (ConnectionTestEvent $event, Host $host) use ($baseUrl, $authHeaders): ConnectionVerified|ConnectionUnhealthy {
        $storeCode = (string) $host->config('store_code', '');
        $response = $host->http()->get($baseUrl($host).'/v2/stores/'.rawurlencode($storeCode).'/ping', [
            'headers' => $authHeaders($host),
        ]);
        if (! $response->ok()) {
            return new ConnectionUnhealthy(
                reasonCode: SafeErrorBuilder::mapVendorError($response->status(), $response->json('error_code')),
                retryable: $response->isServerError() || $response->status() === 429,
            );
        }

        return new ConnectionVerified(
            summary: 'Connected to Reference POS store',
            permissions: [
                ['id' => 'orders:write', 'status' => 'pass', 'level' => 'required'],
                ['id' => 'patients:read_write', 'status' => 'pass', 'level' => 'required'],
                ['id' => 'catalog:read', 'status' => 'pass', 'level' => 'recommended'],
            ],
            attemptIds: $response->attemptId() !== null ? [$response->attemptId()] : [],
            metadata: ['store_active' => (bool) $response->json('active', true)],
        );
    })

    ->onHealthCheck(static function (ConnectionTestEvent $event, Host $host) use ($baseUrl, $authHeaders): ConnectionVerified|ConnectionUnhealthy {
        $storeCode = (string) $host->config('store_code', '');
        $response = $host->http()->get($baseUrl($host).'/v2/stores/'.rawurlencode($storeCode).'/ping', [
            'headers' => $authHeaders($host),
        ]);

        return $response->ok()
            ? new ConnectionVerified(summary: 'Healthy', attemptIds: $response->attemptId() !== null ? [$response->attemptId()] : [])
            : new ConnectionUnhealthy(reasonCode: SafeErrorBuilder::mapVendorError($response->status()), retryable: $response->isServerError());
    })

    ->onOrderValidate(static function (OrderEvent $event): Result {
        $errors = SafeErrorBuilder::make();
        if ($event->orderId() === '') {
            $errors->field('order.order_id', 'field.required');
        }
        $patient = $event->patient();
        if (trim((string) ($patient['first_name'] ?? '')) === '' || trim((string) ($patient['last_name'] ?? '')) === '') {
            $errors->field('order.patient', 'patient.name_required');
        }
        $medications = $event->medications();
        if ($medications === []) {
            $errors->field('order.medications', 'order.medications_required');
        }
        foreach ($medications as $idx => $med) {
            if (trim((string) ($med['mapping']['vendor_product_id'] ?? '')) === '') {
                $errors->field('order.medications.'.$idx.'.mapping.vendor_product_id', 'order.missing_product_mapping');
            }
        }
        if ($errors->hasErrors()) {
            return Result::v2('validation_rejection', 'order.validation_failed', [], $errors->fieldErrors());
        }

        return Result::v2('success', 'order.valid', ['valid' => true]);
    })

    // Multi-step patient sync + order submission with optional inline PDF document & precomputed UI projections
    ->onOrderSubmit(static function (OrderEvent $event, Host $host) use ($baseUrl, $authHeaders): OrderAccepted|OrderRejected|OrderOutcomeUnknown {
        $orderId = $event->orderId();
        $patient = $event->patient();
        $medications = $event->medications();
        $errors = SafeErrorBuilder::make();
        if ($orderId === '') {
            $errors->field('order.order_id', 'field.required');
        }
        if ($medications === []) {
            $errors->field('order.medications', 'order.medications_required');
        }
        foreach ($medications as $idx => $med) {
            if (trim((string) ($med['mapping']['vendor_product_id'] ?? '')) === '') {
                $errors->field('order.medications.'.$idx.'.mapping.vendor_product_id', 'order.missing_product_mapping');
            }
        }
        if ($errors->hasErrors()) {
            return new OrderRejected('order.validation_failed', $errors->fieldErrors());
        }

        // Step 1: Reuse existing linked POS patient reference, or create & link patient first.
        $patientRef = $event->patientPosReference();
        if ($patientRef === null) {
            $patientResp = $host->http()->post($baseUrl($host).'/v2/patients', [
                'headers' => $authHeaders($host),
                'idempotency_step' => 'sync_patient',
                'json' => [
                    'first_name' => $patient['first_name'] ?? '',
                    'last_name' => $patient['last_name'] ?? '',
                    'date_of_birth' => $patient['date_of_birth'] ?? null,
                    'phone' => $patient['phone'] ?? null,
                    'email' => $patient['email'] ?? null,
                ],
            ]);
            if ($patientResp->isClientError()) {
                return new OrderRejected(
                    reasonCode: SafeErrorBuilder::mapVendorError($patientResp->status(), $patientResp->json('error_code')),
                    fieldErrors: SafeErrorBuilder::make()->field('order.patient', 'patient.sync_rejected')->fieldErrors(),
                );
            }
            if (! $patientResp->ok() || ! is_string($patientResp->json('patient_id'))) {
                return new OrderOutcomeUnknown('patient.sync_outcome_unknown', $patientResp->attemptId());
            }
            $patientRef = (string) $patientResp->json('patient_id');
            if ($event->patientHandle() !== null) {
                $host->emit(EntityLinked::patient(
                    patientHandle: $event->patientHandle(),
                    externalReference: $patientRef,
                    attemptId: $patientResp->attemptId(),
                    displaySummary: SafeErrorBuilder::sanitizeText(trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? '')), 80),
                ));
            }
        }

        // Step 2: Submit order referencing the linked POS patient + optional base64 document wire placeholder.
        $documentsPayload = [];
        $docHandles = [];
        foreach ($event->documents() as $doc) {
            if (isset($doc['doc_handle']) && is_string($doc['doc_handle'])) {
                $docHandles[] = $doc['doc_handle'];
                $documentsPayload[] = [
                    'filename' => $doc['filename'] ?? 'order.pdf',
                    'content_base64' => '{{doc_base64:'.$doc['doc_handle'].'}}',
                ];
            }
        }

        if ($host->config('include_cover_sheet', false) === true) {
            $coverSheet = PdfDocumentBuilder::make('Reference POS Order Cover Sheet')
                ->subtitle('Store '.SafeErrorBuilder::sanitizeText((string) $host->config('store_code', ''), 40))
                ->metadata([
                    'Order ID' => $orderId,
                    'POS Patient ID' => $patientRef,
                    'Environment' => $host->environment(),
                ])
                ->section('Patient Summary')
                ->keyValues([
                    'Name' => trim((string) ($patient['first_name'] ?? '').' '.(string) ($patient['last_name'] ?? '')),
                    'Date of Birth' => (string) ($patient['date_of_birth'] ?? 'N/A'),
                ])
                ->section('Medications')
                ->table(
                    ['Line', 'Product ID', 'Qty', 'Directions'],
                    array_map(static fn (array $m): array => [
                        (string) ($m['line_key'] ?? ''),
                        (string) ($m['mapping']['vendor_product_id'] ?? ''),
                        (string) ($m['quantity'] ?? 1),
                        (string) ($m['directions'] ?? ''),
                    ], $medications),
                )
                ->footer('Generated via UniScript Host Document Service');

            $renderedCover = $host->documents()->renderStructuredPdf('order_cover_sheet', $coverSheet, 'cover-sheet');
            $docHandles[] = $renderedCover['doc_handle'];
            $documentsPayload[] = [
                'filename' => 'order-cover-sheet.pdf',
                'content_base64' => '{{doc_base64:'.$renderedCover['doc_handle'].'}}',
            ];
        }

        $orderResp = $host->http()->post($baseUrl($host).'/v2/orders', [
            'headers' => [
                ...$authHeaders($host),
                'Idempotency-Key' => $event->idempotencyKey(),
            ],
            'idempotency_step' => 'submit_order',
            'json' => [
                'external_id' => $orderId,
                'patient_id' => $patientRef,
                'medications' => array_map(static fn (array $m): array => [
                    'line_key' => $m['line_key'] ?? '',
                    'product_id' => $m['mapping']['vendor_product_id'] ?? '',
                    'quantity' => $m['quantity'] ?? 1,
                    'directions' => $m['directions'] ?? '',
                ], $medications),
                'documents' => $documentsPayload,
            ],
        ]);
        if ($orderResp->isClientError()) {
            return new OrderRejected(
                reasonCode: SafeErrorBuilder::mapVendorError($orderResp->status(), $orderResp->json('error_code')),
            );
        }
        $externalOrderRef = $orderResp->json('order_id');
        if (! $orderResp->ok() || ! is_string($externalOrderRef) || $externalOrderRef === '' || $orderResp->attemptId() === null) {
            return new OrderOutcomeUnknown('order.submission_outcome_unknown', $orderResp->attemptId());
        }

        $rxRefs = is_array($orderResp->json('prescriptions')) ? $orderResp->json('prescriptions') : [];
        $host->emit(UiProjections::single(
            slotKey: 'orders.detail.fulfillment',
            subjectType: 'order',
            subjectId: $orderId,
            blocks: [
                UiBuilder::card('Reference POS Fulfillment', [
                    UiBuilder::keyValueList([
                        ['label' => 'POS Order ID', 'value' => SafeErrorBuilder::sanitizeText($externalOrderRef, 80), 'copyable' => true],
                        ['label' => 'POS Patient ID', 'value' => SafeErrorBuilder::sanitizeText($patientRef, 80), 'copyable' => true],
                        ['label' => 'Status', 'value' => 'Accepted', 'tone' => 'success'],
                    ]),
                ], badge: UiBuilder::inlineBadge('Accepted', 'success')),
            ],
            routeVersion: 1,
            redactedPayload: UiBuilder::senderFulfillment(
                milestoneCode: 'accepted',
                trackingPresent: false,
                shipped: false,
                delivered: false,
            ),
            ttlSeconds: 3600,
        ));

        return new OrderAccepted(
            externalOrderReference: $externalOrderRef,
            attemptId: $orderResp->attemptId(),
            prescriptionReferences: $rxRefs,
            transmittedDocuments: $docHandles,
        );
    })

    ->onOrderReconcile(static function (OrderEvent $event, Host $host) use ($baseUrl, $authHeaders): OrderAccepted|OrderNotFound|OrderOutcomeUnknown {
        $resp = $host->http()->get($baseUrl($host).'/v2/orders/by-idempotency/'.rawurlencode($event->idempotencyKey()), [
            'headers' => $authHeaders($host),
        ]);
        if ($resp->status() === 404) {
            return new OrderNotFound('order.not_found', $resp->attemptId(), [$event->idempotencyKey()]);
        }
        $ref = $resp->json('order_id');
        if ($resp->ok() && is_string($ref) && $ref !== '' && $resp->attemptId() !== null) {
            return new OrderAccepted($ref, $resp->attemptId());
        }

        return new OrderOutcomeUnknown('order.reconcile_indeterminate', $resp->attemptId());
    })

    ->onOrderCancel(static function (OrderEvent $event, Host $host) use ($baseUrl, $authHeaders): OrderCancellationAccepted|OrderCancellationDenied {
        $ref = $event->externalReference();
        if ($ref === null) {
            return new OrderCancellationDenied('order.external_reference_required');
        }
        $resp = $host->http()->post($baseUrl($host).'/v2/orders/'.rawurlencode($ref).'/cancel', [
            'headers' => $authHeaders($host),
            'idempotency_step' => 'cancel_order',
            'json' => ['reason' => $event->cancellation()['reason'] ?? 'pharmacy_requested'],
        ]);
        if ($resp->ok() && $resp->attemptId() !== null) {
            return new OrderCancellationAccepted($ref, $resp->attemptId());
        }

        return new OrderCancellationDenied(SafeErrorBuilder::mapVendorError($resp->status(), $resp->json('error_code')), $ref, $resp->attemptId());
    })

    ->onWebhookAuthenticate(static function (WebhookEvent $event, Host $host): WebhookAuthenticated {
        $signature = $event->header('X-Reference-Signature') ?? '';
        if ($signature === '') {
            return new WebhookAuthenticated(false, 'webhook.signature_missing');
        }
        $valid = $host->crypto()->verifyHmac(
            keyField: 'webhook_signing_secret',
            payload: $event->rawBody(),
            signature: $signature,
            algorithm: 'sha256',
            encoding: 'hex',
            prefix: 'sha256=',
            endpointKey: $event->endpointKey(),
        );

        return new WebhookAuthenticated($valid, $valid ? 'webhook.authenticated' : 'webhook.signature_invalid');
    })

    // Encrypted webhook decryption (AES-256-GCM or compact JWE) via Host Crypto Service (keys never enter container!)
    ->onWebhook(static function (WebhookEvent $event, Host $host) use ($normalizeStatus): Result {
        if (! $event->authenticatedReceipt()) {
            return Result::v2('validation_rejection', 'webhook.unauthenticated_receipt');
        }
        $plaintext = $event->decryptedBody();
        if ($plaintext === null) {
            $raw = trim($event->rawBody());
            if ($raw === '') {
                return Result::v2('validation_rejection', 'webhook.empty_body');
            }
            if (substr_count($raw, '.') === 4 && ! str_starts_with($raw, '{')) {
                $plaintext = $host->crypto()->jweDecrypt('webhook_decryption_key', $raw, ['endpoint_key' => $event->endpointKey()]);
            } else {
                $envelope = json_decode($raw, true);
                if (! is_array($envelope)) {
                    return Result::v2('validation_rejection', 'webhook.malformed_json');
                }
                if (($envelope['encrypted'] ?? false) === true && is_string($envelope['ciphertext'] ?? null)) {
                    $plaintext = $host->crypto()->decrypt(
                        keyField: 'webhook_decryption_key',
                        ciphertext: $envelope['ciphertext'],
                        algorithm: (string) ($envelope['algorithm'] ?? 'aes-256-gcm'),
                        options: [
                            'iv' => $envelope['iv'] ?? '',
                            'tag' => $envelope['tag'] ?? '',
                            'encoding' => $envelope['encoding'] ?? 'base64',
                            'endpoint_key' => $event->endpointKey(),
                        ],
                    );
                } else {
                    $plaintext = $raw;
                }
            }
        }
        $payload = json_decode($plaintext, true);
        if (! is_array($payload) || ! is_string($payload['order_id'] ?? null) || $payload['order_id'] === '') {
            return Result::v2('validation_rejection', 'webhook.invalid_payload');
        }
        $orderRef = $payload['order_id'];
        $eventId = isset($payload['event_id']) && is_string($payload['event_id']) ? $payload['event_id'] : null;
        $occurredAt = isset($payload['occurred_at']) && is_string($payload['occurred_at']) ? $payload['occurred_at'] : null;
        $eventType = (string) ($payload['event_type'] ?? 'status_update');

        if ($eventType === 'cancelled') {
            $host->emit(new OrderCancelledByPos($orderRef, 'order.cancelled_by_pos', $event->receiptHandle(), null, $eventId, null, $occurredAt));
        } elseif ($eventType === 'rejected') {
            $host->emit(new OrderRejectedByPos($orderRef, 'order.rejected_by_pos', $event->receiptHandle(), null, $eventId, null, $occurredAt));
        } elseif ($eventType === 'hold') {
            $host->emit(new OrderHoldReported($orderRef, 'hold.clinical_review', (bool) ($payload['active'] ?? true), $event->receiptHandle(), null, $eventId, $occurredAt));
        } else {
            if (is_string($payload['status'] ?? null) && $payload['status'] !== '') {
                $host->emit(new OrderStatusUpdated(
                    externalOrderReference: $orderRef,
                    normalizedStatus: $normalizeStatus($payload['status']),
                    vendorStatus: $payload['status'],
                    scope: isset($payload['rx_id']) ? 'prescription' : 'order',
                    prescriptionReference: is_string($payload['rx_id'] ?? null) ? $payload['rx_id'] : null,
                    occurredAt: $occurredAt,
                    receiptHandle: $event->receiptHandle(),
                    eventId: $eventId,
                ));
            }
            if (is_string($payload['tracking_number'] ?? null) && $payload['tracking_number'] !== '') {
                $host->emit(new OrderShipmentUpdated(
                    externalOrderReference: $orderRef,
                    trackingNumber: $payload['tracking_number'],
                    carrier: is_string($payload['carrier'] ?? null) ? $payload['carrier'] : null,
                    status: is_string($payload['status'] ?? null) ? $normalizeStatus($payload['status']) : 'ready',
                    shippedAt: is_string($payload['shipped_at'] ?? null) ? $payload['shipped_at'] : $occurredAt,
                    deliveredAt: is_string($payload['delivered_at'] ?? null) ? $payload['delivered_at'] : null,
                    prescriptionReference: is_string($payload['rx_id'] ?? null) ? $payload['rx_id'] : null,
                    receiptHandle: $event->receiptHandle(),
                    eventId: $eventId,
                ));
            }
        }

        return Result::v2('success', 'webhook.decoded', ['processed' => true, 'event_type' => $eventType]);
    })

    ->onCatalogSync(static function (CatalogSyncEvent $event, Host $host) use ($baseUrl, $authHeaders): CatalogPageSynced {
        $query = ['limit' => $event->limit()];
        if ($event->cursor() !== null) {
            $query['cursor'] = $event->cursor();
        }
        $resp = $host->http()->get($baseUrl($host).'/v2/catalog', ['headers' => $authHeaders($host), 'query' => $query]);
        $items = array_map(static fn (array $item): array => [
            'external_id' => (string) ($item['id'] ?? ''),
            'name' => SafeErrorBuilder::sanitizeText((string) ($item['name'] ?? ''), 120),
            'ndc' => isset($item['ndc']) ? (string) $item['ndc'] : null,
            'active' => (bool) ($item['active'] ?? true),
            'discontinued' => (bool) ($item['discontinued'] ?? false),
            'mapping_values' => ['vendor_product_id' => (string) ($item['id'] ?? '')],
        ], is_array($resp->json('items')) ? $resp->json('items') : []);

        return new CatalogPageSynced(
            items: $items,
            nextCursor: is_string($resp->json('next_cursor')) ? $resp->json('next_cursor') : null,
            hasMore: (bool) $resp->json('has_more', false),
            totalCount: is_int($resp->json('total')) ? $resp->json('total') : null,
            attemptId: $resp->attemptId(),
        );
    })

    ->onCatalogSearch(static function (CatalogSyncEvent $event, Host $host) use ($baseUrl, $authHeaders): CatalogPageSynced {
        $resp = $host->http()->get($baseUrl($host).'/v2/catalog/search', [
            'headers' => $authHeaders($host),
            'query' => ['q' => $event->query() ?? '', 'limit' => $event->limit()],
        ]);
        $items = array_map(static fn (array $item): array => [
            'external_id' => (string) ($item['id'] ?? ''),
            'name' => SafeErrorBuilder::sanitizeText((string) ($item['name'] ?? ''), 120),
            'ndc' => isset($item['ndc']) ? (string) $item['ndc'] : null,
            'mapping_values' => ['vendor_product_id' => (string) ($item['id'] ?? '')],
        ], is_array($resp->json('items')) ? $resp->json('items') : []);

        return new CatalogPageSynced(items: $items, hasMore: false, attemptId: $resp->attemptId());
    })

    ->onEntitySearch(static function (EntitySearchEvent $event, Host $host) use ($baseUrl, $authHeaders): EntityCandidates {
        $kind = $event->entityKind();
        $path = $kind === 'prescriber' ? '/v2/prescribers/search' : '/v2/patients/search';
        $resp = $host->http()->post($baseUrl($host).$path, [
            'headers' => $authHeaders($host),
            'mutating' => false,
            'json' => [
                'query' => $event->query(),
                'filters' => $event->filters(),
                'limit' => $event->limit(),
            ],
        ]);
        $candidates = array_map(static fn (array $row): array => [
            'external_reference' => (string) ($row['id'] ?? ''),
            'display_name' => SafeErrorBuilder::sanitizeText((string) ($row['name'] ?? ''), 120),
            'date_of_birth' => $row['date_of_birth'] ?? null,
            'npi' => $row['npi'] ?? null,
        ], is_array($resp->json('results')) ? $resp->json('results') : []);

        return new EntityCandidates(
            entityKind: $kind,
            candidates: $candidates,
            nextCursor: is_string($resp->json('next_cursor')) ? $resp->json('next_cursor') : null,
            attemptId: $resp->attemptId(),
        );
    })

    ->onEntityCreate(static function (EntitySearchEvent $event, Host $host) use ($baseUrl, $authHeaders): EntityLinked {
        $entity = $event->entity();
        $resp = $host->http()->post($baseUrl($host).'/v2/patients', [
            'headers' => $authHeaders($host),
            'idempotency_step' => 'create_patient',
            'json' => $entity,
        ]);

        return EntityLinked::patient(
            patientHandle: $event->entityHandle() ?? 'patient-unknown',
            externalReference: (string) $resp->json('patient_id', ''),
            attemptId: $resp->attemptId(),
            displaySummary: SafeErrorBuilder::sanitizeText(trim((string) ($entity['first_name'] ?? '').' '.(string) ($entity['last_name'] ?? '')), 80),
        );
    })

    // Tier 1 Declarative UI blocks per canonical slot (safe on PHI surfaces, zero JS/iframe!)
    ->onUiRender(static function (UiRenderEvent $event, Host $host): UiBuilder {
        return UiBuilder::make()->add(UiBuilder::banner(
            tone: 'info',
            title: 'Reference POS v3 Ready',
            body: 'Store '.SafeErrorBuilder::sanitizeText((string) $host->config('store_code', 'unconfigured'), 40).' uses Protocol v2 with encrypted webhooks and zero iframes.',
        ));
    }, 'connection.setup.banner')

    ->onUiRender(static function (UiRenderEvent $event, Host $host): UiBuilder {
        return UiBuilder::make()->add(UiBuilder::card('POS Health Summary', [
            UiBuilder::checklist([
                ['label' => 'Store credentials configured', 'status' => 'pass', 'level' => 'required'],
                ['label' => 'Encrypted webhook decryption ready', 'status' => 'pass', 'level' => 'recommended'],
            ]),
        ]));
    }, 'connection.health.panel')

    ->onUiRender(static function (UiRenderEvent $event): UiBuilder {
        $linkedRef = $event->context()['pos_reference'] ?? null;

        return UiBuilder::make()->add(UiBuilder::card('Reference POS Patient Link', [
            is_string($linkedRef) && $linkedRef !== ''
                ? UiBuilder::keyValueList([['label' => 'POS Patient ID', 'value' => SafeErrorBuilder::sanitizeText($linkedRef, 80), 'copyable' => true]])
                : UiBuilder::entityPicker('pos_patient', 'patient', 'Search Reference POS Patients', ['auto_suggest' => true, 'allow_create' => true]),
        ]));
    }, 'patients.show.pos_mapping')

    ->onUiRender(static function (UiRenderEvent $event): UiBuilder {
        $orderRef = (string) ($event->context()['external_order_reference'] ?? 'Pending');

        return UiBuilder::make()->add(UiBuilder::card('Reference POS Order Fulfillment', [
            UiBuilder::keyValueList([
                ['label' => 'POS Order ID', 'value' => SafeErrorBuilder::sanitizeText($orderRef, 80), 'copyable' => true],
            ]),
        ], footerActions: [
            UiBuilder::actionButton('reference.refresh_status', 'Refresh POS Status', ['variant' => 'outline', 'mode' => 'sync']),
        ]));
    }, 'orders.detail.fulfillment')

    ->onUiRender(static function (UiRenderEvent $event): array {
        $context = $event->context();
        $milestone = (string) ($context['milestone'] ?? 'accepted');
        $allowedMilestones = ['received', 'accepted', 'in_progress', 'ready', 'shipped', 'delivered', 'completed', 'cancelled'];
        if (! in_array($milestone, $allowedMilestones, true)) {
            $milestone = 'accepted';
        }
        $delivered = in_array($milestone, ['delivered', 'completed'], true);
        $shipped = $delivered || $milestone === 'shipped';

        return UiBuilder::senderFulfillment(
            milestoneCode: $milestone,
            trackingPresent: (bool) ($context['tracking_present'] ?? $shipped),
            shipped: $shipped,
            delivered: $delivered,
            carrier: isset($context['carrier']) && is_string($context['carrier']) ? $context['carrier'] : null,
            date: isset($context['date']) && is_string($context['date']) ? $context['date'] : null,
        );
    }, 'sender.order.fulfillment')

    ->onAction(static function (ActionEvent $event, Host $host) use ($baseUrl, $authHeaders, $normalizeStatus): ActionResult {
        $orderRef = (string) ($event->payload()['external_order_reference'] ?? '');
        if ($orderRef === '') {
            return ActionResult::rejected('order.external_reference_required');
        }
        $resp = $host->http()->get($baseUrl($host).'/v2/orders/'.rawurlencode($orderRef), ['headers' => $authHeaders($host)]);
        if (! $resp->ok()) {
            return ActionResult::rejected(SafeErrorBuilder::mapVendorError($resp->status()));
        }
        $vendorStatus = (string) $resp->json('status', 'in_progress');
        $host->emit(new OrderStatusUpdated(
            externalOrderReference: $orderRef,
            normalizedStatus: $normalizeStatus($vendorStatus),
            vendorStatus: $vendorStatus,
            attemptId: $resp->attemptId(),
        ));

        return ActionResult::ok('order.status_refreshed', 'POS order status refreshed.', ['status' => $normalizeStatus($vendorStatus)], reload: true);
    }, 'reference.refresh_status');
