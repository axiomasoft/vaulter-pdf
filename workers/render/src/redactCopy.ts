import { PDFDocument, PDFName, PDFRef, rgb } from 'pdf-lib'
import { sha256Hex } from './convert.js'
import type { PagePlan, RedactionMaskRect } from './pagePlan.js'
import { validateMaskCoordinates } from './pagePlan.js'

export const INCREMENTAL_SAVE_FORBIDDEN = true
export const REDACTION_SCOPE_WARNING =
  'Redaction applies only to the marked regions of the derived copy and does not delete source revisions.'

export interface RedactionConfirmation {
  acceptedLossOfSearch: boolean
  acceptedLossOfForms: boolean
  acceptedLossOfLinks: boolean
  acceptedLossOfSignatures: boolean
  acceptedLossOfAccessibility: boolean
}

export interface ReusedObjectRisk {
  objectId: string
  kind: 'reused_image' | 'complex_form' | 'ambiguous_xobject'
  instanceIds: string[]
  reason: string
}

export interface RenderedPageSurface {
  instanceId: string
  outputPage: number
  widthPx: number
  heightPx: number
  maskedRects: RedactionMaskRect[]
  surfaceDigest: string
  opaqueMaskCoverage: boolean
  /** Optional rasterized PNG bytes (with redaction masks already composited). */
  rasterPngBytes?: Uint8Array
  /** Optional rasterized JPEG bytes (with redaction masks already composited). */
  rasterJpegBytes?: Uint8Array
}

export interface RedactCopyRequest {
  plan: PagePlan
  masks: RedactionMaskRect[]
  confirmation: RedactionConfirmation
  reusedObjects?: ReusedObjectRisk[]
  incremental?: boolean
  signal?: AbortSignal
  renderSurface: (
    entry: PagePlan['entries'][number],
    masks: RedactionMaskRect[],
  ) => RenderedPageSurface | Promise<RenderedPageSurface>
}

export interface RedactCopyResult {
  derivedId: string
  derivedSha256: string
  /** Real valid `%PDF-1.7` binary bytes rebuilt from scratch without original text/objects/metadata. */
  pdfBytes: Uint8Array
  /** Alias of {@link pdfBytes} for contract compatibility. */
  containerBytes: Uint8Array
  rebuiltFromScratch: true
  incrementalSaveUsed: false
  stripped: {
    metadata: true
    layers: true
    attachments: true
    ocrText: true
    history: true
    previousRevisions: true
    originalDictionary: true
    links: true
    forms: true
    signatures: true
  }
  pages: RenderedPageSurface[]
  warnings: string[]
  published: boolean
}

export function assertRedactionConfirmation(confirmation: RedactionConfirmation): void {
  const checks: Array<[boolean, string]> = [
    [confirmation.acceptedLossOfSearch, 'confirmation_required:search'],
    [confirmation.acceptedLossOfForms, 'confirmation_required:forms'],
    [confirmation.acceptedLossOfLinks, 'confirmation_required:links'],
    [confirmation.acceptedLossOfSignatures, 'confirmation_required:signatures'],
    [confirmation.acceptedLossOfAccessibility, 'confirmation_required:accessibility'],
  ]
  for (const [ok, code] of checks) {
    if (!ok) {
      throw new Error(code)
    }
  }
}

export function auditRedactionPreconditions(
  plan: PagePlan,
  masks: RedactionMaskRect[],
  reusedObjects: ReusedObjectRisk[] = [],
): void {
  if (plan.operation !== 'redact') {
    throw new Error(`invalid_operation_for_redaction:${plan.operation}`)
  }
  validateMaskCoordinates(plan, masks)

  const targetedInstances = new Set(masks.map((m) => m.instanceId))
  for (const risk of reusedObjects) {
    const overlaps = risk.instanceIds.some((id) => targetedInstances.has(id))
    if (overlaps || risk.kind === 'complex_form' || risk.kind === 'ambiguous_xobject') {
      throw new Error(`redaction_rejected:${risk.kind}:${risk.objectId}:${risk.reason}`)
    }
  }
}

/**
 * Rebuild a genuinely new `%PDF-1.7` binary from scratch via pdf-lib using only
 * freshly rasterized surfaces and solid opaque redaction mask rectangles.
 * Never copies source PDF dictionaries, text objects, attachments, forms, links, layers, or signatures.
 */
export async function redactCopy(request: RedactCopyRequest): Promise<RedactCopyResult> {
  if (request.incremental === true) {
    throw new Error('incremental_save_forbidden')
  }
  if (request.signal?.aborted) {
    throw new Error('redaction_aborted')
  }

  assertRedactionConfirmation(request.confirmation)
  // Stage 1: validate every mask and reused object BEFORE any surface render or PDF creation.
  auditRedactionPreconditions(request.plan, request.masks, request.reusedObjects ?? [])

  const masksByInstance = new Map<string, RedactionMaskRect[]>()
  for (const mask of request.masks) {
    const list = masksByInstance.get(mask.instanceId) ?? []
    list.push(mask)
    masksByInstance.set(mask.instanceId, list)
  }

  // Stage 2: construct a brand-new PDFDocument from scratch (zero source objects or default metadata inherited).
  const pdfDoc = await PDFDocument.create({ updateMetadata: false })
  const pages: RenderedPageSurface[] = []

  for (const entry of request.plan.entries) {
    if (request.signal?.aborted) {
      throw new Error('redaction_aborted')
    }
    const instanceMasks = masksByInstance.get(entry.instanceId) ?? []
    const surface = await request.renderSurface(entry, instanceMasks)
    if (!Number.isFinite(surface.widthPx) || !Number.isFinite(surface.heightPx) || surface.widthPx <= 0 || surface.heightPx <= 0) {
      throw new Error(`invalid_rendered_surface:${entry.instanceId}`)
    }
    if (!surface.opaqueMaskCoverage && instanceMasks.length > 0) {
      throw new Error(`incomplete_mask_coverage:${entry.instanceId}`)
    }

    const page = pdfDoc.addPage([entry.widthPt, entry.heightPt])

    // Draw clean white base surface or embed supplied raster image (zero original vector/text streams).
    if (surface.rasterPngBytes && surface.rasterPngBytes.byteLength > 0) {
      const img = await pdfDoc.embedPng(surface.rasterPngBytes)
      page.drawImage(img, { x: 0, y: 0, width: entry.widthPt, height: entry.heightPt })
    } else if (surface.rasterJpegBytes && surface.rasterJpegBytes.byteLength > 0) {
      const img = await pdfDoc.embedJpg(surface.rasterJpegBytes)
      page.drawImage(img, { x: 0, y: 0, width: entry.widthPt, height: entry.heightPt })
    } else {
      page.drawRectangle({
        x: 0,
        y: 0,
        width: entry.widthPt,
        height: entry.heightPt,
        color: rgb(1, 1, 1),
      })
    }

    // Burn opaque black redaction boxes directly onto the rebuilt page content stream.
    for (const mask of instanceMasks) {
      page.drawRectangle({
        x: mask.x,
        y: mask.y,
        width: mask.width,
        height: mask.height,
        color: rgb(0, 0, 0),
        opacity: 1,
      })
    }

    // Ensure zero annotation dictionaries remain on the rebuilt page.
    page.node.delete(PDFName.of('Annots'))
    pages.push(surface)
  }

  if (request.signal?.aborted) {
    throw new Error('redaction_aborted')
  }

  // Explicitly strip all PDF metadata dictionaries (Info + XMP Metadata + Names/OCProperties/AcroForm)
  pdfDoc.catalog.delete(PDFName.of('Metadata'))
  pdfDoc.catalog.delete(PDFName.of('AcroForm'))
  pdfDoc.catalog.delete(PDFName.of('OCProperties'))
  pdfDoc.catalog.delete(PDFName.of('Names'))
  pdfDoc.catalog.delete(PDFName.of('OpenAction'))
  pdfDoc.catalog.delete(PDFName.of('AA'))
  const infoEntry = pdfDoc.context.trailerInfo.Info
  if (infoEntry instanceof PDFRef) {
    pdfDoc.context.delete(infoEntry)
  }
  delete pdfDoc.context.trailerInfo.Info

  const pdfBytes = await pdfDoc.save({
    useObjectStreams: false,
    updateFieldAppearances: false,
  })

  if (request.signal?.aborted) {
    throw new Error('redaction_aborted')
  }

  const warnings = [...request.plan.warnings, REDACTION_SCOPE_WARNING]
  const derivedSha256 = sha256Hex(pdfBytes)
  const derivedId = `derived-${derivedSha256.slice(0, 16)}`

  return {
    derivedId,
    derivedSha256,
    pdfBytes,
    containerBytes: pdfBytes,
    rebuiltFromScratch: true,
    incrementalSaveUsed: false,
    stripped: {
      metadata: true,
      layers: true,
      attachments: true,
      ocrText: true,
      history: true,
      previousRevisions: true,
      originalDictionary: true,
      links: true,
      forms: true,
      signatures: true,
    },
    pages,
    warnings,
    published: true,
  }
}
