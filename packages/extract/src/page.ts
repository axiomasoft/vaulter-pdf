export type PageStatus = 'native' | 'ocr' | 'scanned' | 'degraded'
export type ExtractionMethod = 'native' | 'ocr'
export type BlockKind = 'text' | 'table' | 'image' | 'heading'

export interface RectPt {
  x: number
  y: number
  width: number
  height: number
}

export interface PageBlock {
  id: string
  kind: BlockKind
  rectPt: RectPt
  text: string
  confidence: number | null
  method: ExtractionMethod
  needsManualReview?: boolean
}

export interface PageExtractionResult {
  page: number
  status: PageStatus
  blocks: PageBlock[]
  warnings: string[]
}

export interface RawPageBlock {
  id: string
  kind: BlockKind | 'private_note' | 'attachment'
  rectPt: RectPt
  text: string
  confidence?: number | null
  hidden?: boolean
}

export interface OcrProfile {
  engine: string
  language: string
  version: string
}

export interface PageInput {
  page: number
  hasCoveringImage: boolean
  imageRectPt?: RectPt
  nativeBlocks: RawPageBlock[]
  ocrSnapshot?: {
    profile: OcrProfile
    blocks: PageBlock[]
  }
}

export interface OcrEngine {
  isLocal: boolean
  profile: OcrProfile
  recognize(
    page: PageInput,
    options: { signal?: AbortSignal }
  ): Promise<PageBlock[]>
}

export interface ExtractOptions {
  ocrEngine?: OcrEngine
  language?: string
  confidenceThreshold?: number
  batchSize?: number
  signal?: AbortSignal
  allowCloudOcr?: boolean
  cloudConsent?: boolean
}

function createAbortError(message = 'Extraction aborted'): Error {
  const error = new Error(message)
  error.name = 'AbortError'
  return error
}

function isSameProfile(a: OcrProfile, b: OcrProfile): boolean {
  return a.engine === b.engine && a.language === b.language && a.version === b.version
}

function filterVisibleNativeBlocks(blocks: RawPageBlock[]): PageBlock[] {
  return blocks
    .filter((block) => !block.hidden && block.kind !== 'private_note' && block.kind !== 'attachment')
    .map((block) => ({
      id: block.id,
      kind: block.kind as BlockKind,
      rectPt: { ...block.rectPt },
      text: block.text,
      confidence: block.confidence === undefined ? 1 : block.confidence,
      method: 'native' as const,
    }))
}

export async function extractPage(
  input: PageInput,
  options: ExtractOptions = {}
): Promise<PageExtractionResult> {
  if (options.signal?.aborted) {
    throw createAbortError()
  }

  const threshold = options.confidenceThreshold ?? 0.85
  const nativeBlocks = filterVisibleNativeBlocks(input.nativeBlocks)
  const hasUsableText = nativeBlocks.some((b) => b.text.trim().length > 0)

  if (hasUsableText) {
    return {
      page: input.page,
      status: 'native',
      blocks: nativeBlocks,
      warnings: [],
    }
  }

  if (!input.hasCoveringImage) {
    return {
      page: input.page,
      status: 'native',
      blocks: [],
      warnings: ['blank_page'],
    }
  }

  const engine = options.ocrEngine
  if (!engine) {
    const rectPt = input.imageRectPt ?? { x: 0, y: 0, width: 595, height: 842 }
    return {
      page: input.page,
      status: 'scanned',
      blocks: [
        {
          id: `p${input.page}-scan-image`,
          kind: 'image',
          rectPt,
          text: '',
          confidence: null,
          method: 'native',
        },
      ],
      warnings: ['ocr_engine_unavailable'],
    }
  }

  if (!engine.isLocal && !(options.allowCloudOcr && options.cloudConsent)) {
    throw new Error('Cloud OCR requires explicit host and user opt-in')
  }

  let ocrBlocks: PageBlock[]
  if (input.ocrSnapshot && isSameProfile(input.ocrSnapshot.profile, engine.profile)) {
    ocrBlocks = input.ocrSnapshot.blocks.map((b) => ({ ...b, rectPt: { ...b.rectPt } }))
  } else {
    ocrBlocks = await engine.recognize(input, { signal: options.signal })
  }

  if (options.signal?.aborted) {
    throw createAbortError()
  }

  const warnings: string[] = []
  let hasLowConfidence = false

  const normalizedBlocks = ocrBlocks.map((block) => {
    const confidence = block.confidence === undefined ? null : block.confidence
    const needsManualReview = confidence === null || confidence < threshold
    if (needsManualReview) {
      hasLowConfidence = true
      warnings.push(`manual_review_required:page=${input.page}:block=${block.id}`)
    }
    return {
      ...block,
      rectPt: { ...block.rectPt },
      confidence,
      method: 'ocr' as const,
      ...(needsManualReview ? { needsManualReview: true } : {}),
    }
  })

  return {
    page: input.page,
    status: hasLowConfidence ? 'degraded' : 'ocr',
    blocks: normalizedBlocks,
    warnings,
  }
}

export async function extractPages(
  pages: PageInput[],
  options: ExtractOptions = {}
): Promise<PageExtractionResult[]> {
  const batchSize = Math.max(1, options.batchSize ?? 4)
  const results: PageExtractionResult[] = []

  for (let i = 0; i < pages.length; i += batchSize) {
    if (options.signal?.aborted) {
      throw createAbortError()
    }
    const batch = pages.slice(i, i + batchSize)
    for (const page of batch) {
      if (options.signal?.aborted) {
        throw createAbortError()
      }
      results.push(await extractPage(page, options))
    }
  }

  const hasReadablePage = results.some(
    (r) => r.blocks.some((b) => b.text.trim().length > 0) || r.status === 'scanned'
  )
  if (!hasReadablePage) {
    throw new Error('No readable pages extracted')
  }

  return results
}
