# Vendor profiles and onboarding

The package runtime has no direct vendor network access. `http.request` selects a trusted host profile; it does not accept an arbitrary URL or authorization header. A manifest is a request for capabilities, not permission to create them.

## Information to prepare

Provide your assigned publisher/package identity, vendor/environment base URLs, allowed methods/path templates, operation mapping, account identifiers, authentication scheme and secret field bindings, request/response schemas, response acceptance/reference extraction, timeouts/body limits/idempotency behavior, reconciliation procedure, and callback authentication/account/reference/event fields.

Describe which API calls are required for health versus optional features. A health probe should require only the access needed for the integration's essential behavior; an unrelated note/shipping listing privilege should not block the connection by accident.

## Three distinct approvals

1. Publisher ownership assigns a namespace.
2. Host profile review registers endpoint/authentication/account/inbound/certification policies.
3. Release review approves the exact source/build/certification/deployment artifacts.

Pharmacy self-service setup after a reviewed release is separate. Do not require pharmacy-side approval for a workflow whose host policy explicitly allows self-service; do not bypass release review in package JavaScript.

## Generic local testing

Bundle [synthetic scenarios](testing-and-submission.md#bundled-scenarios) in `scenarios.json` to model success, auth failure, validation rejection, rate limiting, malformed responses, timeout, accepted-then-lost and reconciliation. Run `./dev-kit scenarios my-pos`. Interactive fixture profiles stay local. Keep live credentials outside both files.

The current host registry remains governed. A structurally valid ZIP can still have unmet publisher/profile requirements. The export report calls these out; resolve them with UniScript before deployment. If an integration needs an unsupported authentication/protocol/operation, extend the versioned host contract and conformance tests instead of shipping a private workaround.

External sandbox requests require explicit configuration and authorization. Default kit tests never contact a real vendor, process a payment or create a real prescription.

## Managed tool requests

Declare `http.request` in the tool's services. Include a version 2 `host-requirements.json` with a transport profile bound to your operation, a verification profile, inbound definitions and a self-service policy. Use `success_policy` of `tool_json` on the tool transport. Keep authentication and the HTTPS origin in the reviewed host profile. Credentials belong to the connection.

```php
$reply = $services->request('http', 'request', [
    'profile' => 'inventory.read',
    'operation_key' => $call->operation(),
    'idempotency_key' => $call->idempotencyKey(),
    'parameters' => ['query' => ['store' => $call->input()['config']['store_id']]],
]);
```

For reads, supply a closed `query_schema` for any variable GET fields. Fixed fields cannot be overridden. For writes, pass `parameters` as an empty array and a `body` matching the profile's `body_schema`. The host returns `status` of `accepted` and redacted JSON in `data` on success. An accepted write replay has `replayed: true` without the original data. Unknown writes require reconciliation. A tool never receives an order acceptance handle.
