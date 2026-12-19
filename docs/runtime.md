# Runtime and host functions

The entrypoint returns handlers receiving immutable `Invocation` and scoped `Services`. Read `input()`, `operation()` and `idempotencyKey()`. Return `Result`. Do not write protocol output to stdout, access host files or connect directly to vendors.

## Operation catalog

| Operation | Responsibility |
| --- | --- |
| `identity.describe` | Describe adapter without vendor access |
| `configuration.validate` | Validate settings without side effects |
| `health.probe` | Bounded auth/access/health check |
| `connection.test` | Verify required access without creating a prescription |
| `catalog.preview` | Propose rows for host import |
| `reference.refresh` | Refresh versioned reference data |
| `orders.validate` | Validate canonical order before submission |
| `orders.submit` | One governed submission with durable acceptance semantics |
| `orders.reship` | Optional [approved replacement](orders-and-mapping.md#reshipments) with separate identity and acceptance evidence |
| `orders.reconcile` | Resolve uncertainty without blindly resubmitting |
| `orders.status.update` | Authorized status action for an accepted order |
| `orders.shipping.update` | Authorized shipping action for an accepted order |
| `inbound.decode` | Decode authenticated receipt into proposals, not direct mutations |

Declare only implemented operations. Vendor extensions require schemas, fixtures and independent trusted certification recipes. A runtime operation does not automatically become an iframe action.

## Envelope and results

Protocol 1 binds invocation/command/attempt/correlation, package/execution/connection/organization/location/environment/actor, operation, schema/routing/configuration/mapping/credential revisions, idempotency key, deadline, request budget, JSON input and opaque service grant. Scope is host-owned; package arguments cannot widen it. Every service call consumes the finite budget and must finish before deadline.

Host-supported result kinds: `success`, `remote_acceptance`, `validation_rejection`, `unsupported_operation`, `temporary_failure`, `permanent_failure`, `unknown_remote_outcome`. Use stable reason codes and path-based validation errors without sensitive values.

Unknown remote outcomes must prevent automatic resubmission and provide reconciliation. A timeout is not a confirmed rejection. A result does not authorize billing, canonical mutation or broader grants.

## All host functions

### Protocol 1

Use `Services::request($service, $action, $arguments)`:

| Function | Contract |
| --- | --- |
| `storage.read` | Read allowed scoped key |
| `storage.write` | Bounded JSON write with expected revision; stale writes fail |
| `resources.read` | Authorized typed resource/opaque handle from current invocation |
| `commands.propose` | A `normalized_event` proposal bound to the authenticated inbound receipt; the host validates and applies it |
| `http.request` | Registered profile plus allowed operation, bounded parameters/body; host owns auth and egress |

### Protocol 2

Protocol 2 packages (`sdk_version: "^2.0"`, `protocol_version: "2"`) invoke typed host services via the POS SDK v2 clients or `Services::request($service, $action, $arguments)`:

| Function | Contract |
| --- | --- |
| `storage.get` | Read scoped key-value record and current revision |
| `storage.put` | Bounded JSON write with optional optimistic `expected_revision` |
| `storage.delete` | Delete scoped key-value record with optional `expected_revision` |
| `resources.read` | Read host-scoped mapping, catalog, or external reference handle |
| `crypto.hmac` | Compute host-side HMAC using a connection or endpoint credential field |
| `crypto.verify_hmac` | Constant-time HMAC verification against a host-owned secret |
| `crypto.verify_secret` | Constant-time secret equality check against a host-owned secret |
| `crypto.jwt_sign` | Sign a short-lived JWT on the host and return an opaque token handle |
| `crypto.derive_key` | Derive a key on the host (HKDF/PBKDF2) and return only an opaque key handle |
| `crypto.encrypt` | Encrypt plaintext on the host using a host-owned credential or derived key handle |
| `crypto.decrypt` | Decrypt ciphertext on the host using a host-owned credential or derived key handle |
| `crypto.jwe_encrypt` | Encrypt plaintext into compact JWE using a host-owned credential key |
| `crypto.jwe_decrypt` | Decrypt compact JWE on the host using a host-owned credential key |
| `http.send` | Policy-enforced outbound HTTP request through host egress proxy with secret injection |
| `http.acquire_token` | Acquire and cache an outbound auth token on the host, returning an opaque handle |
| `http.invalidate_token` | Evict a cached outbound auth token handle on the host |
| `documents.resolve_prescription_pdf` | Resolve an authorized prescription PDF handle/bytes for the current order |
| `documents.render_pdf` | Render a bounded structured or HTML specification to a sanitized PDF on the host |
| `commands.emit` | Emit typed Protocol 2 outcomes for host validation and state application |

`catalog.preview` returns typed proposals in its operation result; it does not submit a catalog command through `commands.propose`.

Use runnable examples and contract tests for exact argument/results. Arbitrary URLs, scope IDs, raw credentials and authorization headers are not accepted. A local fixture response does not register a production endpoint.

Payload/frame limits are finite. Larger document allowances are separately governed host profiles, not a default permission for all packages.
