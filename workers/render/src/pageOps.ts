import { PDFDocument, degrees } from 'pdf-lib'
import { sha256Hex } from './convert.js'
import type { PagePlan, SourceToOutputEntry } from './pagePlan.js'

export interface ExecutePagePlanResult {
  pdfBytes: Uint8Array
  pdfSha256: string
  pageCount: number
  sourceToOutputMap: SourceToOutputEntry[]
  warnings: string[]
}

/**
 * Execute an extract, merge, or rotate PagePlan on real PDF binaries using pdf-lib,
 * producing a clean non-incremental `%PDF-1.7` binary without mutating any source buffers.
 */
export async function executePagePlan(
  plan: PagePlan,
  sourcePdfs: ReadonlyMap<string, Uint8Array> | Readonly<Record<string, Uint8Array>>,
  options: { signal?: AbortSignal } = {},
): Promise<ExecutePagePlanResult> {
  if (plan.operation === 'redact') {
    throw new Error('use_redact_copy_for_redaction')
  }
  if (options.signal?.aborted) {
    throw new Error('page_operation_aborted')
  }

  const getBytes = (sourceId: string, revision: string): Uint8Array | undefined => {
    const compositeKey = `${sourceId}@${revision}`
    if (sourcePdfs instanceof Map) {
      return sourcePdfs.get(compositeKey) ?? sourcePdfs.get(sourceId)
    }
    const rec = sourcePdfs as Readonly<Record<string, Uint8Array>>
    return Object.prototype.hasOwnProperty.call(rec, compositeKey)
      ? rec[compositeKey]
      : Object.prototype.hasOwnProperty.call(rec, sourceId)
        ? rec[sourceId]
        : undefined
  }

  const loadedSources = new Map<string, PDFDocument>()
  const outputDoc = await PDFDocument.create()

  for (const entry of plan.entries) {
    if (options.signal?.aborted) {
      throw new Error('page_operation_aborted')
    }

    const key = `${entry.sourceId}@${entry.revision}`
    let srcDoc = loadedSources.get(key)
    if (!srcDoc) {
      const bytes = getBytes(entry.sourceId, entry.revision)
      if (!bytes) {
        throw new Error(`source_pdf_bytes_missing:${key}`)
      }
      srcDoc = await PDFDocument.load(bytes, { ignoreEncryption: false })
      loadedSources.set(key, srcDoc)
    }

    const pageIndex = entry.sourcePage - 1
    if (pageIndex < 0 || pageIndex >= srcDoc.getPageCount()) {
      throw new Error(`source_page_out_of_bounds:${key}:${entry.sourcePage}`)
    }

    const [copied] = await outputDoc.copyPages(srcDoc, [pageIndex])
    if (entry.rotation !== 0) {
      copied.setRotation(degrees(entry.rotation))
    }
    outputDoc.addPage(copied)
  }

  if (options.signal?.aborted) {
    throw new Error('page_operation_aborted')
  }

  const pdfBytes = await outputDoc.save({ useObjectStreams: false })
  return {
    pdfBytes,
    pdfSha256: sha256Hex(pdfBytes),
    pageCount: outputDoc.getPageCount(),
    sourceToOutputMap: [...plan.sourceToOutputMap],
    warnings: [...plan.warnings],
  }
}
