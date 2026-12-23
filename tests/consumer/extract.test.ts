import { describe, expect, it, vi } from 'vitest'
import {
  extractPages,
  selectBlocksForScope,
  toDocument,
  toTable,
  type OcrEngine,
  type PageInput,
} from '../../packages/extract/src/index'

const BASE_REV = 'rev-pf04-1'

function createThreePageFixture(): PageInput[] {
  return [
    {
      page: 1,
      hasCoveringImage: false,
      nativeBlocks: [
        {
          id: 'p1-b1',
          kind: 'text',
          rectPt: { x: 20, y: 20, width: 200, height: 20 },
          text: 'Native text block',
        },
        {
          id: 'p1-secret',
          kind: 'private_note',
          rectPt: { x: 20, y: 60, width: 200, height: 20 },
          text: 'Hidden private note',
          hidden: true,
        },
      ],
    },
    {
      page: 2,
      hasCoveringImage: true,
      nativeBlocks: [],
    },
    {
      page: 3,
      hasCoveringImage: true,
      nativeBlocks: [],
    },
  ]
}

describe('PF04 extract pipeline', () => {
  it('runs local OCR only on scanned pages without duplicating native text', async () => {
    const recognize = vi.fn(async (page: PageInput) => {
      if (page.page === 2) {
        return [
          {
            id: 'p2-b1',
            kind: 'text' as const,
            rectPt: { x: 10, y: 10, width: 100, height: 20 },
            text: 'Scanned ok 100.00',
            confidence: 0.96,
            method: 'ocr' as const,
          },
          {
            id: 'p2-b2',
            kind: 'text' as const,
            rectPt: { x: 300, y: 10, width: 100, height: 20 },
            text: 'ADJACENT-COLUMN-SECRET',
            confidence: 0.95,
            method: 'ocr' as const,
          },
        ]
      }
      return [
        {
          id: 'p3-b1',
          kind: 'text' as const,
          rectPt: { x: 10, y: 10, width: 120, height: 20 },
          text: 'Unreadable 1?,00',
          confidence: null,
          method: 'ocr' as const,
        },
      ]
    })

    const engine: OcrEngine = {
      isLocal: true,
      profile: { engine: 'local-ocr', language: 'ru', version: '1.0' },
      recognize,
    }

    const pages = await extractPages(createThreePageFixture(), { ocrEngine: engine })

    expect(recognize).toHaveBeenCalledTimes(2)
    expect(pages[0].status).toBe('native')
    expect(pages[0].blocks).toHaveLength(1)
    expect(pages[1].status).toBe('ocr')
    expect(pages[2].status).toBe('degraded')
    expect(pages[2].blocks[0].confidence).toBeNull()
    expect(pages[2].blocks[0].needsManualReview).toBe(true)

    const selection = selectBlocksForScope(
      pages,
      {
        kind: 'pdf_page',
        page: 2,
        baseRevision: BASE_REV,
        rectPt: { x: 0, y: 0, width: 200, height: 100 },
      },
      {
        kind: 'pdf_page',
        page: 2,
        baseRevision: BASE_REV,
        rectPt: { x: 0, y: 0, width: 250, height: 100 },
      }
    )

    expect(selection.blocks).toHaveLength(1)
    expect(selection.excludedCount).toBe(1)
    expect(JSON.stringify(selection)).not.toContain('ADJACENT-COLUMN-SECRET')

    const doc = toDocument(pages, BASE_REV)
    expect(doc.requiresManualReconciliation).toBe(true)
    expect(doc.warnings.some((w) => w.includes('Manual reconciliation required'))).toBe(true)
    expect(doc.blocks[0].citation.baseRevision).toBe(BASE_REV)
  })

  it('keeps scanned status when OCR engine is unavailable', async () => {
    const pages = await extractPages(createThreePageFixture())
    expect(pages[0].status).toBe('native')
    expect(pages[1].status).toBe('scanned')
    expect(pages[2].status).toBe('scanned')
  })

  it('aborts extraction when cancelled on page 2', async () => {
    const controller = new AbortController()
    const engine: OcrEngine = {
      isLocal: true,
      profile: { engine: 'local-ocr', language: 'ru', version: '1.0' },
      async recognize(page) {
        if (page.page === 2) {
          controller.abort()
        }
        return [
          {
            id: `p${page.page}-b1`,
            kind: 'text',
            rectPt: { x: 0, y: 0, width: 50, height: 10 },
            text: 'ok',
            confidence: 0.99,
            method: 'ocr',
          },
        ]
      },
    }

    await expect(
      extractPages(createThreePageFixture(), { ocrEngine: engine, signal: controller.signal })
    ).rejects.toThrow('Extraction aborted')
  })

  it('preserves duplicate rows, keeps "=1+1" as string, and flags ambiguous commas', () => {
    const draft = toTable([
      ['Item', '12,50', '=1+1'],
      ['Item', '12,50', '=1+1'],
    ])

    expect(draft.rows).toHaveLength(2)
    expect(draft.preservedDuplicateRows).toBe(true)
    expect(draft.rows[0][2]).toEqual({ raw: '=1+1', value: '=1+1', type: 'string' })
    expect(draft.rows[0][1].type).toBe('string')
    expect(draft.rows[0][1].needsReview).toBe(true)
    expect(draft.warnings.length).toBe(2)
  })
})
