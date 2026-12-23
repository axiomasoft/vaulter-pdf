import type { PageExtractionResult, RectPt } from './page'

export interface DocumentCitation {
  baseRevision: string
  page: number
  rectPt: RectPt
  method: 'native' | 'ocr'
}

export interface DocumentBlock {
  id: string
  text: string
  citation: DocumentCitation
  needsManualReview: boolean
}

export interface DocumentProjection {
  baseRevision: string
  blocks: DocumentBlock[]
  warnings: string[]
  requiresManualReconciliation: boolean
}

export function toDocument(
  pages: PageExtractionResult[],
  baseRevision: string
): DocumentProjection {
  const blocks: DocumentBlock[] = []
  const warnings: string[] = []
  let requiresManualReconciliation = false

  for (const page of pages) {
    for (const warning of page.warnings) {
      warnings.push(warning)
    }

    if (page.status === 'degraded' || page.status === 'scanned') {
      requiresManualReconciliation = true
    }

    for (const block of page.blocks) {
      if (block.kind === 'image' && block.text.trim().length === 0) {
        continue
      }
      const needsManualReview = Boolean(
        block.needsManualReview || block.confidence === null
      )
      if (needsManualReview) {
        requiresManualReconciliation = true
        warnings.push(
          `Manual reconciliation required for page ${page.page} block ${block.id}`
        )
      }

      blocks.push({
        id: block.id,
        text: block.text,
        citation: {
          baseRevision,
          page: page.page,
          rectPt: { ...block.rectPt },
          method: block.method,
        },
        needsManualReview,
      })
    }
  }

  return {
    baseRevision,
    blocks,
    warnings,
    requiresManualReconciliation,
  }
}
