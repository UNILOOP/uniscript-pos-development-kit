<?php

declare(strict_types=1);

$kitRoot = getenv('UNISCRIPT_KIT_ROOT') ?: dirname(__DIR__, 3);
require $kitRoot.'/bootstrap.php';

use UniScript\PosSdk\Testing\TestHost;

$packageDir = dirname(__DIR__);
$assertions = 0;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (! $condition) {
        throw new RuntimeException('v3_reference_test_failed:'.$label);
    }
};

$baseHost = static fn (array $httpFakes = []): TestHost => TestHost::forPackage($packageDir)
    ->withConfig(['store_code' => 'STORE-100', 'region' => 'us-east', 'auto_create_patient' => true, 'timezone' => 'America/New_York'])
    ->withVaultSecrets([
        'api_key' => 'ref-secret-api-key-99999',
        'webhook_signing_secret' => 'ref-hmac-signing-secret-12345',
        'webhook_decryption_key' => '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
    ])
    ->fakeHttp($httpFakes);

// 1. Automated Manifest v3 boot/contract smoke suite passes in-process (zero Docker!)
$smoke = $baseHost()->smokeCertify();
$check($smoke['smoke_certified'] === true && count($smoke['checks']) >= 6, 'smoke_certify_passes');

// 2. Connection test (healthy + unhealthy)
$host = $baseHost([
    'GET https://sandbox.reference-pos.example/v2/stores/STORE-100/ping' => TestHost::jsonResponse(['active' => true]),
]);
$host->dispatch('connection.test')
    ->assertSucceeded()
    ->assertOutcomeEmitted('connection.verified', static fn (array $p): bool => ($p['verified'] ?? false) === true);
$host->assertHttpSent('GET', 'https://sandbox.reference-pos.example/v2/stores/STORE-100/ping', static fn (array $call): bool => ($call['hydrated_headers']['Authorization'] ?? '') === 'Bearer ref-secret-api-key-99999');
$assertions += 2;

$unhealthyHost = $baseHost([
    'GET https://sandbox.reference-pos.example/v2/stores/STORE-100/ping' => TestHost::jsonResponse(['error_code' => 'unauthorized'], 401),
]);
$unhealthyHost->dispatch('connection.test')
    ->assertKind('permanent_failure')
    ->assertReasonCode('vendor.authentication_failed')
    ->assertOutcomeEmitted('connection.unhealthy');
$assertions++;

// 3. Multi-step patient creation + order submission + inline document placeholder + UI projection
$submitHost = $baseHost([
    'POST https://sandbox.reference-pos.example/v2/patients' => TestHost::jsonResponse(['patient_id' => 'PAT-777'], 201),
    'POST https://sandbox.reference-pos.example/v2/orders' => TestHost::jsonResponse(['order_id' => 'ORD-9001', 'prescriptions' => ['line-1' => 'RX-501']], 201),
])->withDocuments(['doc-rx-1' => '%PDF-1.4 synthetic rx']);

$submitResult = $submitHost->dispatch('order.submit', [
    'order' => [
        'order_id' => 'ord-uuid-1',
        'patient' => ['patient_handle' => 'pat-uuid-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'date_of_birth' => '1985-12-10'],
        'medications' => [['line_key' => 'line-1', 'quantity' => 30, 'directions' => 'Take 1 daily', 'mapping' => ['vendor_product_id' => 'PROD-100']]],
        'documents' => [['doc_handle' => 'doc-rx-1', 'filename' => 'rx.pdf']],
    ],
]);
$submitResult
    ->assertKind('remote_acceptance')
    ->assertOutcomeEmitted('entity.linked', static fn (array $p): bool => $p['entity_kind'] === 'patient' && $p['external_reference'] === 'PAT-777')
    ->assertOutcomeEmitted('order.accepted', static fn (array $p): bool => $p['external_order_reference'] === 'ORD-9001' && ($p['prescription_references']['line-1'] ?? null) === 'RX-501' && $p['transmitted_documents'] === ['doc-rx-1'])
    ->assertOutcomeEmitted('ui.projections');
$submitHost->assertHttpCount(2);
$submitHost->assertHttpSent('POST', 'https://sandbox.reference-pos.example/v2/orders', static fn (array $call): bool => ($call['hydrated_body']['patient_id'] ?? null) === 'PAT-777' && ($call['hydrated_body']['documents'][0]['content_base64'] ?? null) === base64_encode('%PDF-1.4 synthetic rx'));
$assertions += 3;

// 4. Repeat order reuses existing patient pos_reference_handle (skips patient creation -> 1 HTTP call!)
$repeatHost = $baseHost([
    'POST https://sandbox.reference-pos.example/v2/orders' => TestHost::jsonResponse(['order_id' => 'ORD-9002'], 201),
]);
$repeatHost->dispatch('order.submit', [
    'order' => [
        'order_id' => 'ord-uuid-2',
        'patient' => ['patient_handle' => 'pat-uuid-1', 'pos_reference_handle' => 'PAT-777', 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
        'medications' => [['line_key' => 'line-1', 'quantity' => 30, 'mapping' => ['vendor_product_id' => 'PROD-100']]],
    ],
])->assertKind('remote_acceptance')->assertNoOutcomeEmitted('entity.linked');
$repeatHost->assertHttpCount(1);
$assertions += 2;

// 5. Encrypted AES-256-GCM webhook decryption + HMAC signature authentication (keys NEVER enter package!)
$webhookHost = $baseHost();
$webhookResult = $webhookHost->simulateWebhook(
    method: 'POST',
    headers: ['Content-Type' => 'application/json'],
    query: [],
    body: [
        'event_id' => 'evt-100',
        'event_type' => 'status_update',
        'order_id' => 'ORD-9001',
        'rx_id' => 'RX-501',
        'status' => 'Shipped',
        'tracking_number' => '1Z999AA10123456784',
        'carrier' => 'UPS',
        'occurred_at' => '2026-12-19T10:00:00Z',
    ],
    options: [
        'endpoint_key' => 'order_updates',
        'authenticate' => true,
        'encrypt' => ['algorithm' => 'aes-256-gcm', 'key_field' => 'webhook_decryption_key'],
        'sign_hmac' => ['key_field' => 'webhook_signing_secret', 'header' => 'X-Reference-Signature', 'algorithm' => 'sha256', 'encoding' => 'hex', 'prefix' => 'sha256='],
    ],
);
$webhookResult
    ->assertSucceeded()
    ->assertOutcomeEmitted('order.status_updated', static fn (array $p): bool => $p['external_order_reference'] === 'ORD-9001' && $p['normalized_status'] === 'ready' && $p['scope'] === 'prescription' && $p['prescription_reference'] === 'RX-501')
    ->assertOutcomeEmitted('order.shipment_updated', static fn (array $p): bool => $p['tracking_number'] === '1Z999AA10123456784' && $p['carrier'] === 'UPS');
$assertions += 2;

// 6. Unauthenticated webhook fails closed
$webhookHost->simulateWebhook('POST', [], [], ['order_id' => 'ORD-9001', 'status' => 'Delivered'], ['authenticated_receipt' => false])
    ->assertKind('validation_rejection')
    ->assertNoOutcomeEmitted('order.status_updated');
$assertions++;

// 7. Catalog sync (paginated) & live search
$catHost = $baseHost([
    'GET https://sandbox.reference-pos.example/v2/catalog*' => TestHost::jsonResponse([
        'items' => [['id' => 'PROD-100', 'name' => 'Amoxicillin 500mg', 'ndc' => '00093-3109-05', 'active' => true]],
        'next_cursor' => 'cur-2',
        'has_more' => true,
        'total' => 25,
    ]),
    'GET https://sandbox.reference-pos.example/v2/catalog/search*' => TestHost::jsonResponse([
        'items' => [['id' => 'PROD-200', 'name' => 'Saline 0.9%', 'ndc' => '00409-4888-10']],
    ]),
]);
$catHost->dispatch('catalog.sync', ['limit' => 50])
    ->assertSucceeded()
    ->assertOutcomeEmitted('catalog.page_synced', static fn (array $p): bool => count($p['items']) === 1 && $p['next_cursor'] === 'cur-2' && $p['has_more'] === true);
$catHost->dispatch('catalog.search', ['query' => 'Saline'])
    ->assertSucceeded()
    ->assertOutcomeEmitted('catalog.page_synced', static fn (array $p): bool => ($p['items'][0]['external_id'] ?? null) === 'PROD-200');
$assertions += 2;

// 8. Patient search & manual create/link
$entityHost = $baseHost([
    'POST https://sandbox.reference-pos.example/v2/patients/search' => TestHost::jsonResponse([
        'results' => [['id' => 'PAT-777', 'name' => 'Ada Lovelace', 'date_of_birth' => '1985-12-10']],
    ]),
    'POST https://sandbox.reference-pos.example/v2/patients' => TestHost::jsonResponse(['patient_id' => 'PAT-888'], 201),
]);
$entityHost->dispatch('entity.search', ['entity_kind' => 'patient', 'query' => 'Lovelace'])
    ->assertSucceeded()
    ->assertOutcomeEmitted('entity.candidates', static fn (array $p): bool => ($p['candidates'][0]['external_reference'] ?? null) === 'PAT-777');
$entityHost->dispatch('entity.create', ['entity_kind' => 'patient', 'entity_handle' => 'pat-uuid-2', 'entity' => ['first_name' => 'Grace', 'last_name' => 'Hopper']])
    ->assertSucceeded()
    ->assertOutcomeEmitted('entity.linked', static fn (array $p): bool => $p['external_reference'] === 'PAT-888');
$assertions += 2;

// 9. Tier 1 declarative UI blocks (single & batched multi-slot render, plus strict structured allowlist for sender.order.fulfillment!)
$uiHost = $baseHost();
$batchedUi = $uiHost->dispatch('ui.render', ['context' => ['external_order_reference' => 'ORD-9001', 'milestone' => 'completed', 'carrier' => 'UPS', 'date' => '2026-12-19']], [
    'slots' => ['connection.setup.banner', 'patients.show.pos_mapping', 'orders.detail.fulfillment', 'sender.order.fulfillment'],
]);
$batchedUi->assertSucceeded()->assertOutcomeEmitted('ui.blocks', static function (array $p): bool {
    $sender = $p['slots']['sender.order.fulfillment'] ?? null;

    return isset($p['slots']['connection.setup.banner'], $p['slots']['patients.show.pos_mapping'], $p['slots']['orders.detail.fulfillment'])
        && is_array($sender)
        && ($sender['milestone_code'] ?? null) === 'completed'
        && ($sender['tracking_present'] ?? null) === true
        && ($sender['shipped'] ?? null) === true
        && ($sender['delivered'] ?? null) === true
        && ($sender['carrier'] ?? null) === 'UPS'
        && ($sender['date'] ?? null) === '2026-12-19'
        && ! isset($sender['type']);
});
$assertions++;

// 10. Custom action `reference.refresh_status`
$actionHost = $baseHost([
    'GET https://sandbox.reference-pos.example/v2/orders/ORD-9001' => TestHost::jsonResponse(['order_id' => 'ORD-9001', 'status' => 'Delivered']),
]);
$actionHost->dispatch('action.invoke', ['payload' => ['external_order_reference' => 'ORD-9001']], ['action_key' => 'reference.refresh_status'])
    ->assertSucceeded()
    ->assertOutcomeEmitted('order.status_updated', static fn (array $p): bool => $p['normalized_status'] === 'completed')
    ->assertOutcomeEmitted('action.result', static fn (array $p): bool => $p['reload'] === true);
$assertions++;

// 11. Optional package-generated cover sheet PDF via $host->documents()->renderStructuredPdf() + PdfDocumentBuilder
$coverHost = TestHost::forPackage($packageDir)
    ->withConfig(['store_code' => 'STORE-100', 'region' => 'us-east', 'auto_create_patient' => true, 'include_cover_sheet' => true, 'timezone' => 'America/New_York'])
    ->withVaultSecrets([
        'api_key' => 'ref-secret-api-key-99999',
        'webhook_signing_secret' => 'ref-hmac-signing-secret-12345',
        'webhook_decryption_key' => '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
    ])
    ->fakeHttp([
        'POST https://sandbox.reference-pos.example/v2/orders' => TestHost::jsonResponse(['order_id' => 'ORD-9003'], 201),
    ]);

$coverResult = $coverHost->dispatch('order.submit', [
    'order' => [
        'order_id' => 'ord-uuid-cover-1',
        'patient' => ['patient_handle' => 'pat-uuid-1', 'pos_reference_handle' => 'PAT-777', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'date_of_birth' => '1985-12-10'],
        'medications' => [['line_key' => 'line-1', 'quantity' => 30, 'directions' => 'Take 1 daily', 'mapping' => ['vendor_product_id' => 'PROD-100']]],
    ],
]);
$coverAccepted = $coverResult->firstOutcome('order.accepted');
$coverHandle = is_array($coverAccepted) ? ($coverAccepted['transmitted_documents'][0] ?? '') : '';
$coverBytes = $coverHandle !== '' ? $coverHost->documentContents($coverHandle) : null;
$check(
    is_string($coverHandle)
    && str_starts_with($coverHandle, 'order-attachment:')
    && is_string($coverBytes)
    && str_starts_with($coverBytes, '%PDF-1.4')
    && str_contains($coverBytes, 'Reference POS Order Cover Sheet')
    && str_contains($coverBytes, '%%EOF'),
    'v3_reference_renders_and_transmits_cover_sheet_pdf',
);
$coverHost->assertHttpSent('POST', 'https://sandbox.reference-pos.example/v2/orders', static function (array $call) use ($coverHandle, $coverBytes): bool {
    $doc = $call['hydrated_body']['documents'][0] ?? null;

    return is_array($doc)
        && ($doc['filename'] ?? null) === 'order-cover-sheet.pdf'
        && ($doc['content_base64'] ?? null) === base64_encode((string) $coverBytes)
        && in_array($coverHandle, $call['document_handles'] ?? [], true);
});
$assertions++;

echo json_encode(['result' => 'passed', 'assertions' => $assertions], JSON_THROW_ON_ERROR)."\n";
