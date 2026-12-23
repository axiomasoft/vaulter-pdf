import type { PageBlock, PageExtractionResult, RectPt } from './page'

export interface PdfPageSelector {
  kind: 'pdf_page'
  page: number
  baseRevision: string
  rectPt?: RectPt
}

export interface SelectionResult {
  page: number
  baseRevision: string
  rectPt: RectPt | null
  blocks: PageBlock[]
  excludedCount: number
}

export function intersectRects(a: RectPt, b: RectPt): RectPt | null {
  const x1 = Math.max(a.x, b.x)
  const y1 = Math.max(a.y, b.y)
  const x2 = Math.min(a.x + a.width, b.x + b.width)
  const y2 = Math.min(a.y + a.height, b.y + b.height)

  if (x2 <= x1 || y2 <= y1) {
    return null
  }

  return { x: x1, y: y1, width: x2 - x1, height: y2 - y1 }
}

export function isRectInside(inner: RectPt, outer: RectPt): boolean {
  return (
    inner.x >= outer.x &&
    inner.y >= outer.y &&
    inner.x + inner.width <= outer.x + outer.width &&
    inner.y + inner.height <= outer.y + outer.height
  )
}

export function selectBlocksForScope(
  pages: PageExtractionResult[],
  commandScope: PdfPageSelector,
  allowedScope: PdfPageSelector
): SelectionResult {
  if (commandScope.kind !== 'pdf_page' || allowedScope.kind !== 'pdf_page') {
    throw new Error('Only pdf_page selectors are supported')
  }
  if (commandScope.baseRevision !== allowedScope.baseRevision) {
    throw new Error('Revision mismatch between command scope and allowed selection')
  }
  if (commandScope.page < 1 || commandScope.page !== allowedScope.page) {
    return {
      page: commandScope.page,
      baseRevision: commandScope.baseRevision,
      rectPt: null,
      blocks: [],
      excludedCount: 0,
    }
  }

  const pageResult = pages.find((p) => p.page === commandScope.page)
  if (!pageResult) {
    return {
      page: commandScope.page,
      baseRevision: commandScope.baseRevision,
      rectPt: null,
      blocks: [],
      excludedCount: 0,
    }
  }

  let effectiveRect: RectPt | null = null
  if (commandScope.rectPt && allowedScope.rectPt) {
    effectiveRect = intersectRects(commandScope.rectPt, allowedScope.rectPt)
    if (!effectiveRect) {
      return {
        page: commandScope.page,
        baseRevision: commandScope.baseRevision,
        rectPt: null,
        blocks: [],
        excludedCount: pageResult.blocks.length,
      }
    }
  } else {
    effectiveRect = commandScope.rectPt ?? allowedScope.rectPt ?? null
  }

  if (!effectiveRect) {
    return {
      page: commandScope.page,
      baseRevision: commandScope.baseRevision,
      rectPt: null,
      blocks: pageResult.blocks.map((b) => ({ ...b, rectPt: { ...b.rectPt } })),
      excludedCount: 0,
    }
  }

  const blocks: PageBlock[] = []
  let excludedCount = 0

  for (const block of pageResult.blocks) {
    if (isRectInside(block.rectPt, effectiveRect)) {
      blocks.push({ ...block, rectPt: { ...block.rectPt } })
    } else {
      excludedCount += 1
    }
  }

  return {
    page: commandScope.page,
    baseRevision: commandScope.baseRevision,
    rectPt: effectiveRect,
    blocks,
    excludedCount,
  }
}
