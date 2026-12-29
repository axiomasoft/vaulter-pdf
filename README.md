# Vaulter PDF

Canonical PDF module for the Vaulter Office ecosystem (PHP `>=8.5 <8.7`, Laravel 13, PostgreSQL 18, TypeScript, Vue 3).

## Packages

- **`packages/pdf` (`axiomasoft/vaulter-pdf`)**: Canonical Packman/Vaulter module (`VaulterPdfServiceProvider`, `PdfModule`, `PdfBindings`, `PdfDocumentType`, `PdfFileHandler`, `PdfRouteLabelSource`), PostgreSQL/SQLite schema (`v_pdf_layer_heads`, `v_pdf_layer_revisions`, `v_pdf_layer_merge_operations`, `v_pdf_export_jobs`), DB-backed operations (`SavePdfLayer`, `ApplyLayerMerge`, `ExportPdfCopy` with `vaulter-media` `BlobStore` + `BlobPins`), AI page/citation source (`PdfPageSourceProvider`), and HTTP v1 API (`/api/vaulter-pdf/v1`).
- **`packages/exchange` (`axiomasoft/vaulter-pdf-exchange`)**: Opt-in `PdfExchangeServiceProvider`, `DocxContainerGuard` (ZIP bomb / ratio / traversal / symlink / XXE / XInclude guard), `RendererQualification`, and `QualifiedDocxPdfExporter` implementing `Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter` with FlateDecode-aware PDF verification.
- **`packages/runtime` (`@vaulter/pdf-runtime`)**: Browser-safe Range coalescing `PdfReader`, pixel-budgeted `RenderScheduler`, CropBox-aware coordinate geometry, dynamic `PageGeometryCatalog` / `AcroFormFieldCatalog`, and 3-way `mergeLayer`.
- **`packages/extract` (`@vaulter/pdf-extract`)**: Page text/OCR extraction, selection scoping, document citation projections, and table drafts.
- **`packages/vue` (`@vaulter/pdf-vue`)**: Interactive `PdfViewer.vue`, `PdfComments.vue`, typed `createPdfClient`, and `./style.css`.
- **`workers/render` (`@vaulter/pdf-render-worker`)**: Real `pdf-lib` page operations (`executePagePlan`), destructive `%PDF-1.7` redaction rebuild (`redactCopy`), and independent binary + FlateDecode verifier (`verifyCopy`).

## Contracts

- `contracts/host/v1/module.json`: Strict `@vaulter/host` module manifest.
- `contracts/v1/capabilities.json`: Extended PDF security, fallback, and budget metadata.
- `contracts/http-v1.yaml`: OpenAPI 3.1 HTTP v1 specification.
- `contracts/v1/*.schema.json` & `contracts/merge/MG07.json`: Reader, extraction, page plan, qualification, and 3-way merge vectors.

## Local Verification

```bash
composer validate --no-check-publish --no-check-version --strict --no-interaction
composer lint:check
composer analyse
composer refactor:check
composer test:types
composer test
python3 scripts/ci/engineering-rails.py --root . && python3 scripts/ci/engineering-rails.py --self-test
npm run build && npm run typecheck && npm run test:contract && npm test
```
