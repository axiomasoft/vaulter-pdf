import { describe, expect, it } from 'vitest'
import { PDFDocument, StandardFonts } from 'pdf-lib'
import {
  buildPagePlan,
  executePagePlan,
  extractPages,
  mergePages,
  redactCopy,
  rotatePages,
  sha256Hex,
  transferAllowedAnnotations,
  validateMaskCoordinates,
  verifyCopy,
} from '../../workers/render/src/index.js'
import type { RedactionConfirmation, SourceDocumentRef } from '../../workers/render/src/index.js'

const fullConfirmation: RedactionConfirmation = {
  acceptedLossOfSearch: true,
  acceptedLossOfForms: true,
  acceptedLossOfLinks: true,
  acceptedLossOfSignatures: true,
  acceptedLossOfAccessibility: true,
}

async function makeRealPdf(pageTexts: string[], title = 'Sensitive Doc'): Promise<Uint8Array> {
  const doc = await PDFDocument.create()
  doc.setTitle(title)
  doc.setAuthor('Secret Author')
  const font = await doc.embedFont(StandardFonts.Helvetica)
  for (const text of pageTexts) {
    const page = doc.addPage([595, 842])
    page.drawText(text, { x: 40, y: 760, size: 12, font })
  }
  return doc.save({ useObjectStreams: false })
}

function makeSources(shaA: string, shaB: string): SourceDocumentRef[] {
  return [
    {
      sourceId: 'A',
      revision: 'rev1',
      sha256: shaA,
      pageCount: 4,
      permissions: ['read', 'extract', 'merge', 'rotate', 'redact', 'annotate'],
    },
    {
      sourceId: 'B',
      revision: 'rev2',
      sha256: shaB,
      pageCount: 3,
      permissions: ['read', 'extract', 'merge', 'rotate', 'redact'],
      pages: [
        { page: 1, widthPt: 595, heightPt: 842 },
        { page: 2, widthPt: 595, heightPt: 842 },
        { page: 3, widthPt: 595, heightPt: 842 },
      ],
    },
  ]
}

describe('PF05 real pdf-lib page operations, destructive redaction, and independent binary verification', () => {
  it('orders [A:3, A:1, B:2] into a real 3-page %PDF-1.7 binary with source map', async () => {
    const pdfA = await makeRealPdf(['A-Page-1', 'A-Page-2', 'A-Page-3', 'A-Page-4'])
    const pdfB = await makeRealPdf(['B-Page-1', 'B-Page-2', 'B-Page-3'])
    const sources = makeSources(sha256Hex(pdfA), sha256Hex(pdfB))

    const plan = mergePages(sources, [
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 1 },
      { sourceId: 'B', revision: 'rev2', page: 2, rotationDelta: 90 },
    ])

    expect(plan.entries).toHaveLength(3)
    expect(plan.sourceToOutputMap.map((m) => m.sourceRef)).toEqual(['A:3', 'A:1', 'B:2'])

    const executed = await executePagePlan(plan, { 'A@rev1': pdfA, 'B@rev2': pdfB })
    expect(executed.pageCount).toBe(3)
    expect(Buffer.from(executed.pdfBytes).toString('latin1').startsWith('%PDF-')).toBe(true)

    const loaded = await PDFDocument.load(executed.pdfBytes)
    expect(loaded.getPageCount()).toBe(3)
    expect(loaded.getPage(2).getRotation().angle).toBe(90)
  })

  it('assigns distinct instanceIds for repeated pages and rejects forbidden permissions or non-finite masks', () => {
    const sources = makeSources('a'.repeat(64), 'b'.repeat(64))
    const plan = extractPages(sources, [
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 1 },
    ])

    expect(plan.entries[0].instanceId).not.toBe(plan.entries[1].instanceId)
    expect(plan.warnings.some((w) => w.startsWith('duplicate_source_page:'))).toBe(true)

    // Non-finite mask coordinates (NaN / Infinity) MUST be rejected
    expect(() =>
      validateMaskCoordinates(plan, [
        { instanceId: plan.entries[0].instanceId, x: Number.NaN, y: 10, width: 50, height: 20 },
      ]),
    ).toThrow(/mask_non_finite_coordinates/)
    expect(() =>
      validateMaskCoordinates(plan, [
        { instanceId: plan.entries[0].instanceId, x: 10, y: 10, width: Number.POSITIVE_INFINITY, height: 20 },
      ]),
    ).toThrow(/mask_non_finite_coordinates/)

    sources[1].pages = [{ page: 2, widthPt: 595, heightPt: 842, permissions: ['read'] }]
    expect(() =>
      mergePages(sources, [
        { sourceId: 'A', revision: 'rev1', page: 1 },
        { sourceId: 'B', revision: 'rev2', page: 2 },
      ]),
    ).toThrow(/permission_denied:merge:B@rev2:2/)
  })

  it('recalculates annotation geometry on rotated pages', () => {
    const sources = makeSources('a'.repeat(64), 'b'.repeat(64))
    const plan = rotatePages(sources, [{ sourceId: 'A', revision: 'rev1', page: 1 }], 90)
    const transferred = transferAllowedAnnotations(plan, [
      {
        sourceId: 'A',
        revision: 'rev1',
        sourcePage: 1,
        x: 10,
        y: 20,
        width: 100,
        height: 40,
        kind: 'highlight',
      },
    ])

    expect(transferred).toHaveLength(1)
    expect(transferred[0].width).toBe(40)
    expect(transferred[0].height).toBe(100)
  })

  it('forbids incremental save and rejects ambiguous reused objects before write', async () => {
    const sources = makeSources('a'.repeat(64), 'b'.repeat(64))
    const plan = buildPagePlan('redact', sources, [{ sourceId: 'A', revision: 'rev1', page: 3 }])
    const instanceId = plan.entries[0].instanceId

    await expect(
      redactCopy({
        plan,
        masks: [{ instanceId, x: 10, y: 10, width: 100, height: 50 }],
        confirmation: fullConfirmation,
        incremental: true,
        renderSurface: () => {
          throw new Error('must_not_render')
        },
      }),
    ).rejects.toThrow('incremental_save_forbidden')

    await expect(
      redactCopy({
        plan,
        masks: [{ instanceId, x: 10, y: 10, width: 100, height: 50 }],
        confirmation: fullConfirmation,
        reusedObjects: [
          {
            objectId: 'img-7',
            kind: 'reused_image',
            instanceIds: [instanceId],
            reason: 'shared across unmasked region',
          },
        ],
        renderSurface: () => {
          throw new Error('must_not_render')
        },
      }),
    ).rejects.toThrow(/redaction_rejected:reused_image:img-7/)
  })

  it('rebuilds a real %PDF-1.7 copy from scratch and passes independent pdf-lib + zlib verifyCopy without sentinel leaks', async () => {
    const sourcePdf = await makeRealPdf([
      'Public Page 1',
      'Page 2',
      'CONFIDENTIAL SECRET_TEXT_SENTINEL 99999',
      'Page 4',
    ])
    const sources = makeSources(sha256Hex(sourcePdf), 'b'.repeat(64))
    const plan = buildPagePlan('redact', sources, [
      { sourceId: 'A', revision: 'rev1', page: 3 },
      { sourceId: 'A', revision: 'rev1', page: 1 },
    ])
    const maskedInstance = plan.entries[0].instanceId

    const result = await redactCopy({
      plan,
      masks: [{ instanceId: maskedInstance, x: 20, y: 740, width: 320, height: 40 }],
      confirmation: fullConfirmation,
      renderSurface: (entry, masks) => ({
        instanceId: entry.instanceId,
        outputPage: entry.outputPage,
        widthPx: 1240,
        heightPx: 1754,
        maskedRects: masks,
        surfaceDigest: sha256Hex(new TextEncoder().encode(`surface:${entry.instanceId}`)),
        opaqueMaskCoverage: true,
      }),
    })

    // Must be a genuine %PDF-1.7 binary, NEVER JSON
    const header = Buffer.from(result.pdfBytes.slice(0, 8)).toString('latin1')
    expect(header.startsWith('%PDF-1.7')).toBe(true)

    const verified = await verifyCopy(result.pdfBytes, {
      expectedPageCount: 2,
      expectedMaskedPages: [1],
      forbiddenSentinels: ['SECRET_TEXT_SENTINEL', 'SECRET_ATTACHMENT_SENTINEL', 'Secret Author'],
      originalSha256s: sources.map((s) => s.sha256),
      derivedSha256: result.derivedSha256,
    })

    expect(verified.ok).toBe(true)
    expect(verified.pageCount).toBe(2)
    expect(verified.issues).toEqual([])
    expect(result.derivedSha256).not.toBe(sources[0].sha256)
  })

  it('rejects JSON containers, unstripped metadata, incremental saves, and FlateDecode-compressed sentinel leaks', async () => {
    // 1. JSON container pretending to be a PDF must fail immediately
    const fakeJson = new TextEncoder().encode(JSON.stringify({ rebuiltFromScratch: true, pages: [{}] }))
    const jsonCheck = await verifyCopy(fakeJson, { expectedPageCount: 1 })
    expect(jsonCheck.ok).toBe(false)
    expect(jsonCheck.issues.map((i) => i.code)).toContain('unparseable_container')

    // 2. Real PDF with FlateDecode-compressed leaked sentinel and unstripped metadata must fail
    const poisonedPdf = await makeRealPdf(['Hidden SECRET_TEXT_SENTINEL inside compressed stream'], 'Leaked Title')
    const poisonedCheck = await verifyCopy(poisonedPdf, {
      expectedPageCount: 1,
      forbiddenSentinels: ['SECRET_TEXT_SENTINEL'],
    })
    expect(poisonedCheck.ok).toBe(false)
    expect(poisonedCheck.issues.map((i) => i.code)).toContain('sentinel_leaked')
    expect(poisonedCheck.issues.map((i) => i.code)).toContain('unstripped_metadata')

    // 3. Incremental save (2 %%EOF markers) must be flagged
    const incremental = Buffer.concat([Buffer.from(poisonedPdf), Buffer.from('\n% incremental\n%%EOF\n')])
    const incCheck = await verifyCopy(incremental, { expectedPageCount: 1 })
    expect(incCheck.ok).toBe(false)
    expect(incCheck.issues.map((i) => i.code)).toContain('incremental_save_detected')
  })

  it('leaves zero published files when aborted before publish', async () => {
    const controller = new AbortController()
    const sources = makeSources('a'.repeat(64), 'b'.repeat(64))
    const plan = buildPagePlan('redact', sources, [{ sourceId: 'A', revision: 'rev1', page: 3 }])

    const publishedFiles: string[] = []
    await expect(
      (async () => {
        const res = await redactCopy({
          plan,
          masks: [{ instanceId: plan.entries[0].instanceId, x: 5, y: 5, width: 50, height: 50 }],
          confirmation: fullConfirmation,
          signal: controller.signal,
          renderSurface: (entry, masks) => {
            controller.abort()
            return {
              instanceId: entry.instanceId,
              outputPage: entry.outputPage,
              widthPx: 1000,
              heightPx: 1400,
              maskedRects: masks,
              surfaceDigest: 'digest',
              opaqueMaskCoverage: true,
            }
          },
        })
        if (res.published) {
          publishedFiles.push(res.derivedId)
        }
      })(),
    ).rejects.toThrow('redaction_aborted')

    expect(publishedFiles).toHaveLength(0)
  })
})
