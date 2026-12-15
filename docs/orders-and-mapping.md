# Mapping, orders and actions

## Catalog mapping

`catalog.preview` returns proposals; the host owns catalog imports. Typed resource schemas describe order/product, status and shipping mappings. The host validates values, creates immutable revisions and detects stale edits using expected revisions.

The current active routing connection supplies the drug item's mapping view. Draft, replaced and retired connection versions must not create duplicate mapping panels. Existing orders retain their original mapping, configuration, execution and credential pins.

Test invalid product IDs, missing required mappings, unsupported resource fields, stale saves and cross-connection access. Changing a schema during an upgrade must report incompatible values rather than silently discard them.

Mapping field rules are exported from the actual host as `manifest.mapping_schema_policy` in `contracts/host-v1.json`. They apply recursively to `order_mapping`, `status_mapping` and `shipping_mapping`, including array item objects. Mapping schemas cannot declare fields reserved for host controls (`approval_status`, `version`, `reference_handle`, `reference_type`, `mapping_handle`), credential-looking fields such as `api_key` or `client_secret`, or any exact field name from the package's credential schema. Product/service identifiers such as `mapped_id` and `vendor_product_key` remain valid when they are not credential fields. Put vendor secrets in `credential_schema`; an embedded mapping screen must use host credential controls rather than saving secrets as mapping values.

The kit rejects an unsafe mapping schema before building or exporting, and the internal ZIP inspector rejects it before release processing. Errors include the offending field path, such as `order_mapping.products[].api_key`, and explain how to move secrets to the correct control. Ordinary package storage/reference schemas and vendor wire schemas keep their separate validation rules; these mapping restrictions do not reinterpret a vendor's CamelCase HTTP fields.

## Canonical orders

Start with synthetic fixtures in `fixtures/`, not real patient exports. Package input is a host snapshot, not an arbitrary database model. Validate patient/prescriber/contact/address/medication/product/shipping/quantity fields as required by the vendor. Do not invent defaults that change clinical meaning.

### Medication lines

Each entry of `order.medications` is one line to dispense. The host sends these fields:

| Field | Type | Notes |
| --- | --- | --- |
| `line_key`, `medication_handle`, `line_number` | string, string, integer | Stable identity of the line. A package component line has `package_component: true` and its own `line_key`. |
| `name` | string or null | The pharmacy's own catalog label for the item, at most 240 characters. It is a default, not the vendor's product name. |
| `identity` | object | `kind` (`catalog_item`, `supply`, `compound`, `custom`) and opaque handles. Never a database id. |
| `quantity` | decimal string | For example `"30"` or `"0.2500"`. Convert it yourself; do not require a JSON number. |
| `quantity_unit` | string or null | |
| `days_supply` | integer string | For example `"30"`. |
| `refills` | integer | |
| `directions` | string or null | |
| `date_written` | `YYYY-MM-DD` or null | |
| `is_otc`, `source_type`, `rx_type` | boolean, string, string | |
| `mapping` | object | The approved values of your own `order_mapping` schema for this item. |

There is no `description` field. If the vendor needs an exact product name, or any other per-item value the pharmacy keeps in its POS, declare it in your `order_mapping` schema and prefer it over the host default:

```php
$description = $line['mapping']['description'] ?? $line['name'] ?? '';
```

The sample orders in `fixtures/` are for local development. Where a sample shows a number and this table says string, the table describes what the host sends.

The flow is validation → immutable dispatch → governed HTTP request → recorded remote outcome → host acceptance or recovery. Reusing the same command/idempotency identity must not create another vendor order. If acceptance may have occurred before a timeout, reconcile; do not blindly retry submission.

The workbench uses the generic reference integration first. Vendor-specific fixtures can exercise a different package without modifying workbench UI or adding vendor conditionals. LifeFile compatibility is a separate fixture run, not a prerequisite for a developer's own package.

The embedded `order.read` DTO separates canonical order state from runtime delivery. Its `status` uses the host's exported `ui.order_statuses` enum; `delivery_status` is the original invocation status, derived from `runtime.result_statuses`, rather than a result kind. Nonacceptance leaves the synthetic canonical order `queued_for_pos`: validation rejection has delivery `rejected`, temporary/permanent failure has delivery `failed`, and an unknown remote outcome has delivery `unknown`. Host-owned diagnostics retain the result kind and reason separately. A successful reconciliation creates its own action receipt; it does not rewrite the original submission outcome, advance a queued order automatically or authorize delivery callbacks for an unaccepted source. This mirrors UniScript's review boundary without reproducing its private clinical workflow.

## Reshipments

To support replacements, add `orders.reship` alongside `orders.submit` in a v2 manifest. Register its handler and allow the operation on a managed transport in `host-requirements.json`. See the [reference handler](../examples/reference/src/runtime.php) and [three offline cases](../examples/reference/scenarios.json). Omit the operation to leave replacement handling with the pharmacy.

When the pharmacy sends an approved request, the host supplies the canonical 1.1 order input with only the approved lines, quantities and destination. Both `order_id` and `order.order_id` identify the replacement request. Use `reshipment.request_uuid`, `version`, `source_order_uuid`, `reason` and the optional `original_reference_handle` to distinguish it from the source order. For partial quantities, the pharmacy confirms the replacement days’ supply before sending. Every replacement line carries zero refills. Do not reconstruct the original order or resend its full quantities.

Choose one behavior in your package. You can create a new vendor order or call a vendor's replacement endpoint. For a path that requires the original reference, pass `reshipment.original_reference_handle` as `parameters.external_reference_handle` and reject missing handles before making a call. Use the host's idempotency key on `http.request`. Return `remote_acceptance` with the resulting `external_reference_handle` only after confirmed acceptance. For an ambiguous response, return `unknown_remote_outcome` with `resubmit_allowed: false` and reconcile before any retry. Acceptance alone never confirms dispensing or shipping. Staff record the replacement shipment on the linked fulfillment order. Replacement callbacks without a distinct, verified dispatch stay in review, including callbacks that reuse the original POS reference.

For notifications, a tool can subscribe with `"event": "reshipment.approved"`. Supported events are `reshipment.requested`, `reshipment.approved`, `reshipment.dispensed`, `reshipment.shipped`, `reshipment.cancelled` and `reshipment.failed`. Use the dedicated `orders.reship` handler for the vendor submission to avoid double sends.

## Documents and controlled prescriptions

Documents are bounded scoped resources, not filesystem paths. Enforce declared MIME/size/authorization requirements and avoid logging base64 document payloads. A local test file does not certify antivirus scanning or clinical validity.

The mini-host currently blocks controlled submissions before invoking any package, including packages that ignore controlled flags. It has no host-owned EPCS verification contract. An empty array, signed-looking payload/signature, attestation hashes or caller-supplied verification metadata cannot claim that verification has happened. Declared controlled flags, controlled medication schedules and controlled host-selected mappings are rejected; `verified_signed_payload` claims are unsupported even when a controlled flag is omitted. Use non-controlled synthetic fixtures for end-to-end workflows and test controlled rejection paths. A future verified controlled workflow must be introduced through an actual host-owned contract rather than EPCS emulation in this kit.

## Actions and views

Status/shipping or vendor-extension actions require declared handlers, typed input, host authorization/capabilities and accepted-order reference scope. Canonical status/shipping choices come from published `status_mapping` and `shipping_mapping` resources, keyed by canonical code with a `vendor_code` value. The host supplies the owned order reference, applies the declared vendor input schema and injects the mapped service; callers cannot supply a raw service or reference. Mutations use an expected action revision and UUID idempotency key, return immutable receipts, and block new mutations after an unknown outcome until reviewed. Vendor acceptance does not itself change the canonical lifecycle. Order screens are read-only projections. An action button in an iframe cannot introduce an undeclared mutation.

Show accepted/rejected/pending/unknown outcomes accurately. Fulfillment views project current-route parcels with safe carrier/status/presence fields. Pharmacy and sender views share these safe facts; neither receives credentials, clinical snapshots or raw provider/tracking identifiers.

Pharmacy order screens can request `order.corrections.read`, save an order-bound mapping revision and open native secure connection controls through `order.setup.open`. These actions never resend the order, change its route or replace its pinned submission. Unknown remote outcomes require reconciliation. Sender screens stay read-only. See [the UI reference](ui.md#correcting-setup-and-mappings-from-an-order) for schemas, authorization and a complete example.
