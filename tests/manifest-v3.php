<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use UniScript\Integration\Archive;
use UniScript\Integration\ConfigurationSchema;
use UniScript\Integration\Invocation;
use UniScript\Integration\Manifest;
use UniScript\Integration\PayloadLimits;
use UniScript\Integration\Platform;
use UniScript\Integration\Process;
use UniScript\Integration\Result;
use UniScript\Integration\Runtime;
use UniScript\Integration\ScopedServices;
use UniScript\Integration\Services;
use UniScript\Integration\StaticUi;

$assertions = 0;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (! $condition) {
        throw new RuntimeException('manifest_v3_failed:'.$label);
    }
};
$reject = static function (callable $operation, string $label) use ($check): void {
    try {
        $operation();
    } catch (Throwable) {
        $check(true, $label);

        return;
    }
    $check(false, 'expected_rejection:'.$label);
};

$root = sys_get_temp_dir().'/kit-manifest-v3-'.bin2hex(random_bytes(6));
mkdir($root, 0700, true);

try {
    // 1. Valid Manifest v3 reference package reads cleanly without composer.json/composer.lock
    $refRoot = dirname(__DIR__).'/examples/v3-reference';
    $refManifest = Manifest::read($refRoot);
    $check(Manifest::isV3($refManifest) && $refManifest['protocol_version'] === '2' && $refManifest['sdk_version'] === '^2.0', 'v3_reference_manifest_valid');

    // Copy reference package to scratch dir for mutation tests
    $pkg = $root.'/pkg';
    mkdir($pkg.'/src', 0700, true);
    copy($refRoot.'/manifest.json', $pkg.'/manifest.json');
    copy($refRoot.'/src/Package.php', $pkg.'/src/Package.php');
    $baseManifest = json_decode((string) file_get_contents($pkg.'/manifest.json'), true, 32, JSON_THROW_ON_ERROR);
    $writeManifest = static function (array $data) use ($pkg): void {
        file_put_contents($pkg.'/manifest.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    };

    // 2. Ambiguous manifest (both manifest.json and integration.json) rejected
    file_put_contents($pkg.'/integration.json', '{}');
    $reject(static fn () => Manifest::read($pkg), 'ambiguous_manifest_rejected');
    unlink($pkg.'/integration.json');

    $probe = [
        'strategy' => 'authenticated_http', 'method' => 'GET',
        'origins' => ['sandbox' => 'https://sandbox.reference-pos.example'],
        'path' => '/orders/details', 'query' => ['id' => 'CHECK-{connection_id}'],
        'header' => 'X-Api-Key', 'credential' => 'api_key',
        'accepted_responses' => [['status' => 404, 'json_field' => 'message', 'body_equals' => 'Order missing.']],
    ];
    $writeManifest([...$baseManifest, 'connection_verification' => $probe]);
    $check(Manifest::read($pkg)['connection_verification'] === $probe, 'authenticated_get_policy');
    foreach ([
        ['method' => 'POST'], ['path' => '/orders/../public'], ['credential' => 'unknown'],
        ['origins' => ['sandbox' => 'https://unknown.example']], ['unexpected' => true],
        ['accepted_responses' => [['status' => 404]]],
        ['accepted_responses' => [['status' => 401, 'body_equals' => 'Unauthorized']]],
        ['accepted_responses' => [['status' => 403, 'body_equals' => 'Forbidden']]],
        ['accepted_responses' => [['status' => 500, 'body_equals' => 'Unavailable']]],
    ] as $invalid) {
        $writeManifest([...$baseManifest, 'connection_verification' => [...$probe, ...$invalid]]);
        $reject(static fn () => Manifest::read($pkg), 'invalid_authenticated_get_policy');
    }

    $rules = ['require_order_mapping' => true, 'mapping_any_of' => ['vendor_product_id'], 'checks' => ['medication.quantity' => 'positive']];
    $writeManifest([...$baseManifest, 'order_requirements' => $rules]);
    $check(Manifest::read($pkg)['order_requirements'] === $rules, 'allows_declared_order_requirements');
    foreach ([['quantity_unit_field' => 'missing'], ['max_lines' => 101], ['checks' => ['patient.*' => 'required']], ['checks' => ['patient.phone' => 'callback']]] as $invalid) {
        $writeManifest([...$baseManifest, 'order_requirements' => $invalid]);
        $reject(static fn () => Manifest::read($pkg), 'rejects_invalid_order_requirements');
    }

    $withPattern = $baseManifest;
    $withPattern['configuration_schema']['properties']['store_code']['pattern'] = '^STORE-[0-9]{3}$';
    $writeManifest($withPattern);
    $schema = json_decode(json_encode(Manifest::read($pkg)['configuration_schema'], JSON_THROW_ON_ERROR));
    ConfigurationSchema::validateValues($schema, ['store_code' => 'STORE-123', 'region' => 'us-east'], false, true);
    $reject(static fn () => ConfigurationSchema::validateValues($schema, ['store_code' => 'STORE-XYZ', 'region' => 'us-east'], false, true), 'pattern_enforced');
    foreach (['.*', '^[$', '^foo~bar$', '^'.str_repeat('a', 255).'$'] as $pattern) {
        $withPattern['configuration_schema']['properties']['store_code']['pattern'] = $pattern;
        $writeManifest($withPattern);
        $reject(static fn () => Manifest::read($pkg), 'invalid_pattern_rejected');
    }
    foreach ([[], null, ['invocation_bytes' => 2048], ['max_envelope_bytes' => 1023], ['max_response_bytes' => 12582913], ['max_response_bytes' => '2048']] as $limits) {
        $writeManifest([...$baseManifest, 'limits' => $limits]);
        $reject(static fn () => Manifest::read($pkg), 'invalid_v3_limits_rejected');
    }
    $id = $baseManifest['package_id'];
    $writeManifest([...$baseManifest, 'limits' => ['max_envelope_bytes' => 12582912, 'max_response_bytes' => 1024]]);
    Manifest::read($pkg);
    $check(PayloadLimits::forPackage($id) === 12582912 && PayloadLimits::responseForPackage($id) === 1024, 'v3_limits_are_independent');
    $writeManifest([...$baseManifest, 'limits' => new stdClass]);
    Manifest::read($pkg);
    $check(PayloadLimits::forPackage($id) === 1048576 && PayloadLimits::responseForPackage($id) === 1048576, 'empty_limits_reset_release_overrides');

    // 3. Egress origin allowlist validation matching host PackageEgressPolicy (exact HTTPS origins, https://*.domain.tld, optional port, config_base_url_field)
    $goodEgress = $baseManifest;
    $goodEgress['egress'] = [
        'sandbox' => ['https://sandbox.vendor.example', 'https://*.lifefile.net:8443'],
        'production' => ['https://api.vendor.example'],
        'allow_connection_configured_origin' => true,
        'config_base_url_field' => 'pharmacy_api_url',
    ];
    $writeManifest($goodEgress);
    $readEgress = Manifest::read($pkg)['egress'];
    $check($readEgress['allow_connection_configured_origin'] === true && $readEgress['config_base_url_field'] === 'pharmacy_api_url', 'valid_egress_accepted');

    // config_base_url_field requires allow_connection_configured_origin: true
    $badConfigField = $baseManifest;
    $badConfigField['egress'] = ['sandbox' => ['https://sandbox.vendor.example'], 'allow_connection_configured_origin' => false, 'config_base_url_field' => 'base_url'];
    $writeManifest($badConfigField);
    $reject(static fn () => Manifest::read($pkg), 'egress_config_base_url_without_flag_rejected');

    // Duplicate canonical origins rejected (case + default :443)
    $dupEgress = $baseManifest;
    $dupEgress['egress'] = ['production' => ['https://api.vendor.example', 'https://API.VENDOR.EXAMPLE:443']];
    $writeManifest($dupEgress);
    $reject(static fn () => Manifest::read($pkg), 'egress_duplicate_canonical_rejected');

    foreach ([
        'api.vendor.example',
        'http://api.vendor.example',
        'https://127.0.0.1',
        'https://169.254.169.254',
        'https://localhost',
        'https://api.localhost',
        'https://db.internal',
        'https://printer.local',
        'https://*.com',
        'https://*.co.uk',
        'https://*',
        'https://api.vendor.example/v1',
        'https://user@api.vendor.example',
        'https://api.vendor.example?x=1',
        'https://api.vendor.example#frag',
    ] as $badOrigin) {
        $bad = $baseManifest;
        $bad['egress'] = ['production' => [$badOrigin]];
        $writeManifest($bad);
        $reject(static fn () => Manifest::read($pkg), 'bad_egress_rejected:'.$badOrigin);
    }

    // 3b. Manifest v3 `documents` block validation matching host PackageDocumentService / PackageManifestV3Validator
    $goodDocuments = $baseManifest;
    $goodDocuments['documents'] = [
        'prescription_pdf' => 'required',
        'allow_package_pdf_generation' => true,
        'allowed_document_roles' => ['prescription_pdf', 'order_cover_sheet', 'fulfillment_packet', 'packing_slip'],
        'max_documents_per_order' => 4,
    ];
    $writeManifest($goodDocuments);
    $readDocuments = Manifest::read($pkg)['documents'];
    $check(
        $readDocuments['prescription_pdf'] === 'required'
        && $readDocuments['allow_package_pdf_generation'] === true
        && count($readDocuments['allowed_document_roles']) === 4
        && $readDocuments['max_documents_per_order'] === 4,
        'valid_documents_block_accepted',
    );

    $minimalDocs = $baseManifest;
    $minimalDocs['documents'] = [
        'prescription_pdf' => 'none',
        'allow_package_pdf_generation' => false,
        'allowed_document_roles' => [],
        'max_documents_per_order' => 1,
    ];
    $writeManifest($minimalDocs);
    $check(Manifest::read($pkg)['documents']['prescription_pdf'] === 'none', 'minimal_documents_block_accepted');

    $emptyDocsObj = $baseManifest;
    $emptyDocsObj['documents'] = new stdClass;
    $writeManifest($emptyDocsObj);
    $check(Manifest::read($pkg)['documents'] === [], 'empty_documents_object_accepted');

    foreach ([
        'documents_array_not_object' => ['order_cover_sheet'],
        'documents_unknown_key' => ['prescription_pdf' => 'optional', 'extra_key' => true],
        'documents_invalid_prescription_mode' => ['prescription_pdf' => 'always'],
        'documents_non_bool_generation' => ['allow_package_pdf_generation' => 'yes'],
        'documents_roles_when_generation_false' => ['allow_package_pdf_generation' => false, 'allowed_document_roles' => ['order_cover_sheet']],
        'documents_roles_when_generation_omitted' => ['allowed_document_roles' => ['order_cover_sheet']],
        'documents_invalid_role' => ['allow_package_pdf_generation' => true, 'allowed_document_roles' => ['invoice_pdf']],
        'documents_duplicate_role' => ['allow_package_pdf_generation' => true, 'allowed_document_roles' => ['order_cover_sheet', 'order_cover_sheet']],
        'documents_max_zero' => ['max_documents_per_order' => 0],
        'documents_max_over_4' => ['max_documents_per_order' => 5],
        'documents_max_string' => ['max_documents_per_order' => '2'],
    ] as $label => $badDocs) {
        $bad = $baseManifest;
        $bad['documents'] = $badDocs;
        $writeManifest($bad);
        $reject(static fn () => Manifest::read($pkg), $label);
    }
    $writeManifest($baseManifest);

    // 4. Enriched x_ui validation: BiDi spoofing, HTML tags, invalid widgets, unsafe anchors rejected
    $badBidi = $baseManifest;
    $badBidi['display_name'] = "Safe\u{202E}Spoof";
    $writeManifest($badBidi);
    $reject(static fn () => Manifest::read($pkg), 'bidi_display_name_rejected');

    $badWidget = $baseManifest;
    $badWidget['configuration_schema']['properties']['store_code']['x_ui']['widget'] = 'raw_html';
    $writeManifest($badWidget);
    $reject(static fn () => Manifest::read($pkg), 'invalid_x_ui_widget_rejected');

    $badAnchor = $baseManifest;
    $badAnchor['configuration_schema']['notices'][0]['anchor'] = 'javascript:alert(1)';
    $writeManifest($badAnchor);
    $reject(static fn () => Manifest::read($pkg), 'unsafe_notice_anchor_rejected');

    $goodAnchor = $baseManifest;
    $goodAnchor['configuration_schema']['notices'][0]['anchor'] = '#webhook-setup';
    $writeManifest($goodAnchor);
    $check(Manifest::read($pkg)['manifest_version'] === 3, 'safe_notice_anchor_accepted');

    $badSuggestedAction = $baseManifest;
    $badSuggestedAction['configuration_schema']['error_guidance']['vendor.authentication_failed']['suggested_action'] = 'Update Credentials';
    $writeManifest($badSuggestedAction);
    $reject(static fn () => Manifest::read($pkg), 'prose_suggested_action_rejected');

    $badCredCopyable = $baseManifest;
    $badCredCopyable['credential_schema']['properties']['api_key']['x_ui'] = ['copyable' => true];
    $writeManifest($badCredCopyable);
    $reject(static fn () => Manifest::read($pkg), 'credential_copyable_rejected');

    // 5. Host-owned vault invariant: mapping & sender_override schemas cannot contain secrets or credential names
    $badMapping = $baseManifest;
    $badMapping['resource_schemas']['order_mapping']['properties']['api_key'] = ['type' => 'string'];
    $writeManifest($badMapping);
    $reject(static fn () => Manifest::read($pkg), 'credential_name_in_mapping_rejected');

    $badOverride = $baseManifest;
    $badOverride['sender_override_schema'] = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['vendor_secret'],
        'properties' => ['vendor_secret' => ['type' => 'string']],
    ];
    $writeManifest($badOverride);
    $reject(static fn () => Manifest::read($pkg), 'secret_in_sender_override_rejected');

    $goodOverride = $baseManifest;
    $goodOverride['sender_override_schema'] = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['practice_id'],
        'properties' => ['practice_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 40]],
    ];
    $writeManifest($goodOverride);
    $check(Manifest::read($pkg)['sender_override_schema']['required'] === ['practice_id'], 'non_secret_sender_override_accepted');

    // 6. Tier 2 static-v2 UI strictly forbidden on PHI/Patient/Prescriber/Order/Sender slots
    mkdir($pkg.'/ui', 0700, true);
    file_put_contents($pkg.'/ui/index.html', '<!doctype html><html><body>OK</body></html>');
    foreach (['orders.detail.fulfillment', 'patients.show.pos_mapping', 'prescribers.show.pos_mapping', 'sender.order.fulfillment', 'shipping.order.panel'] as $phiSlot) {
        $badUi = $baseManifest;
        $badUi['ui'] = ['profile' => 'static-v2', 'entrypoint' => 'ui/index.html', 'slots' => [$phiSlot]];
        $writeManifest($badUi);
        $reject(static fn () => Manifest::read($pkg), 'tier2_phi_slot_rejected:'.$phiSlot);
    }
    $goodTier2 = $baseManifest;
    $goodTier2['ui'] = [
        'profile' => 'static-v2',
        'entrypoint' => 'ui/index.html',
        'slots' => ['orders.detail.fulfillment'],
        'static_slots' => ['connection.setup.config', 'catalog.item.mapping'],
    ];
    $writeManifest($goodTier2);
    $uiInfo = StaticUi::inspect($pkg, Manifest::read($pkg));
    $check(strlen($uiInfo['sha256']) === 64 && isset($uiInfo['files']['index.html']), 'tier2_clean_zero_phi_slots_accepted');
    unlink($pkg.'/ui/index.html');
    rmdir($pkg.'/ui');
    $writeManifest($baseManifest);

    // 7. Archive v3 packing & unpack without composer.lock / composer.json, AND with lightweight zero-dep composer.json
    $zipPath = $root.'/v3.zip';
    $packOut = json_decode(Process::run([PHP_BINARY, dirname(__DIR__).'/bin/package.php', $pkg, $zipPath], 30), true, 32, JSON_THROW_ON_ERROR);
    $check($packOut['manifest_version'] === 3 && $packOut['file_count'] === 2, 'v3_packed_minimal_2_runtime_files');
    $unpacked = Archive::unpack($zipPath, $root.'/unpacked-1', $packOut['source_sha256']);
    $check($unpacked['package_id'] === 'uniscript/v3-reference-pos', 'v3_archive_unpack_without_composer_lock');

    // Add zero-dependency composer.json (still no composer.lock required!)
    file_put_contents($pkg.'/composer.json', json_encode(['name' => 'uniscript/v3-reference-pos', 'type' => 'library', 'require' => ['php' => '^8.4']], JSON_THROW_ON_ERROR));
    $zipWithComposer = $root.'/v3-composer.zip';
    $packComposer = json_decode(Process::run([PHP_BINARY, dirname(__DIR__).'/bin/package.php', $pkg, $zipWithComposer], 30), true, 32, JSON_THROW_ON_ERROR);
    $check(Archive::unpack($zipWithComposer, $root.'/unpacked-2', $packComposer['source_sha256'])['manifest_version'] === 3, 'v3_archive_unpack_with_lightweight_composer_json');

    // Third-party dependency in v3 composer.json still rejected!
    file_put_contents($pkg.'/composer.json', json_encode(['name' => 'uniscript/v3-reference-pos', 'type' => 'library', 'require' => ['php' => '^8.4', 'guzzlehttp/guzzle' => '^7.0']], JSON_THROW_ON_ERROR));
    $zipBadDep = $root.'/v3-bad-dep.zip';
    $packBadDep = json_decode(Process::run([PHP_BINARY, dirname(__DIR__).'/bin/package.php', $pkg, $zipBadDep], 30), true, 32, JSON_THROW_ON_ERROR);
    $reject(static fn () => Archive::unpack($zipBadDep, $root.'/unpacked-bad', $packBadDep['source_sha256']), 'v3_third_party_dep_rejected');
    unlink($pkg.'/composer.json');

    // 8. Protocol v2 Invocation, Result, and ScopedServices validation
    $v2Env = [
        'protocol_version' => '2',
        'invocation_id' => 'inv-v2-1',
        'command_id' => 'cmd-1',
        'attempt_id' => 'att-1',
        'correlation_id' => 'corr-1',
        'package_id' => 'uniscript/v3-reference-pos',
        'execution_revision' => 'rev-v2',
        'connection_id' => 'conn-1',
        'organization_id' => 'org-1',
        'location_id' => 'loc-1',
        'environment' => 'sandbox',
        'actor_id' => 'actor-1',
        'event' => 'package.describe',
        'schema_version' => '2',
        'routing_revision' => '1',
        'configuration_revision' => '1',
        'mapping_revision' => '1',
        'credential_revision' => '1',
        'idempotency_key' => 'idem-1',
        'deadline' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        'request_budget' => 5,
        'input' => [],
        'service_grant' => 'grant-1',
    ];
    $inv = Invocation::fromArray($v2Env);
    $check($inv->isV2() && $inv->event() === 'package.describe' && $inv->operation() === 'package.describe', 'v2_invocation_event_only_accepted');
    $reject(static fn () => Invocation::fromArray([...$v2Env, 'operation' => 'order.submit']), 'v2_event_operation_mismatch_rejected');
    $reject(static fn () => Invocation::fromArray(array_diff_key($v2Env, ['event' => true])), 'v2_missing_event_and_operation_rejected');

    $v2Result = Result::v2('remote_acceptance', 'order.accepted', ['external_order_reference' => 'ORD-1'], [], [], [['type' => 'order.accepted', 'payload' => ['external_order_reference' => 'ORD-1']]]);
    $roundTrip = Result::fromArray($v2Result->jsonSerialize());
    $check($roundTrip->protocolVersion === '2' && count($roundTrip->outcomes) === 1, 'v2_result_outcomes_roundtrip');
    $reject(static fn () => new Result('success', 'test.ok', [], [], [], 1048576, '1', [['type' => 'order.accepted', 'payload' => []]]), 'v1_result_cannot_carry_outcomes');

    $svcInv = Invocation::fromArray([...$v2Env, 'request_budget' => 25]);
    $seenServices = [];
    $scoped = new ScopedServices($svcInv, static function (array $req) use (&$seenServices): array {
        $seenServices[] = $req['service'].'.'.$req['action'];

        return ['ok' => true];
    });
    foreach (ScopedServices::V2_SERVICES as $svcAction) {
        [$s, $a] = explode('.', $svcAction, 2);
        $scoped->request($s, $a, ['key' => 'x']);
    }
    $check($seenServices === ScopedServices::V2_SERVICES && in_array('documents.resolve_prescription_pdf', $seenServices, true) && in_array('documents.render_pdf', $seenServices, true), 'all_v2_services_including_documents_allowed');
    $reject(static fn () => $scoped->request('http', 'request', []), 'v1_http_request_blocked_on_v2');
    $reject(static fn () => $scoped->request('http', 'send', ['secret' => 'x']), 'scope_or_secret_override_blocked_on_v2');

    // 9. Runtime v3 invocation + built-in package.describe default + protocol mismatch rejection
    $runtime = new Runtime($pkg, 'rev-v2');
    $noopServices = new class implements Services
    {
        public function request(string $service, string $action, array $arguments): array
        {
            return [];
        }
    };
    $descRes = $runtime->invoke($inv, $noopServices);
    $check($descRes->protocolVersion === '2' && $descRes->kind === 'success' && $descRes->data['package_id'] === 'uniscript/v3-reference-pos', 'runtime_v3_default_describe');

    $v1AgainstV3 = Invocation::fromArray([...array_diff_key($v2Env, ['event' => true]), 'protocol_version' => '1', 'operation' => 'package.describe']);
    $check($runtime->invoke($v1AgainstV3, $noopServices)->reasonCode === 'protocol.version_mismatch', 'v1_envelope_against_v3_manifest_rejected');

    // 10. Automatic Manifest v3 smoke certification passes on v3-reference and fails on broken always-accepting stub
    $smokeSummary = Platform::smokeCertifyV3($baseManifest, $pkg, static function (string $event, array $input) use ($runtime, $v2Env, $noopServices): Result {
        $env = [...$v2Env, 'event' => $event, 'operation' => $event, 'request_budget' => 0, 'input' => $input];

        return $runtime->invoke(Invocation::fromArray($env), $noopServices);
    });
    $check($smokeSummary['smoke_certified'] === true && in_array('webhook.received:unauthenticated', $smokeSummary['checks'], true), 'smoke_certify_v3_passes');

    // Replace Package.php with a stub that always returns success (even on invalid config) -> smoke cert MUST fail!
    file_put_contents($pkg.'/src/Package.php', "<?php\nreturn \\UniScript\\PosSdk\\Package::define()->onConnectionValidate(static fn() => \\UniScript\\Integration\\Result::v2('success', 'always.ok'));\n");
    $reject(static fn () => Platform::smokeCertifyV3($baseManifest, $pkg, static function (string $event, array $input) use ($runtime, $v2Env, $noopServices): Result {
        $env = [...$v2Env, 'event' => $event, 'operation' => $event, 'request_budget' => 0, 'input' => $input];

        return $runtime->invoke(Invocation::fromArray($env), $noopServices);
    }), 'always_ok_stub_fails_smoke_certification');

    // 11. Mixed v1 + v3 ledger passes Platform::ledgerIncompatibilities() and bin/verify-ledger.php
    $state = $root.'/ledger';
    $platform = new Platform($state);
    $digests = array_fill_keys(['lockfile_sha256', 'dependencies_sha256', 'sdk_sha256', 'supervisor_sha256', 'base_image_sha256', 'executable_image_sha256', 'ui_sha256'], str_repeat('c', 64));
    $v3Ops = Runtime::declaredV3Events($baseManifest);
    $v3CertId = str_repeat('1', 32);
    $v3Cert = [
        'id' => $v3CertId,
        'status' => 'passed',
        'execution_uuid' => 'exec-v3-1',
        'source_sha256' => str_repeat('d', 64),
        'digests' => $digests,
        'certification_summary' => ['protocol_version' => '2', 'manifest_version' => 3, 'smoke_certified' => true, 'operations' => $v3Ops, 'host_services' => []],
        '_package_id' => 'uniscript/v3-reference-pos',
        '_manifest_version' => 3,
        '_protocol_version' => '2',
        '_package_version' => '1.0.0',
        '_conformance_profile_sha256' => Platform::v3SmokeFingerprint('uniscript/v3-reference-pos', '1.0.0'),
    ];
    $v3Deploy = [
        'id' => str_repeat('2', 32),
        'status' => 'ready',
        'execution_uuid' => 'exec-v3-1',
        'environment' => 'production',
        'digests' => $digests,
        'source_sha256' => str_repeat('d', 64),
        'executable_image_sha256' => $digests['executable_image_sha256'],
        '_container' => 'uniscript-package-v3',
        '_package_id' => 'uniscript/v3-reference-pos',
        '_manifest_version' => 3,
        '_protocol_version' => '2',
        '_operations' => $v3Ops,
        '_package_version' => '1.0.0',
        '_conformance_profile_sha256' => $v3Cert['_conformance_profile_sha256'],
        '_input' => ['certification_id' => $v3CertId],
    ];
    $platform->save('certifications', $v3Cert);
    $platform->save('deployments', $v3Deploy);
    $check($platform->ledgerIncompatibilities() === [], 'v3_production_deployment_compatible_in_ledger');
    $proc = proc_open([PHP_BINARY, dirname(__DIR__).'/bin/verify-ledger.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [...getenv(), 'PLATFORM_STATE' => $state]);
    $verifyOut = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $check(proc_close($proc) === 0 && str_contains($verifyOut, '"compatible"'), 'verify_ledger_passes_for_v3');
} finally {
    Process::run(['rm', '-rf', $root], 10);
}

echo json_encode(['result' => 'passed', 'assertions' => $assertions], JSON_THROW_ON_ERROR)."\n";
