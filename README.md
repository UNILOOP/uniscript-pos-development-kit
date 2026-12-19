# UniScript POS development kit

Build a POS integration, exercise its backend and embedded screens locally, and export the source ZIP that UniScript internal administrators install. This kit is vendor neutral; no LifeFile account, private UniScript checkout, AWS account or payment provider is required.

The kit contains an SDK, isolated PHP runtime, trusted build tools, generic browser workbench, synthetic fixtures, UI bridge and versioned UniScript contract. Package code runs in a networkless container and requests explicitly scoped host services.

## Quickstart for Manifest v3

Use PHP 8.4 with the ZIP extension. From the kit directory, create a package, run its synthetic tests and build one ZIP.

```sh
php bin/uniscript-pos.php init acme/example-pos workspace/example-pos
php bin/uniscript-pos.php test workspace/example-pos
php bin/uniscript-pos.php pack workspace/example-pos example-pos.zip
```

Declare events, fields, endpoints and permissions in [manifest.json](examples/v3-reference/manifest.json). Implement the handlers in [src/Package.php](examples/v3-reference/src/Package.php). Add synthetic cases in `tests/PackageTest.php` for setup, health, mappings and order handling. The CLI executes your PHP locally, so only run tests from trusted sources.

Use `enum` for a fixed list of choices. A string field can also require a full match with `"pattern": "^STORE-[0-9]{3}$"`. Use anchors, at most 256 bytes and no `~` or control characters. When needed, set `limits.max_envelope_bytes` and `limits.max_response_bytes` independently from 1,024 to 12,582,912 bytes. Both default to 1 MiB.

For order panels and actions, read `context.normalized_status` and `context.external_reference`. UniScript supplies the vendor reference after acceptance on the current route. In an action handler, use `$event->get('context.external_reference')` and reject actions that need a missing reference. Never trust a vendor ID supplied by the form.

Use the [Docker workbench](docs/workbench.md) to inspect a workspace or ZIP and run isolated smoke checks. Upload the ZIP to UniScript for full pharmacy setup and testing.

## Legacy package quickstart

Install Git and Docker with Compose. Docker Desktop or Colima works on macOS; use Docker Engine with the Compose plugin on Linux. Start Docker first.

```sh
git clone https://github.com/uniloop/uniscript-pos-development-kit.git
cd uniscript-pos-development-kit
./dev-kit doctor
./dev-kit new acme/example-pos example-pos
./dev-kit scenarios example-pos
./dev-kit up
```

Open **http://127.0.0.1:19100**. Select your workspace package and choose **Build and load**. Use **Run scenarios** to exercise the package offline without a connection. To try it manually, create a connection, run the health and connection tests, activate it and invoke `inventory.refresh` with `{}`. Edit the matching key in `integration.json`, `src/runtime.php` and [`scenarios.json`](examples/tools/scenarios.json) to build your own tool.

Use `./dev-kit new acme/order-pos order-pos reference` for the full catalog, order, [reshipment](docs/orders-and-mapping.md#reshipments), mapping, sender and callback example. Run `./dev-kit scenarios order-pos` to check every handler.

Inside UniScript, start with `cd pos-packages/developer-kit` instead. The public kit runs without private application source.

```sh
./dev-kit test
./dev-kit test --docker
./dev-kit package example-pos example-pos-1.0.0.zip
```

Upload only `dist/example-pos-1.0.0.zip` through internal POS package administration. The [synthetic scenarios](docs/testing-and-submission.md#bundled-scenarios) travel inside it. Keep the local `.report.json` for your records. UniScript verifies the ZIP and controls certification, approval and promotion.

## Commands

| Command | Purpose |
| --- | --- |
| `./dev-kit doctor` | Verify Docker, Compose and configuration |
| `./dev-kit up` | Build/start the local workbench |
| `./dev-kit down` | Stop while retaining state |
| `./dev-kit status` | Inspect services |
| `./dev-kit logs` | Last 100 log lines |
| `./dev-kit new acme/my-pos my-pos [template]` | Scaffold in `workspace/my-pos`; templates include tools (default), reference, starter and custom-ui |
| `./dev-kit scenarios my-pos` | Build the package and run all bundled cases with simulated services |
| `./dev-kit package my-pos my-pos.zip` | Inspect and deterministically export |
| `./dev-kit test [--docker]` | Run checks, optionally real container execution |
| `./dev-kit reset --confirm-local-data-loss` | Explicitly remove this project's private volumes |

Use `POS_KIT_PORT` to change port 19100, or `POS_KIT_WORKSPACE` for another absolute source workspace. Keep settings consistent between commands. Keep secrets out of source workspaces.

Host PHP is optional. With PHP 8.4+, Zip and Docker, use `php bin/dev-kit.php` for authoring and `php bin/check.php --docker` for tests. Node is needed only to change/test the TypeScript bridge, not to use compiled package screens.

## Guides

1. [Architecture](docs/architecture.md)
2. [Authoring and manifest](docs/authoring.md)
3. [Runtime operations and host functions](docs/runtime.md)
4. [Connections and sender overrides](docs/connections.md)
5. [Every UI surface and bridge function](docs/ui.md)
6. [Mapping, orders, documents and actions](docs/orders-and-mapping.md)
7. [Webhooks and upgrades](docs/webhooks-and-upgrades.md)
8. [Vendor profiles and onboarding](docs/vendor-onboarding.md)
9. [Testing and submission](docs/testing-and-submission.md)
10. [Troubleshooting](docs/troubleshooting.md)
11. [Compatibility](docs/compatibility.md)
12. [Reviewed profile descriptors](docs/profile-descriptors.md)
13. [Workbench action API](docs/workbench.md)
14. [Optional external sandbox transport](docs/sandbox-transport.md)
15. [Catalog staging, import and rollback](docs/catalog-imports.md)

Machine-readable definitions live in `contracts/host-v1.json`; runnable packages in `examples/`; synthetic data in `fixtures/`. The kit itself is never part of a package ZIP.

## Scope

The workbench simulates host workflow state with synthetic data while exercising real package execution and iframe messaging. It does not certify private tenant authorization, clinical eligibility, billing, prescribing, payment collection or dispensing. UniScript conformance tests validate the identical archive against real host services before release.

MIT licensed. See [LICENSE](LICENSE) and [CONTRIBUTING.md](CONTRIBUTING.md).
