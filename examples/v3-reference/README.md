# UniScript Reference POS v3

Minimal 4-file Manifest v3 / Protocol v2 / SDK v2 reference package (`manifest.json`, `src/Package.php`, `tests/PackageTest.php`, `README.md`) demonstrating:

- Multi-step `order.submit` (`sync_patient` -> `submit_order` with inline `{{doc_base64:*}}` placeholder, optional structured `order_cover_sheet` PDF rendering via `$host->documents()->renderStructuredPdf(...)` + `PdfDocumentBuilder`, and precomputed `ui.projections`)
- Encrypted AES-256-GCM / JWE webhook decryption via Host Crypto Service (`$host->crypto()->decrypt(...)`) + HMAC verification
- Paginated POS catalog sync and live catalog search
- Live patient search and manual linking
- Tier 1 declarative UI blocks across canonical pharmacy & sender slots (zero iframes, zero untrusted JS)

## Quickstart

```bash
php ../../bin/uniscript-pos.php test .
php ../../bin/uniscript-pos.php pack . /tmp/v3-reference-pos.zip
```
