<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use UniScript\Integration\ConformanceProfile;
use UniScript\Integration\Result;

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$denied = static function (callable $call, string $reason) use ($check): void {
    try {
        $call();
    } catch (RuntimeException $error) {
        $check($error->getMessage() === $reason, 'Expected '.$reason.', got '.$error->getMessage());

        return;
    }
    throw new RuntimeException('Expected '.$reason);
};
$original = getenv('POS_KIT_CONFORMANCE_REGISTRY');
putenv('POS_KIT_CONFORMANCE_REGISTRY');
$root = realpath(sys_get_temp_dir()).'/conformance-registry-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir($root.'/package', 0700);
try {
    $check(ConformanceProfile::readinessOperation('uniscript/epiq-connect', '1.0.0') === 'identity.describe', 'Readiness needs no credentials or HTTP grant');
    foreach (['1.0.0', '1.0.2'] as $version) {
        $check(ConformanceProfile::fingerprint('uniscript/epiq-connect', $version) === '58de42302965964b12228eb0b6ae1db2fb575842c473552517a84545c318ce4f', 'Original Epiq certificates keep their profile fingerprint');
    }
    foreach (['1.0.3', '1.1.0'] as $version) {
        $check(ConformanceProfile::fingerprint('uniscript/epiq-connect', $version) === '11e5964c894a1eca4ac69c52a78885e06b2c89818c3c313e599b5019bfc3d20e', 'The reviewed Epiq allergy scenarios apply from 1.0.3');
    }
    $check(ConformanceProfile::fingerprint('uniscript/lifefile', '1.0.5') === null && ConformanceProfile::fingerprint('uniscript/lifefile-v2', '2.1.11') === null, 'Pre-registry certificates keep their original null fingerprints');
    $check(strlen(ConformanceProfile::fingerprint('uniscript/lifefile-v2', '2.2.0')) === 64, 'LifeFile v2 now certifies against an immutable profile');
    $check(! ConformanceProfile::productionAllowed('uniscript/lifefile-v2', '3.0.0'), 'An unreviewed LifeFile major cannot inherit legacy production approval');
    foreach (['uniscript/lifefile-v2' => '2.2.0', 'uniscript/epiq-connect' => '1.1.0'] as $package => $version) {
        $check(ConformanceProfile::productionAllowed($package, $version), 'Reviewed connector release has production scope');
        $check(ConformanceProfile::readinessOperation($package, $version) === 'identity.describe', 'The connector does not need live credentials for readiness');
        $check(ConformanceProfile::scenarios('health.probe', $package, 2, $version)[0]['kind'] === 'success', 'Health is certified independently from readiness');
        $denied(fn () => ConformanceProfile::scenarios('undeclared.operation', $package, 2, $version), 'trusted_scenario_not_available:undeclared.operation');
    }
    $check(ConformanceProfile::productionAllowed('uniscript/epiq-connect', '1.0.0'), 'Independently reviewed Epiq version has explicit production scope');
    $check(! ConformanceProfile::productionAllowed('uniscript/epiq-connect'), 'Production requires an exact reviewed package version');
    $check(! ConformanceProfile::productionAllowed('uniscript/epiq-connect', '2.0.0'), 'Unreviewed package version cannot inherit production scope');
    $check(! ConformanceProfile::productionAllowed('acme/epiq-connect', '1.0.0'), 'Vendor lookalike cannot inherit production scope');
    $check(! ConformanceProfile::productionAllowed('uniscript/demo', '1.0.0'), 'Unreviewed package remains disabled in production');
    $check(ConformanceProfile::productionAllowed('uniscript/lifefile-v2', '2.1.6'), 'Existing reviewed LifeFile v2 production behavior is preserved');
    $check(! ConformanceProfile::productionAllowed('uniscript/lifefile', '1.0.5'), 'Legacy LifeFile production remains disabled');
    foreach (['identity.describe', 'configuration.validate', 'health.probe', 'connection.test', 'orders.validate', 'orders.submit', 'orders.reconcile', 'epiq.prescriptions.stage', 'epiq.api.execute', 'reference.refresh', 'catalog.preview', 'inbound.decode'] as $operation) {
        $check(ConformanceProfile::scenarios($operation, 'uniscript/epiq-connect', 2, '1.0.0') !== [], 'Reviewed handler coverage '.$operation);
    }
    foreach (['orders.validate', 'orders.submit', 'epiq.prescriptions.stage'] as $operation) {
        $scenario = ConformanceProfile::scenarios($operation, 'uniscript/epiq-connect', 2, '1.0.3')[0];
        $check($scenario['input']['order']['patient']['riskFactors']['allergies'] === 'none', 'Synthetic Epiq patient has an explicit allergy declaration '.$operation);
    }
    $denied(fn () => ConformanceProfile::scenarios('undeclared.operation', 'uniscript/epiq-connect', 2, '1.0.0'), 'trusted_scenario_not_available:undeclared.operation');
    $profile = ['package_id' => 'acme/vendor', 'min_version' => '1.0.0', 'max_version_exclusive' => '2.0.0', 'scenario_file' => 'scenarios.json', 'readiness_operation' => 'identity.describe'];
    $registry = ['version' => 1, 'profiles' => [$profile]];
    $scenarios = ['package_id' => 'acme/vendor', 'scenarios' => ['identity.describe' => [['input' => [], 'kind' => 'success']]]];
    $save = static function (array $value, string $filename) use ($root): void {
        file_put_contents($root.'/'.$filename, json_encode($value, JSON_THROW_ON_ERROR));
    };
    $save($registry, 'registry.json');
    $save($scenarios, 'scenarios.json');
    putenv('POS_KIT_CONFORMANCE_REGISTRY='.$root.'/registry.json');
    $check(ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.2.3', $root.'/package')[0]['kind'] === 'success', 'Operator-owned generic profile works');
    $fingerprint = ConformanceProfile::fingerprint('acme/vendor', '1.2.3', $root.'/package');
    $check(! ConformanceProfile::productionAllowed('acme/vendor', '1.2.3', $root.'/package'), 'A reviewed conformance profile alone cannot approve production');
    $registry['profiles'][0]['production_enabled'] = true;
    $save($registry, 'registry.json');
    $check(ConformanceProfile::productionAllowed('acme/vendor', '1.2.3', $root.'/package'), 'Operator-owned explicit production scope works generically');
    $check($fingerprint !== ConformanceProfile::fingerprint('acme/vendor', '1.2.3', $root.'/package'), 'Changing production policy invalidates certification binding');
    $registry['profiles'][0]['production_enabled'] = 'true';
    $save($registry, 'registry.json');
    $denied(fn () => ConformanceProfile::productionAllowed('acme/vendor', '1.2.3', $root.'/package'), 'conformance_profile_invalid');
    $registry['profiles'][0] = $profile;
    $save($registry, 'registry.json');
    file_put_contents($root.'/scenarios.json', "\n", FILE_APPEND);
    $check($fingerprint !== ConformanceProfile::fingerprint('acme/vendor', '1.2.3', $root.'/package'), 'Changing reviewed scenario bytes invalidates certification binding');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/unknown', 2, '1.0.0', $root.'/package'), 'conformance_profile_not_registered');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '2.0.0', $root.'/package'), 'conformance_profile_not_registered');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0'), 'conformance_package_root_required');
    $scenarios['package_id'] = 'acme/other';
    $save($scenarios, 'scenarios.json');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0', $root.'/package'), 'conformance_scenarios_invalid');
    $scenarios['package_id'] = 'acme/vendor';
    $save($scenarios, 'scenarios.json');
    $registry['profiles'][0]['scenario_file'] = '../scenarios.json';
    $save($registry, 'registry.json');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0', $root.'/package'), 'conformance_profile_invalid');
    $registry['profiles'][0] = $profile;
    $save($registry, 'registry.json');
    rename($root.'/scenarios.json', $root.'/target.json');
    symlink($root.'/target.json', $root.'/scenarios.json');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0', $root.'/package'), 'conformance_profile_path_denied');
    unlink($root.'/scenarios.json');
    rename($root.'/target.json', $root.'/scenarios.json');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0', $root), 'conformance_profile_path_denied');
    $registry['profiles'][] = $profile;
    $save($registry, 'registry.json');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0', $root.'/package'), 'conformance_profile_ambiguous');
    file_put_contents($root.'/registry.json', '{malformed');
    $denied(fn () => ConformanceProfile::scenarios('identity.describe', 'acme/vendor', 2, '1.0.0', $root.'/package'), 'conformance_registry_invalid');
    putenv('POS_KIT_CONFORMANCE_REGISTRY');
    $scenario = ConformanceProfile::scenarios('reference.refresh', 'uniscript/epiq-connect', 2, '1.0.0')[0];
    $result = new Result('success', 'epiq.api_success', ['operation_id' => 'listPrescribers']);
    ConformanceProfile::verify('reference.refresh', $scenario, $result, 'uniscript/epiq-connect', ['http.request'], [['service' => 'http', 'action' => 'request', 'arguments' => ['parameters' => ['operation_id' => 'listPrescribers']]]]);
    $check(true, 'Vendor read is verified without inventing a CAS revision');
    $denied(fn () => ConformanceProfile::verify('reference.refresh', $scenario, $result, 'uniscript/epiq-connect', ['http.request'], [['service' => 'http', 'action' => 'request', 'arguments' => ['parameters' => ['operation_id' => 'other']]]]), 'conformance_http_operation_sequence:reference.refresh');
    echo json_encode(['result' => 'passed', 'checks' => $checks], JSON_THROW_ON_ERROR)."\n";
} finally {
    if ($original === false) {
        putenv('POS_KIT_CONFORMANCE_REGISTRY');
    } else {
        putenv('POS_KIT_CONFORMANCE_REGISTRY='.$original);
    }
    foreach (glob($root.'/*') ?: [] as $file) {
        if (is_file($file) || is_link($file)) {
            unlink($file);
        }
    }
    rmdir($root.'/package');
    rmdir($root);
}
