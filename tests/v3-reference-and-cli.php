<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use UniScript\Integration\Archive;
use UniScript\Integration\DeveloperTools;
use UniScript\Integration\Process;

$kitRoot = dirname(__DIR__);
$assertions = 0;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (! $condition) {
        throw new RuntimeException('v3_cli_failed:'.$label);
    }
};

$work = sys_get_temp_dir().'/kit-v3-cli-'.bin2hex(random_bytes(6));
mkdir($work, 0700, true);

try {
    // 1. examples/v3-reference standalone PackageTest passes
    $refTest = json_decode(Process::run([PHP_BINARY, $kitRoot.'/examples/v3-reference/tests/PackageTest.php'], 30), true, 32, JSON_THROW_ON_ERROR);
    $check(($refTest['result'] ?? null) === 'passed' && ($refTest['assertions'] ?? 0) >= 15, 'v3_reference_package_test_passes');

    // 2. CLI `init` creates a working 4-file Manifest v3 package
    $scaffoldDir = $work.'/acme-rx';
    $initOut = json_decode(Process::run([PHP_BINARY, $kitRoot.'/bin/uniscript-pos.php', 'init', 'acme/acme-rx', $scaffoldDir, '--json'], 30), true, 32, JSON_THROW_ON_ERROR);
    $check($initOut['result'] === 'initialized' && $initOut['package_id'] === 'acme/acme-rx' && is_file($scaffoldDir.'/manifest.json') && is_file($scaffoldDir.'/src/Package.php') && is_file($scaffoldDir.'/tests/PackageTest.php'), 'cli_init_scaffolds_v3_package');
    $check(is_file($scaffoldDir.'/README.md'), 'cli_init_keeps_developer_readme');

    // 3. CLI `test` passes smoke certification + PackageTest on scaffolded package (ZERO Docker!)
    $testOut = json_decode(Process::run([PHP_BINARY, $kitRoot.'/bin/uniscript-pos.php', 'test', $scaffoldDir, '--json'], 30), true, 32, JSON_THROW_ON_ERROR);
    $check($testOut['result'] === 'passed' && count($testOut['smoke_checks']) >= 6 && ($testOut['tests']['PackageTest.php']['status'] ?? null) === 'passed', 'cli_test_passes_on_scaffolded_package');

    // 4. CLI and kit exports keep runtime resources and omit developer files.
    mkdir($scaffoldDir.'/resources', 0700);
    file_put_contents($scaffoldDir.'/resources/README.md', 'Package help');
    file_put_contents($scaffoldDir.'/scenarios.json', '{"version":1,"scenarios":{}}');
    $zip1 = $work.'/acme-1.zip';
    $zip2 = $work.'/acme-2.zip';
    $pack1 = json_decode(Process::run([PHP_BINARY, $kitRoot.'/bin/uniscript-pos.php', 'pack', $scaffoldDir, $zip1, '--json'], 30), true, 32, JSON_THROW_ON_ERROR);
    file_put_contents($scaffoldDir.'/README.md', 'Updated local setup instructions');
    $pack2 = json_decode(Process::run([PHP_BINARY, $kitRoot.'/bin/uniscript-pos.php', 'pack', $scaffoldDir, $zip2, '--json'], 30), true, 32, JSON_THROW_ON_ERROR);
    $check($pack1['result'] === 'packed' && hash_equals($pack1['source_sha256'], $pack2['source_sha256']), 'cli_pack_deterministic_zip');
    $check($pack1['files'] === ['manifest.json', 'resources/README.md', 'scenarios.json', 'src/Package.php'], 'cli_pack_excludes_only_developer_files');
    $export = DeveloperTools::export($scaffoldDir, $work.'/kit-export.zip');
    $check(hash_equals($pack1['source_sha256'], $export['source_sha256']), 'kit_export_matches_cli_pack');
    $check($pack1['phi_entity_badge'] === true && $pack1['ui_profile'] === 'declarative-v2' && $pack1['archive_intake'] === 'passed', 'cli_pack_review_summary_complete');
    $unpacked = Archive::unpack($zip1, $work.'/unpacked-cli', $pack1['source_sha256']);
    $check($unpacked['package_id'] === 'acme/acme-rx', 'cli_pack_passes_platform_archive_unpack');

    // 5. Multi-worker control-plane.php test (PHP_CLI_SERVER_WORKERS=4)
    $cpState = $work.'/cp-state';
    $tokens = [];
    foreach (['BUILDER_TOKEN', 'CERTIFIER_TOKEN', 'DEPLOYER_TOKEN', 'RUNTIME_TOKEN'] as $role) {
        $tokens[$role] = bin2hex(random_bytes(32));
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    $env = array_merge(getenv(), $tokens, ['PLATFORM_STATE' => $cpState, 'PHP_CLI_SERVER_WORKERS' => '4']);
    $server = proc_open([PHP_BINARY, '-S', $address, $kitRoot.'/bin/control-plane.php'], [0 => ['pipe', 'r'], 1 => ['file', $work.'/cp.log', 'a'], 2 => ['file', $work.'/cp.log', 'a']], $pipes, $kitRoot, $env);
    fclose($pipes[0]);
    try {
        $ready = false;
        $workerHeader = '';
        for ($i = 0; $i < 100; $i++) {
            $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 2, 'ignore_errors' => true]]);
            $body = @file_get_contents('http://'.$address.'/v1/invocations', false, $ctx);
            $hdrs = http_get_last_response_headers() ?: [];
            if ($body !== false && isset($hdrs[0]) && str_contains($hdrs[0], '401')) {
                $ready = true;
                foreach ($hdrs as $h) {
                    if (stripos($h, 'X-Control-Plane-Workers:') === 0) {
                        $workerHeader = trim(substr($h, strlen('X-Control-Plane-Workers:')));
                    }
                }
                break;
            }
            usleep(20000);
        }
        $check($ready && $workerHeader === '4', 'control_plane_runs_with_4_workers');

        // Send 6 concurrent multipart build requests with same idempotency key to prove multi-worker locking safety!
        $boundary = 'kit-mw-'.bin2hex(random_bytes(8));
        $fields = [
            'execution_uuid' => 'mw-exec-12345678',
            'source_sha256' => $pack1['source_sha256'],
            'package_id' => 'acme/acme-rx',
            'package_version' => '1.0.0',
        ];
        $multipart = '';
        foreach ($fields as $k => $v) {
            $multipart .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
        }
        $multipart .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"archive\"; filename=\"acme.zip\"\r\nContent-Type: application/zip\r\n\r\n".file_get_contents($zip1)."\r\n--{$boundary}--\r\n";

        $mh = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 6; $i++) {
            $ch = curl_init('http://'.$address.'/v1/builds');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer '.$tokens['BUILDER_TOKEN'],
                    'Content-Type: multipart/form-data; boundary='.$boundary,
                ],
                CURLOPT_POSTFIELDS => $multipart,
                CURLOPT_TIMEOUT => 10,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $status === CURLM_OK);

        $ids = [];
        foreach ($handles as $ch) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $decoded = json_decode((string) curl_multi_getcontent($ch), true);
            $check($code === 202 && is_string($decoded['id'] ?? null), 'concurrent_build_202');
            $ids[] = $decoded['id'];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        $check(count(array_unique($ids)) === 1, 'concurrent_multi_worker_idempotent_single_id');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
} finally {
    Process::run(['rm', '-rf', $work], 10);
}

echo json_encode(['result' => 'passed', 'assertions' => $assertions], JSON_THROW_ON_ERROR)."\n";
