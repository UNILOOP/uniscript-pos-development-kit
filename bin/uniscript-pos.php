<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use UniScript\Integration\Archive;
use UniScript\Integration\HostContract;
use UniScript\Integration\JsonDocument;
use UniScript\Integration\Manifest;
use UniScript\Integration\Process;
use UniScript\PosSdk\Testing\TestHost;

$kitRoot = dirname(__DIR__);
$args = array_slice($argv, 1);
$jsonMode = false;
$filteredArgs = [];
foreach ($args as $arg) {
    if ($arg === '--json') {
        $jsonMode = true;

        continue;
    }
    $filteredArgs[] = $arg;
}

$command = $filteredArgs[0] ?? 'help';

try {
    $exitCode = match ($command) {
        'init' => cliInit($filteredArgs, $kitRoot, $jsonMode),
        'test' => cliTest($filteredArgs, $kitRoot, $jsonMode),
        'pack' => cliPack($filteredArgs, $kitRoot, $jsonMode),
        'help', '--help', '-h' => cliHelp(),
        default => throw new InvalidArgumentException('Unknown command "'.$command.'". Run `php bin/uniscript-pos.php help`.'),
    };
    exit($exitCode);
} catch (Throwable $exception) {
    if ($jsonMode) {
        fwrite(STDERR, json_encode(['result' => 'failed', 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
    } else {
        fwrite(STDERR, 'Error: '.$exception->getMessage()."\n");
    }
    exit(1);
}

function cliHelp(): int
{
    echo <<<'TXT'
UniScript POS SDK v2 CLI

Usage:
  php bin/uniscript-pos.php init <vendor/name> [directory] [--json]
  php bin/uniscript-pos.php test [directory] [--json]
  php bin/uniscript-pos.php pack [directory] [output.zip] [--json]

Commands:
  init   Scaffold a new 4-file Manifest v3 POS package from examples/v3-reference.
  test   Validate manifest.json, run automated boot/contract smoke tests, and run package tests (no Docker).
  pack   Build a deterministic deliverable ZIP, verify platform archive intake, and print a review summary.

TXT;

    return 0;
}

/** @param list<string> $args */
function cliInit(array $args, string $kitRoot, bool $jsonMode): int
{
    $identity = $args[1] ?? '';
    $pattern = HostContract::read()['manifest']['package_id_pattern'];
    if ($identity === '' || strlen($identity) > 150 || preg_match('~\A'.$pattern.'\z~D', $identity) !== 1) {
        throw new InvalidArgumentException('Usage: php bin/uniscript-pos.php init <vendor/name> [directory]');
    }
    [$publisher, $name] = explode('/', $identity, 2);
    $destination = $args[2] ?? (getcwd().'/'.$name);
    if (file_exists($destination) || is_link($destination)) {
        throw new InvalidArgumentException('Destination already exists: '.$destination);
    }
    $template = $kitRoot.'/examples/v3-reference';
    if (! is_dir($template)) {
        throw new RuntimeException('v3-reference template directory is missing.');
    }
    mkdir($destination, 0700, true);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($template, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isLink() || ! $file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($template) + 1);
        $target = $destination.'/'.$relative;
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0700, true);
        }
        copy($file->getPathname(), $target);
    }
    $manifestPath = $destination.'/manifest.json';
    $manifest = JsonDocument::decode(file_get_contents($manifestPath), true);
    $manifest['package_id'] = $identity;
    $manifest['publisher'] = $publisher;
    $manifest['integration_key'] = $name;
    $manifest['display_name'] = ucwords(str_replace('-', ' ', $name));
    $manifest['vendor_family'] = $publisher;
    $manifest['version'] = '1.0.0';
    $manifest['support'] = [
        'email' => 'integrations@'.$publisher.'.example',
        'documentation' => 'https://docs.'.$publisher.'.example/'.$name,
    ];
    file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", LOCK_EX);
    file_put_contents($destination.'/.gitignore', ".env*\n/vendor/\n/node_modules/\n/dist/\n*.zip\n*.report.json\n", LOCK_EX);

    // Validate immediately against Manifest::read().
    Manifest::read($destination);

    $summary = [
        'result' => 'initialized',
        'package_id' => $identity,
        'manifest_version' => 3,
        'protocol_version' => '2',
        'directory' => realpath($destination) ?: $destination,
        'files' => ['manifest.json', 'src/Package.php', 'tests/PackageTest.php', 'README.md'],
    ];
    if ($jsonMode) {
        echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    } else {
        echo "Initialized Manifest v3 package {$identity} in {$summary['directory']}\n";
        echo "Next steps:\n";
        echo "  php bin/uniscript-pos.php test {$summary['directory']}\n";
        echo "  php bin/uniscript-pos.php pack {$summary['directory']}\n";
    }

    return 0;
}

/** @param list<string> $args */
function cliTest(array $args, string $kitRoot, bool $jsonMode): int
{
    $dir = realpath($args[1] ?? (string) getcwd());
    if ($dir === false || ! is_dir($dir)) {
        throw new InvalidArgumentException('Package directory not found.');
    }
    $manifest = Manifest::read($dir);
    $smokeSummary = null;
    if (Manifest::isV3($manifest)) {
        $smokeSummary = TestHost::forPackage($dir, $manifest)->smokeCertify();
    }

    $testFiles = glob($dir.'/tests/*.php') ?: [];
    sort($testFiles, SORT_STRING);
    $testResults = [];
    $failed = [];
    foreach ($testFiles as $testFile) {
        $name = basename($testFile);
        $env = [...getenv(), 'UNISCRIPT_KIT_ROOT' => $kitRoot];
        $proc = proc_open([PHP_BINARY, $testFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Failed to start test process for '.$name);
        }
        fclose($pipes[0]);
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code === 0) {
            $testResults[$name] = ['status' => 'passed', 'output' => $stdout];
        } else {
            $testResults[$name] = ['status' => 'failed', 'error' => $stderr !== '' ? $stderr : $stdout];
            $failed[] = $name;
        }
    }

    $summary = [
        'result' => $failed === [] ? 'passed' : 'failed',
        'package_id' => $manifest['package_id'],
        'version' => $manifest['version'],
        'manifest_version' => $manifest['manifest_version'],
        'smoke_checks' => $smokeSummary['checks'] ?? [],
        'tests' => $testResults,
        'failures' => $failed,
    ];
    if ($jsonMode) {
        echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    } else {
        echo "Package: {$manifest['package_id']}@{$manifest['version']} (manifest v{$manifest['manifest_version']})\n";
        if ($smokeSummary !== null) {
            echo 'Smoke certification: PASSED ('.implode(', ', $smokeSummary['checks']).")\n";
        }
        foreach ($testResults as $name => $res) {
            echo '  '.($res['status'] === 'passed' ? '[PASS]' : '[FAIL]')." tests/{$name}\n";
            if ($res['status'] !== 'passed') {
                echo '    '.$res['error']."\n";
            }
        }
        echo 'Summary: '.($failed === [] ? 'ALL PASSED' : count($failed).' FAILED')."\n";
    }

    return $failed === [] ? 0 : 1;
}

/** @param list<string> $args */
function cliPack(array $args, string $kitRoot, bool $jsonMode): int
{
    $dir = realpath($args[1] ?? (string) getcwd());
    if ($dir === false || ! is_dir($dir)) {
        throw new InvalidArgumentException('Package directory not found.');
    }
    $manifest = Manifest::read($dir);
    $output = $args[2] ?? (dirname($dir).'/'.$manifest['integration_key'].'-'.$manifest['version'].'.zip');
    $outputParent = realpath(dirname($output));
    if ($outputParent === false) {
        throw new InvalidArgumentException('Output parent directory does not exist: '.dirname($output));
    }
    $outputPath = $outputParent.'/'.basename($output);
    if (str_starts_with($outputPath, $dir.DIRECTORY_SEPARATOR)) {
        throw new InvalidArgumentException('Export destination must be outside the package source directory.');
    }

    $tmpDir = sys_get_temp_dir().'/uniscript-pos-pack-'.bin2hex(random_bytes(8));
    mkdir($tmpDir, 0700, true);
    try {
        $firstRaw = Process::run([PHP_BINARY, $kitRoot.'/bin/package.php', $dir, $tmpDir.'/first.zip'], 30);
        $secondRaw = Process::run([PHP_BINARY, $kitRoot.'/bin/package.php', $dir, $tmpDir.'/second.zip'], 30);
        $first = JsonDocument::decode($firstRaw, true);
        $second = JsonDocument::decode($secondRaw, true);
        if (! hash_equals((string) $first['source_sha256'], (string) $second['source_sha256'])) {
            throw new RuntimeException('Non-deterministic archive output detected.');
        }
        // Verify full platform Archive::unpack() security & schema intake!
        Archive::unpack($tmpDir.'/first.zip', $tmpDir.'/verified', (string) $first['source_sha256']);
        if (! copy($tmpDir.'/first.zip', $outputPath)) {
            throw new RuntimeException('Failed to write output ZIP: '.$outputPath);
        }
    } finally {
        removeDirectoryRecursive($tmpDir);
    }

    $review = buildReviewSummary($manifest, $first, $outputPath);
    if ($jsonMode) {
        echo json_encode($review, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    } else {
        echo "=== UniScript POS Package Review Summary ===\n";
        echo "Package:   {$review['package_id']}@{$review['version']} (manifest v{$review['manifest_version']}, protocol v{$review['protocol_version']})\n";
        echo "Archive:   {$review['zip']}\n";
        echo "SHA-256:   {$review['source_sha256']}\n";
        echo "Files:     {$review['file_count']} (".implode(', ', $review['files']).")\n";
        echo 'Egress:    '.($review['egress_hosts'] !== [] ? implode(', ', $review['egress_hosts']) : 'none')."\n";
        if (isset($review['connection_verification'])) {
            echo 'Connection verification: '.json_encode($review['connection_verification'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        }
        if (is_array($review['documents'] ?? null)) {
            $docRoles = is_array($review['documents']['allowed_document_roles'] ?? null) ? implode(', ', $review['documents']['allowed_document_roles']) : 'none';
            echo 'Documents: prescription_pdf='.($review['documents']['prescription_pdf'] ?? 'none').', generate='.(($review['documents']['allow_package_pdf_generation'] ?? false) ? 'true' : 'false').' (roles: '.($docRoles !== '' ? $docRoles : 'none').")\n";
        }
        echo 'Webhooks:  '.($review['webhooks'] !== [] ? implode(', ', $review['webhooks']) : 'none')."\n";
        echo 'Entities:  '.($review['entities'] !== [] ? implode(', ', $review['entities']) : 'none').($review['phi_entity_badge'] ? ' [HIGH PHI: patient]' : '')."\n";
        echo 'UI Tier:   '.$review['ui_profile'].' ('.count($review['ui_slots'])." slots)\n";
        echo "Intake:    PASSED (deterministic ZIP + Archive::unpack verified)\n";
    }

    return 0;
}

/**
 * @param  array<string, mixed>  $manifest
 * @param  array<string, mixed>  $packInfo
 * @return array<string, mixed>
 */
function buildReviewSummary(array $manifest, array $packInfo, string $outputPath): array
{
    $egressOrigins = [];
    foreach (['sandbox', 'production'] as $env) {
        $origins = $manifest['egress'][$env] ?? [];
        if (is_array($origins)) {
            foreach ($origins as $origin) {
                if (is_string($origin)) {
                    $egressOrigins[] = $env.':'.$origin;
                }
            }
        }
    }
    if (($manifest['egress']['allow_connection_configured_origin'] ?? false) === true) {
        $field = $manifest['egress']['config_base_url_field'] ?? 'base_url';
        $egressOrigins[] = 'connection_configured_origin('.$field.')';
    }
    $webhooks = [];
    foreach ($manifest['webhooks'] ?? [] as $wh) {
        $authMode = $wh['auth']['mode'] ?? 'none';
        $encMode = $wh['encryption']['mode'] ?? 'none';
        $webhooks[] = $wh['key'].' (auth='.$authMode.', enc='.$encMode.')';
    }
    $entities = array_keys($manifest['entities'] ?? []);
    $uiProfile = $manifest['ui']['profile'] ?? 'none';
    $uiSlots = [...($manifest['ui']['slots'] ?? []), ...($manifest['ui']['static_slots'] ?? [])];

    return [
        'result' => 'packed',
        'package_id' => $manifest['package_id'],
        'version' => $manifest['version'],
        'manifest_version' => $manifest['manifest_version'],
        'protocol_version' => $manifest['protocol_version'],
        'zip' => $outputPath,
        'source_sha256' => $packInfo['source_sha256'],
        'file_count' => $packInfo['file_count'],
        'files' => $packInfo['files'] ?? [],
        'events' => $manifest['events'] ?? array_column($manifest['operations'] ?? [], 'key'),
        'egress_hosts' => $egressOrigins,
        ...(isset($manifest['connection_verification']) ? ['connection_verification' => $manifest['connection_verification']] : []),
        'documents' => $manifest['documents'] ?? null,
        'webhooks' => $webhooks,
        'entities' => $entities,
        'phi_entity_badge' => isset($manifest['entities']['patient']),
        'ui_profile' => $uiProfile,
        'ui_slots' => array_values(array_unique($uiSlots)),
        'archive_intake' => 'passed',
    ];
}

function removeDirectoryRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
