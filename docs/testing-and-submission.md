# Testing and submission

## Test layers

| Layer | Proves |
| --- | --- |
| Source/schema/archive | Supported definitions, safe paths, deterministic bytes and lock consistency |
| SDK/runtime tests | Protocol bounds, grants, resources, failures and real container isolation |
| Workbench workflow | Synthetic configuration/probes/activation, overrides, mappings, orders, callbacks and upgrades |
| Browser | Real compiled iframe screens, bridge, resize/theme, errors and sender read-only behavior |
| UniScript conformance | Identical ZIP against actual host validators/services/permissions/routing/application |
| Vendor sandbox | Actual external API behavior, separately authorized/configured |

Run `./dev-kit test` and `./dev-kit test --docker`. Changing TypeScript additionally requires Node bridge tests: `node --test tests/ui-bridge.test.mjs`. Browser QA must use the real package assets; a screenshot of a mock component is not sufficient.

LifeFile is an optional second compatibility fixture. Keep its repository separate. For the Docker-only test, point `POS_KIT_WORKSPACE` at a directory containing that checkout and set `UNISCRIPT_LIFEFILE_PACKAGE=/workspace/lifefile-v2` before `./dev-kit test --docker`. For host PHP, set that variable to the actual absolute checkout path. The test runner reports whether this optional fixture was requested; normal public CI has no LifeFile/private-repository dependency.

Exercise negative cases: expired sessions/grants, spoofed origins/nonces, stale revisions, wrong connection/sender/environment, missing mappings, disabled overrides, unsupported actions, malformed/oversized payloads, unknown acceptance and callback replay. Confirm restart/upgrade retention and old-order pins.

## Debugging

Use `./dev-kit logs` and safe invocation/receipt summaries. Distinguish source inspection, build, local readiness, runtime result and canonical application. A receipt can be accepted by HTTP and fail decoding later. A local probe can succeed while hosted evidence is stale.

Never log credentials, clinical snapshots, OAuth tokens, raw vendor references or document contents. Use request IDs, reason codes, opaque handles and hashes. Keep private local state out of support attachments.

## Export

```sh
./dev-kit package my-pos my-pos-1.0.0.zip
```

This creates `dist/my-pos-1.0.0.zip` and `dist/my-pos-1.0.0.zip.report.json`. Export performs two deterministic packages and a real safe archive inspection. It does not pretend to run runtime/host installation tests: those fields remain explicitly not-run in an export-only report.

Submit the exact ZIP with its hash, contract version/hash, test results, requested capabilities/profiles and upgrade notes. Do not re-ZIP a containing directory or include the development kit, `workspace`, `dist`, Git metadata or secrets.

Internal administration performs authoritative inspection, independent certification, approval and promotion. Verify the artifact hash matches your report. Do not claim production compatibility from an offline fixture run alone.

## Host parity jobs

UniScript's opt-in `external-package` suite uses this submodule or an explicit `POS_PACKAGE_KIT_PATH`. Real runtime tests require an explicitly disposable `uniscript_pos_packages_test_*` MySQL database and opt-in flags. Never point them at a developer's working database, dev or production. Ordinary application deployment remains independent of package repositories.

From a UniScript checkout, use an explicitly disposable MySQL database with an ephemeral loopback port. Wait for that database to become ready, then run the generic fixture before the separately checked-out LifeFile fixture:

```sh
APP_ENV=testing \
APP_CONFIG_CACHE=/tmp/uniscript-package-qa-no-config.php \
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$POS_KIT_TEST_DB_PORT" \
DB_DATABASE=uniscript_pos_packages_test_local \
DB_USERNAME="$POS_KIT_TEST_DB_USER" DB_PASSWORD="$POS_KIT_TEST_DB_PASSWORD" \
DB_URL= DB_SOCKET= CACHE_STORE=file SESSION_DRIVER=array \
QUEUE_CONNECTION=sync MAIL_MAILER=array STRIPE_DRIVER=fake \
AWS_EC2_METADATA_DISABLED=true POS_PACKAGE_FULL_RUNTIME_QA=1 \
vendor/bin/pest --configuration=phpunit.packages.xml \
  tests/Packages/ReferencePackageEndToEndTest.php \
  tests/Packages/LifeFileV2PackageEndToEndTest.php
```

Set the three `POS_KIT_TEST_DB_*` variables to the disposable database's connection details. The cache path must be absolute and nonexistent. Explicit empty `DB_URL` and `DB_SOCKET` prevent hidden connection overrides; the guard rejects a remote host, working database name, existing config cache or implicit credentials before destructive test setup. These suites create real local package containers and consume only the dedicated test `pos-packages` queue. They never start the scheduler or general queue. Remove only the dedicated database container when finished.

## Reviewed control-plane scenarios

The control plane uses [the trusted registry index](../fixtures/registries.json) to select the latest matching snapshot for the package ID and version. The snapshot specifies the supported versions, scenario file and a readiness operation that runs without credentials or network services. Each declared handler needs a reviewed scenario. LifeFile v2 2.2.0 and Epiq Connect 1.1.0 use the built-in registry automatically. Upload the package ZIP without a separate scenario file.

Keep snapshots and their scenarios immutable. When checks change, add another snapshot and a minimum version to the index. Older releases retain their original certificate fingerprints, including the pre-registry LifeFile releases.

These files belong to the trusted development kit or operator configuration. Uploaded ZIPs cannot choose their own passing assertions. For an additional integration, the operator can set `POS_KIT_CONFORMANCE_REGISTRY` to an absolute registry JSON path outside the uploaded package directory. Scenario filenames are bounded relative JSON basenames beside that registry; symlinks, traversal, mismatched package IDs and overlapping selected versions are rejected. A changed registry or scenario fingerprint invalidates an existing certification before deployment.

New reviewed profiles must explicitly declare `production_enabled: true` to allow production deployments or invocations, including a pharmacy Sandbox connection on a production host. Omitting the flag keeps production disabled. The production guard binds the ready deployment to its passed certification, exact package version and reviewed profile fingerprint; changing the policy or scenarios requires recertification and new readiness. The existing reviewed LifeFile v2 profile retains its prior production scope. The envelope's `deployment_environment` field only identifies the target runtime and cannot grant production permission. To run the real Epiq production-scope regression locally, set `UNISCRIPT_EPIQ_PACKAGE` to its source directory or ZIP when running `php bin/check.php --docker`; the test uses synthetic data and a local mock broker.

Scenarios can declare `servicesByOperation` for distinct vendor operation responses during a multi-step invocation, `expected_http_operations` for their order, `expected_http_projection` and `expected_http_by_operation` for exact safe request fields, and `expected_result_projection` for result checks. A read-only vendor reference response can be checked directly without inventing a storage revision. Keep all example accounts and patient/order values synthetic.

Update the control plane with the reviewed registry alongside its SDK version before accepting a newly reviewed integration. This operator setup does not replace the pharmacy's health test, activation, credential management or the final internal approval of the exact uploaded ZIP.
