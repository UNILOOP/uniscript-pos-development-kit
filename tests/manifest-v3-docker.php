<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use UniScript\Integration\PayloadLimits;
use UniScript\Integration\Platform;
use UniScript\Integration\Process;

$root = dirname(__DIR__);
$state = sys_get_temp_dir().'/kit-v3-docker-'.bin2hex(random_bytes(8));
$platform = new Platform($state);
$assertions = 0;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (! $condition) {
        throw new RuntimeException('manifest_v3_docker_failed:'.$label);
    }
};

$archive = $state.'/v3-reference.zip';
$deployment = null;
try {
    $example = $root.'/examples/v3-reference';
    mkdir($state.'/source/src', 0700, true);
    copy($example.'/src/Package.php', $state.'/source/src/Package.php');
    $manifest = json_decode(file_get_contents($example.'/manifest.json'), false, 32, JSON_THROW_ON_ERROR);
    $manifest->limits = ['max_envelope_bytes' => 1200000, 'max_response_bytes' => 4096];
    file_put_contents($state.'/source/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    Process::run([PHP_BINARY, $root.'/bin/package.php', $state.'/source', $archive], 30);
    $execUuid = 'v3-docker-'.bin2hex(random_bytes(8));
    $build = $platform->enqueue('builds', [
        'execution_uuid' => $execUuid,
        'source_sha256' => hash_file('sha256', $archive),
        'package_id' => 'uniscript/v3-reference-pos',
        'package_version' => '1.0.0',
    ], $archive);
    $platform->work();
    $build = $platform->read('builds', $build['id']);
    $check($build['status'] === 'succeeded', 'v3_docker_build:'.($build['_diagnostic'] ?? ''));

    $cert = $platform->enqueue('certifications', [
        'execution_uuid' => $execUuid,
        'build_id' => $build['id'],
        'source_sha256' => $build['source_sha256'],
        'digests' => $build['digests'],
    ]);
    $platform->work();
    $cert = $platform->read('certifications', $cert['id']);
    $check($cert['status'] === 'passed', 'v3_docker_smoke_cert:'.($cert['_diagnostic'] ?? ''));
    $check(($cert['certification_summary']['smoke_certified'] ?? false) === true, 'v3_docker_smoke_flag');
    $check(($cert['certification_summary']['protocol_version'] ?? null) === '2', 'v3_docker_protocol_v2');

    $deployment = $platform->enqueue('deployments', [
        'deployment_uuid' => 'v3-deploy-'.bin2hex(random_bytes(8)),
        'execution_uuid' => $execUuid,
        'certification_id' => $cert['id'],
        'environment' => 'local',
        'digests' => $build['digests'],
    ]);
    $platform->work();
    $deployment = $platform->read('deployments', $deployment['id']);
    $check($deployment['status'] === 'ready', 'v3_docker_deploy_ready:'.($deployment['_diagnostic'] ?? ''));

    // Verify real container isolation + Protocol v2 invocation (package.describe, connection.validate, ui.render)
    $inspection = json_decode(Process::run(['docker', 'inspect', $deployment['_container']], 30), true, 32, JSON_THROW_ON_ERROR)[0];
    $check($inspection['HostConfig']['ReadonlyRootfs'] === true && $inspection['HostConfig']['NetworkMode'] === 'none' && $inspection['Config']['User'] === '10001:10001', 'v3_docker_isolation');

    $v2Base = [
        'protocol_version' => '2',
        'invocation_id' => 'docker-v2-inv-1',
        'command_id' => 'cmd-1',
        'attempt_id' => 'att-1',
        'correlation_id' => 'corr-1',
        'package_id' => 'uniscript/v3-reference-pos',
        'execution_revision' => $execUuid,
        'connection_id' => 'conn-1',
        'organization_id' => 'org-1',
        'location_id' => 'loc-1',
        'environment' => 'sandbox',
        'deployment_environment' => 'local',
        'actor_id' => 'synthetic-actor',
        'event' => 'package.describe',
        'operation' => 'package.describe',
        'schema_version' => '2',
        'routing_revision' => '1',
        'configuration_revision' => '1',
        'mapping_revision' => '1',
        'credential_revision' => '1',
        'idempotency_key' => 'docker-v2-key-1',
        'deadline' => gmdate('Y-m-d\TH:i:s\Z', time() + 30),
        'request_budget' => 0,
        'input' => [],
        'service_grant' => 'synthetic-grant',
        'config' => ['store_code' => 'STORE-100', 'region' => 'us-east'],
    ];
    PayloadLimits::declareV3($v2Base['package_id'], []);
    $desc = $platform->invoke([...$v2Base, 'input' => ['payload' => str_repeat('x', 1100000)]]);
    $check(PayloadLimits::responseForPackage($v2Base['package_id']) === 4096, 'v3_docker_invoke_reloads_release_limits');
    $check($desc->protocolVersion === '2' && $desc->kind === 'success' && ($desc->data['package_id'] ?? null) === 'uniscript/v3-reference-pos', 'v3_docker_invoke_describe');

    $uiRes = $platform->invoke([...$v2Base, 'invocation_id' => 'docker-v2-inv-2', 'event' => 'ui.render', 'operation' => 'ui.render', 'slots' => ['connection.setup.banner', 'sender.order.fulfillment'], 'input' => ['context' => ['milestone' => 'completed', 'carrier' => 'UPS']]]);
    $senderSlot = $uiRes->outcomes[0]['payload']['slots']['sender.order.fulfillment'] ?? null;
    $check($uiRes->protocolVersion === '2' && $uiRes->kind === 'success' && isset($uiRes->outcomes[0]['payload']['slots']['connection.setup.banner']) && ($senderSlot['milestone_code'] ?? null) === 'completed' && ($senderSlot['delivered'] ?? null) === true && ! isset($senderSlot['type']), 'v3_docker_invoke_batched_ui_render');

    $uncertified = $platform->invoke([...$v2Base, 'invocation_id' => 'docker-v2-inv-3', 'event' => 'pricing.quote', 'operation' => 'pricing.quote']);
    $check($uncertified->protocolVersion === '2' && $uncertified->kind === 'unsupported_operation', 'v3_docker_uncertified_event_blocked');

    $check($platform->ledgerIncompatibilities() === [], 'v3_docker_ledger_compatible');
} finally {
    if (is_array($deployment) && isset($deployment['_container'])) {
        try {
            Process::run(['docker', 'rm', '-f', $deployment['_container']], 30);
        } catch (Throwable) {
        }
    }
    Process::run(['rm', '-rf', $state], 10);
}

echo json_encode(['result' => 'passed', 'assertions' => $assertions, 'manifest_version' => 3], JSON_THROW_ON_ERROR)."\n";
