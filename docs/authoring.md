# Author a package

Run `./dev-kit new acme/my-pos my-pos`. Edit `workspace/my-pos`. Use `src/` for runtime PHP, `schemas/` for JSON contracts and `ui/` for compiled static screens. Use the tools template for a standalone action and the reference template for a complete order flow.

## Files

- `integration.json`: identity/version/runtime, operations, schema references and optional UI declaration.
- [`scenarios.json`](testing-and-submission.md#bundled-scenarios) contains synthetic cases for every operation. The default tools and reference templates include working examples.
- [`host-requirements.json`](profile-descriptors.md#release-scoped-declarations-contract-version-2) can declare the package's managed endpoints, connection checks and callback policies.
- `composer.json` plus `composer.lock`: reproducible supported graph. The local standard profile currently supports dependency-free PHP with `require.php: ^8.4`, no third-party packages, install hooks or repositories.
- `src/runtime.php`: an operation-to-handler map. Handlers accept `Invocation` and `Services`, returning `Result`.
- `schemas/*.json`: supported input/output, configuration, credential and typed resource definitions.
- `ui/`: optional static HTML/JS/CSS. Build frontend source before export; do not ship `node_modules` or a frontend server.

## Manifest fields

| Field | Meaning |
| --- | --- |
| `manifest_version` | Shape version; v2 adds configuration, credential, resource and UI declarations |
| `package_id`, `publisher` | Assigned `publisher/package` identity; namespace must agree |
| `integration_key`, `vendor_family` | Stable selector and vendor grouping; avoid core reserved identifiers |
| `version` | Immutable release version; changed bytes require a new version |
| `sdk_version`, `protocol_version` | Compatible SDK and invocation protocol |
| `runtime` | Entrypoint, PHP, extensions and execution profile |
| `operations` | Unique key, handler descriptor, input/output schema paths and capabilities |
| `capabilities` | Requested required/optional governed capabilities; declarations do not grant authority |
| `configuration_schema` | Safe nonsecret connection values |
| `credential_schema` | Host-owned secret inputs |
| `resource_schemas` | Typed mapping/action resources |
| `ui` | Static-v1 entrypoint and supported surfaces |
| `api_permissions` | Optional list of vendor API permissions shown at setup and during health checks |
| `health` | Set to `true` with a `health.probe` operation or `false` when unavailable |
| `order_fields` | Optional inputs requested for `orders.submit` from the host contract |
| `bridge` | Optional `schemas/bridge.json` for a registered API connector |
| `support` | Support email and documentation URL |

Use the checked-in contract and examples for exact shapes and limits. The supported schema subset is deliberately bounded; arbitrary JSON Schema references/keywords are not guaranteed. Validate definitions before building forms around them.

Never embed `.env`, credentials, Git metadata, binaries or unsupported dependencies. Export outside the source directory. The packager rejects unsafe content rather than silently producing an installable-looking artifact. The scaffolder generates a matching lock content hash; manual dependency/identity changes must retain a correct lock.

Development directories (`tests`, `test`, `fixtures`, `dev-fixtures`, `var`, `dist`, `coverage`, `node_modules`) and Git/editor/CI metadata are excluded. Frontend package-manager manifests/locks and export reports are also excluded. Put runtime-required lookup JSON under `src/` or `resources/`, not an excluded development directory. Declaring an excluded path as an entrypoint/schema fails export. `.env` is refused rather than packaged.

The reference scaffolder also creates a companion fixture in `dev-fixtures/` for interactive setup, mapping and callback examples. Edit it to model your vendor and reload the workbench. It stays on your machine. The bundled checks run directly from `scenarios.json` without a companion fixture.

## Add a tool

The default `tools` template runs offline. Open its connection in the workbench and run `inventory.refresh` with `{}` under **Integration tools**. To add another function, declare a unique key in `integration.json` under `operations` and add the same key to the array in `src/runtime.php`.

```json
{
  "key": "inventory.count",
  "tool": {
    "label": "Count stock",
    "page": "Inventory",
    "section": "Stock",
    "schedule": "0 6 * * *",
    "webhook": "inventory.changed"
  }
}
```

```php
'inventory.count' => static function (Invocation $call): Result {
    $input = $call->input();
    return new Result('success', 'inventory.counted', ['trigger' => $input['trigger']]);
},
```

- A label creates a queued action. Omit the page to show it inline. Use `action: false` for background-only work, `queue: false` for an immediate manual action, and `delay` in seconds for queued actions, schedules or order events.
- A schedule uses five UTC cron fields. The hosted scheduler queues one run per due connection per minute. The local workbench simulates manual runs.
- A webhook name creates an endpoint option on the connection. Sign the raw request body with HMAC-SHA256 and send the lowercase hexadecimal digest in `X-HMAC-Signature`. The handler receives `events` and a `receipt_handle`. Choose `authentication` to use basic or header-secret authentication instead.
- Use `event` for `order.status.changed`, `order.fulfillment.changed` or a [reshipment event](orders-and-mapping.md#reshipments). The host contract lists supported names in `manifest.tool.events`.
- Manual forms use an inline `input` schema with the same flat field types as the settings schema. Read `values`, `config` and `trigger` from the input. Keep required inputs on manual-only tools.
- Declare the host calls in `services`. For example, to read approved shipping data, request `resources.read` with `{"resource":"mapping","key":"shipping_mapping","reference":"ground"}`. Create the corresponding mapping fixture in the workbench.
- In a v2 manifest, declare up to 64 unique, case-sensitive permissions with `"api_permissions": [{"id":"orders.write","level":"required","purpose":"Submit orders."}]`. Use the vendor’s exact ID (up to 100 characters), a plain-text purpose (up to 140 characters) and a level of `required`, `recommended` or `optional`. This is guidance for the pharmacy and grants no access.
- Return a map in `health.probe` result data, for example `"data":{"api_permissions":{"orders.write":false}}`. Report true for granted and false for denied. Omit permissions you cannot check so the pharmacy sees “Not verified”. Only explicit denials of required permissions fail an otherwise successful check. Undeclared IDs and non-booleans are ignored. Keep credentials and raw responses out of results.
- Declare `health.probe` with `"health": true`, or omit the probe and declare `"health": false`. Keep `configuration.validate`. The host retains independent connection verification for remote accounts.
- Return `success` with a stable, non-sensitive reason code. Run history contains metadata only. Check the vendor before repeating an operation with an unknown outcome.

The [host contract](../contracts/host-v1.json) publishes the tool JSON Schema at `manifest.tool.schema`, optional order fields, triggers, host services and limits. Download the same definitions from the UniScript website at `/docs/pos`. Include each declared service in at least one case for that tool.

## Add a form for a registered API connector

Skip this step for ordinary tools. If UniScript has registered a managed connector for your package, add `"bridge": "schemas/bridge.json"` to your v2 manifest. Request the connector's transport profile in `host-requirements.json` and declare its handler key in `operations`. Create `schemas/bridge.json` with the five fields below.

```json
{
  "profile": "acme.api",
  "operation": "acme.api.execute",
  "default": "findPatient",
  "notice": "Search by patient email.",
  "controls": {
    "findPatient": {
      "parameters.query.email": { "label": "Email", "type": "email" }
    },
    "currentAccount": {}
  }
}
```

The host opens the `default` API operation and displays the plain-text `notice` (up to 500 characters). Key `controls` by API operation ID and then by dotted field path. Use `{}` for an operation with no controls. IDs start with a letter and allow letters, digits and underscores. Field paths also allow numeric segments such as `body.0.id`. Avoid `constructor`, `prototype` and `__proto__` in either.

Each field needs a plain-text `label` of 1–120 characters. Choose a `type` of `text`, `email`, `tel` or `pdf`, list choices in `options` (1–120 characters per choice), or use a host picker via `source` (`order`, `patient`, `prescription` or `webhook`). Set `optional` or `multiple` to a boolean as needed. Use `exclude` with another field's path to prevent selecting the same value twice.

Keep the file within 65,536 bytes. These hints describe a form. UniScript still verifies the registered package, operation and transport profile and controls access to the vendor. You can include a [static UI](ui.md) in the same ZIP.
