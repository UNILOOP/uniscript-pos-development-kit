<?php

declare(strict_types=1);

namespace UniScript\Integration;

use RuntimeException;
use UniScript\PosSdk\Flow\Flow;
use UniScript\PosSdk\Package;
use UniScript\PosSdk\Testing\TestHost;

/**
 * Runs an unpublished visual flow without a build.
 *
 * Only the flow data is used: package PHP is never accepted here. No request leaves this process either.
 * When an answer is needed the run stops and describes the request, and the caller runs it again with the answer added.
 */
final class FlowPreview
{
    /** Stands in for a secret value, which the caller fills in when it sends the request. */
    public static function marker(string $secret): string
    {
        return '--secret-'.$secret.'--';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function run(array $input): array
    {
        $flows = $input['flows'] ?? null;
        $event = $input['event'] ?? null;
        $answers = $input['answers'] ?? [];
        $manifest = $input['manifest'] ?? [];
        if (! is_array($flows) || ! is_string($event) || ! is_array($answers) || ! array_is_list($answers) || count($answers) > 30 || ! is_array($manifest)) {
            throw new RuntimeException('invalid_preview');
        }
        $step = null;
        $calls = [];
        $pending = null;
        $package = Flow::define(Package::define(), $flows, onRequest: static function (string $id) use (&$step): void {
            $step = $id;
        });
        $secrets = [];
        foreach (array_filter((array) ($input['secrets'] ?? []), is_string(...)) as $name) {
            $secrets[$name] = self::marker($name);
        }
        $host = TestHost::forPackage($package, $manifest)
            ->withEnvironment(($input['environment'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox')
            ->withConfig(is_array($input['settings'] ?? null) ? $input['settings'] : [])
            ->withVaultSecrets($secrets + ['oauth_access_token' => self::marker('oauth_access_token')])
            ->withDocuments(['sample-prescription' => "%PDF-1.4\n% made-up prescription\n%%EOF\n"]);
        // One handler for every address: the answers arrive in the order the requests are made.
        $host = $host->fakeHttp(['*' => static function (array $request) use (&$calls, &$pending, &$step, $answers): array {
            $described = [
                'step' => $step, 'method' => $request['method'], 'url' => $request['hydrated_url'], 'headers' => $request['hydrated_headers'],
                'content_type' => $request['content_type'], 'body' => $request['hydrated_body'],
            ];
            $answer = $answers[count($calls)] ?? null;
            if ($pending !== null || ! is_array($answer)) {
                $pending ??= $described;

                return TestHost::response('', 503);
            }
            $status = (int) ($answer['status'] ?? 200);
            $calls[] = $described + ['status' => $status, 'response' => (string) ($answer['body'] ?? '')];

            return TestHost::response((string) ($answer['body'] ?? ''), $status, ['Content-Type' => (string) ($answer['content_type'] ?? 'application/json')]);
        }]);
        $result = $host->dispatch($event, is_array($input['input'] ?? null) ? $input['input'] : [], ['idempotency_key' => 'preview']);
        if ($pending !== null) {
            return ['status' => 'waiting', 'request' => $pending, 'calls' => $calls];
        }

        return [
            'status' => 'finished',
            'calls' => $calls,
            'result' => [
                'kind' => $result->kind(), 'reason_code' => $result->reasonCode(), 'field_errors' => $result->fieldErrors(),
                'data' => $result->data(), 'outcomes' => $result->outcomes(),
            ],
        ];
    }
}
