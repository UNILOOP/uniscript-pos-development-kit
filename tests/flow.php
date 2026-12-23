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

echo json_encode(['result' => 'passed', 'assertions' => $assertions], JSON_THROW_ON_ERROR)."\n";
