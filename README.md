# vaulter-pdf

PDF viewing module for Vaulter (PF01).

## Components

- `packages/pdf`: PHP module (`PdfModule`, `PdfFileHandler`, `PdfServiceProvider`).
- `packages/runtime`: Revision-bound range reader (`reader.ts`) and bounded render scheduler (`scheduler.ts`).
- `packages/vue`: `PdfViewer.vue` component.
- `contracts/v1/reader.schema.json`: Reader contract schema.
- `contracts/host/v1/module.json`: Host module capability declaration.
