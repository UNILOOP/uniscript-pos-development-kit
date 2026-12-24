<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use UniScript\Integration\Manifest;
use UniScript\PosSdk\Flow\Flow;
use UniScript\PosSdk\Flow\FlowData;
use UniScript\PosSdk\Flow\Formats;
use UniScript\PosSdk\Package;
use UniScript\PosSdk\Testing\TestHost;

$assertions = 0;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (! $condition) {
        throw new RuntimeException('flow_test_failed:'.$label);
    }
};

// Formats
foreach ([
    ['phone10', '+1 (212) 555-0100', '2125550100'], ['phone10', '555-0100', null], ['ndc11', '1234-5678-90', '01234567890'], ['ndc11', '12345', null],
    ['zip5', '10001-1234', '10001'], ['whole_number', '30.0000', 30], ['number', '1.2500', 1.25], ['whole_number', '1.5', null], ['npi', '1234567890', null], ['npi', '1234567893', '1234567893'],
    ['remaining_words', 'Example Multi Part', 'Multi Part'], ['date', '2026-02-30', null],
] as [$name, $value, $expected]) {
    $check(Formats::apply(['name' => $name], $value) === $expected, 'format_'.$name);
}
$check(Formats::apply(['name' => 'date', 'to' => 'm/d/Y'], '1990-01-02') === '01/02/1990', 'date_is_not_shifted');

// Order data must never become a secret placeholder.
$data = new FlowData(['order' => ['note' => 'x {{vault.api_key}}', 'items' => [['a' => 1], ['a' => null]]]], static fn (): ?array => null);
$check(! str_contains(json_encode($data->build([['to' => 'note', 'value' => ['source' => 'field', 'path' => 'order.note']]])), '{{'), 'order_data_is_inert');
$list = $data->build([['to' => 'rows', 'each' => 'order.items', 'rows' => [['to' => 'a', 'required' => true, 'value' => ['source' => 'field', 'path' => 'item.a']]]]]);
$check($list === ['rows' => [['a' => 1]]] && $data->missing() === [['path' => 'order.items.1.a', 'reason_code' => 'required']], 'missing_field_names_the_line');

// One definition finds products for staff and copies the whole list, page by page.
$lists = ['version' => 1, 'connection' => ['address' => ['sandbox' => 'https://lists.example.com']], 'flows' => [], 'searches' => [
    'product' => ['request' => ['method' => 'GET', 'path' => '/products', 'query' => [
        ['to' => 'q', 'value' => ['source' => 'field', 'path' => 'search.text']], ['to' => 'page', 'value' => ['source' => 'field', 'path' => 'search.page']], ['to' => 'size', 'value' => ['source' => 'field', 'path' => 'search.limit']],
    ]], 'list' => 'response.items', 'reference' => ['source' => 'field', 'path' => 'item.id'], 'name' => ['source' => 'field', 'path' => 'item.title'], 'paging' => 'pages',
        'details' => [['to' => 'ndc', 'value' => ['source' => 'field', 'path' => 'item.ndc']]],
        'values' => [['to' => 'product_code', 'value' => ['source' => 'field', 'path' => 'item.id']], ['to' => 'route', 'value' => ['source' => 'fixed', 'value' => 'ORAL']]]],
    'patient' => ['request' => ['method' => 'GET', 'path' => '/patients'], 'list' => 'response.patients', 'reference' => ['source' => 'field', 'path' => 'item.id'], 'name' => ['source' => 'field', 'path' => 'item.name'],
        'paging' => 'cursor', 'next' => ['source' => 'field', 'path' => 'response.next']],
]];
$listHost = static fn (): TestHost => TestHost::forPackage(Flow::define(Package::define(), $lists))->fakeHttp([
    'GET */products*' => static function (array $request): array {
        parse_str((string) parse_url($request['hydrated_url'], PHP_URL_QUERY), $query);
        $query += $request['options']['query'] ?? $request['query'] ?? [];

        return TestHost::jsonResponse(['items' => match (true) {
            isset($query['q']) => [['id' => 7, 'title' => 'Tablet', 'ndc' => 11122]],
            (int) $query['page'] === 2 => [['id' => 9, 'title' => 'Cream']],
            default => [['id' => 7, 'title' => 'Tablet'], ['id' => 8, 'title' => 'Syrup']],
        }]);
    },
    'GET */patients' => TestHost::jsonResponse(['patients' => [['id' => 1, 'name' => 'Ann Ray'], ['id' => 2, 'name' => 'Bo Lee']], 'next' => 'abc']),
]);
$found = $listHost()->dispatch('catalog.search', ['query' => 'tab', 'limit' => 25])->data()['items'];
$check($found === [['remote_id' => '7', 'display_name' => 'Tablet', 'ndc' => '11122', 'mapping_values' => ['product_code' => 7, 'route' => 'ORAL']]], 'product_search_fills_fixed_and_their_values');
$listHost()->dispatch('catalog.sync', ['limit' => 2])->assertOutcomeEmitted('catalog.page_synced', static fn (array $payload): bool => count($payload['items']) === 2 && $payload['has_more'] === true && $payload['next_cursor'] === '2');
$listHost()->dispatch('catalog.sync', ['limit' => 2, 'cursor' => '2'])->assertOutcomeEmitted('catalog.page_synced', static fn (array $payload): bool => $payload['items'][0]['remote_id'] === '9' && $payload['has_more'] === false);
$listHost()->dispatch('entity.list', ['entity_kind' => 'patient', 'limit' => 20])->assertOutcomeEmitted('entity.candidates', static fn (array $payload): bool => count($payload['candidates']) === 2 && $payload['next_cursor'] === 'abc');
$listHost()->dispatch('entity.search', ['entity_kind' => 'patient', 'query' => 'lee', 'limit' => 20])->assertOutcomeEmitted('entity.candidates', static fn (array $payload): bool => array_column($payload['candidates'], 'external_reference') === ['2']);
$listHost()->dispatch('entity.search', ['entity_kind' => 'prescriber', 'query' => 'lee'])->assertKind('unsupported_operation');
$assertions += 5;

// A new key goes into the vault, and a task that counts days waits until they have passed.
$renewing = ['version' => 1, 'connection' => ['address' => ['sandbox' => 'https://keys.example.com']], 'flows' => []];
$renewing['flows']['schedule:renew'] = ['title' => 'Replace the key', 'cron' => '0 8 * * *', 'every_days' => 25, 'steps' => [
    ['id' => 'new_key', 'type' => 'request', 'effect' => 'submit', 'method' => 'POST', 'path' => '/keys', 'renews' => [['secret' => 'api_token', 'from' => 'response.token']]],
]];
$keyRequests = 0;
$keyAnswer = ['token' => 'token-value-2'];
$renewHost = TestHost::forPackage(Flow::define(Package::define(), $renewing))->withVaultSecrets(['api_token' => 'token-value-1'])
    ->fakeHttp(['POST *keys' => static function () use (&$keyRequests, &$keyAnswer): array {
        $keyRequests++;

        return TestHost::jsonResponse($keyAnswer);
    }]);
$renewHost->dispatch('schedule.tick', ['schedule_key' => 'renew'], ['idempotency_key' => 'day-1'])->assertKind('success');
$notDue = $renewHost->dispatch('schedule.tick', ['schedule_key' => 'renew'], ['idempotency_key' => 'day-2']);
$check($notDue->reasonCode() === 'schedule.not_due' && $keyRequests === 1, 'task_waits_for_its_days');
$renewHost->dispatch('schedule.tick', ['schedule_key' => 'renew', 'cursor' => 'run_now'], ['idempotency_key' => 'day-3'])->assertKind('success');
$check($keyRequests === 2, 'task_can_run_now');
$keyAnswer = ['message' => 'ok'];
$missing = $renewHost->dispatch('schedule.tick', ['schedule_key' => 'renew', 'cursor' => 'run_now'], ['idempotency_key' => 'day-4']);
$check($missing->kind() === 'temporary_failure' && $missing->reasonCode() === 'flow.new_key.key_missing', 'missing_new_key_is_a_failure');

// A package may ask pharmacies for nothing at all. Its empty schema has to stay an object.
$check(Manifest::resolveSchema(dirname(__DIR__), ['type' => 'object', 'properties' => [], 'required' => []])->properties instanceof stdClass, 'empty_settings_stay_an_object');

// Keys, the token and other values of the sign-in answer go wherever the system wants them, in every request.
$secret = static fn (string $path): array => ['source' => 'secret', 'path' => $path];
$signIn = static fn (string $path): array => ['source' => 'token', 'path' => $path];
$connected = static fn (array $connection, string $method = 'POST'): array => ['version' => 1, 'connection' => ['address' => ['sandbox' => 'https://api.example.com'], ...$connection], 'flows' => ['action:send' => ['steps' => [
    ['id' => 'send', 'type' => 'request', 'effect' => $method === 'GET' ? 'read' : 'prepare', 'method' => $method, 'path' => '/send', ...($method === 'GET' ? [] : ['body' => [['to' => 'note', 'value' => ['source' => 'fixed', 'value' => 'hi']], ...($connection['step'] ?? [])]])],
]]]];
$sent = [];
$tokens = 0;
$accept = static fn (int $attempt): int => 200;
$send = static function (array $flows) use (&$sent, &$tokens, &$accept): object {
    $sent = [];
    $tokens = 0;

    return TestHost::forPackage(Flow::define(Package::define(), $flows))
        ->withVaultSecrets(['facility_key' => 'facility-1', 'client_secret' => 'client-1', 'oauth_access_token' => 'oauth-1'])
        ->fakeHttp([
            'https://api.example.com/login*' => static function (array $request) use (&$sent, &$tokens): array {
                $sent['login'] = $request;
                $tokens++;

                return TestHost::jsonResponse(['data' => ['token' => 'token-'.$tokens, 'session' => ['id' => 9000 + $tokens]]]);
            },
            'https://api.example.com/send*' => static function (array $request) use (&$sent, &$accept): array {
                $sent['send'][] = $request;

                return TestHost::jsonResponse(['ok' => true], $accept(count($sent['send'])));
            },
        ])->dispatch('action.invoke', ['action_key' => 'send'], ['idempotency_key' => 'send-1']);
};
$send($connected([
    'auth' => ['type' => 'api_key', 'keys' => [['name' => 'X-Key', 'secret' => 'facility_key'], ['name' => 'auth.key', 'secret' => 'client_secret', 'in' => 'body']]],
    'headers' => [['to' => 'X-Version', 'value' => ['source' => 'fixed', 'value' => '2']]], 'body' => [['to' => 'facility', 'value' => $secret('facility_key')]],
]));
$check($sent['send'][0]['hydrated_body'] === ['facility' => 'facility-1', 'auth' => ['key' => 'client-1'], 'note' => 'hi'], 'keys_and_shared_fields_in_the_body');
$check($sent['send'][0]['hydrated_headers'] === ['X-Version' => '2', 'X-Key' => 'facility-1'], 'shared_headers_and_key_header');

$tokenAuth = ['type' => 'token', 'token' => 'response.data.token', 'values' => [['key' => 'session_id', 'from' => 'response.data.session.id']], 'request' => [
    'method' => 'POST', 'path' => '/login', 'body_type' => 'json', 'headers' => [['to' => 'X-Facility', 'value' => $secret('facility_key')]], 'body' => [['to' => 'secret', 'value' => $secret('client_secret')]],
]];
$send($connected(['auth' => [...$tokenAuth, 'name' => 'X-Auth', 'prefix' => 'Token '], 'headers' => [['to' => 'X-Session', 'value' => $signIn('session_id')]], 'step' => [['to' => 'access', 'value' => $signIn('token')]]]));
$check($sent['login']['hydrated_headers']['X-Facility'] === 'facility-1' && $tokens === 1, 'sign_in_request_has_its_own_headers');
$check($sent['send'][0]['hydrated_headers'] === ['X-Session' => '9001', 'X-Auth' => 'Token token-1'] && $sent['send'][0]['hydrated_body'] === ['note' => 'hi', 'access' => 'token-1'], 'sign_in_values_reach_headers_and_body');

// When the token has ended, the retry carries the new token and the values that came with it.
$accept = static fn (int $attempt): int => $attempt === 1 ? 401 : 200;
$send($connected(['auth' => [...$tokenAuth, 'in' => 'none'], 'headers' => [['to' => 'X-Session', 'value' => $signIn('session_id')], ['to' => 'X-Auth', 'value' => $signIn('token')]]], 'GET'));
$check($tokens === 2 && $sent['send'][1]['hydrated_headers'] === ['X-Session' => '9002', 'X-Auth' => 'token-2'], 'retry_uses_the_new_sign_in');
$accept = static fn (int $attempt): int => 200;
$send($connected(['auth' => ['type' => 'oauth', 'in' => 'body', 'name' => 'access_token']]));
$check($sent['send'][0]['hydrated_body'] === ['access_token' => 'oauth-1', 'note' => 'hi'] && $sent['send'][0]['hydrated_headers'] === [], 'oauth_token_in_the_body');
// What a pharmacy filled in is sent. When it left an optional setting empty, the package's own value is.
$setting = ['source' => 'field', 'path' => 'settings.speed', 'otherwise' => ['source' => 'fixed', 'value' => 'Ground']];
$filled = $connected(['auth' => ['type' => 'none'], 'headers' => [['to' => 'X-Speed', 'value' => $setting]], 'body' => [['to' => 'speed', 'value' => $setting]]]);
foreach ([[['speed' => 'Overnight'], 'Overnight'], [[], 'Ground']] as [$settings, $expected]) {
    $filledHost = TestHost::forPackage(Flow::define(Package::define(), $filled))->withConfig($settings)->fakeHttp(['*' => TestHost::jsonResponse(['ok' => true])]);
    $filledHost->dispatch('action.invoke', ['action_key' => 'send'], ['idempotency_key' => 'send-1'])->assertKind('success');
    $filledHost->assertHttpSent('POST', '*', static fn (array $request): bool => $request['hydrated_headers']['X-Speed'] === $expected && $request['hydrated_body']['speed'] === $expected);
    $assertions++;
}
$injected = new FlowData(['order' => ['note' => '{{sign_in.token}}']], static fn (): ?array => null);
$check(! str_contains((string) $injected->value(['source' => 'field', 'path' => 'order.note']), '{{'), 'order_data_cannot_ask_for_the_token');

echo json_encode(['result' => 'passed', 'assertions' => $assertions], JSON_THROW_ON_ERROR)."\n";
