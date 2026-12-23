import type { PdfRect, Rotation } from './geometry.ts'

export interface CatalogPageSpec {
  page: number
  cropBox: readonly [number, number, number, number]
  userUnit: number
  rotation: Rotation
}

export interface ViewWitness {
  markId: string
  zoom: number
  rectCss: readonly [number, number, number, number]
}

export const ACT_V1_PAGES: Readonly<Record<number, CatalogPageSpec>> = {
  1: { page: 1, cropBox: [0, 0, 600, 800], userUnit: 1, rotation: 0 },
  2: { page: 2, cropBox: [10, 20, 310, 420], userUnit: 2, rotation: 90 },
}

export function roundMilliPt(value: number): number {
  return Math.round(value * 1000) / 1000
}

export function pageDimensionsPt(spec: CatalogPageSpec): { widthPt: number; heightPt: number } {
  const [cx0, cy0, cx1, cy1] = spec.cropBox
  return {
    widthPt: (cx1 - cx0) * spec.userUnit,
    heightPt: (cy1 - cy0) * spec.userUnit,
  }
}

export function fromViewPoint(
  x: number,
  y: number,
  width: number,
  height: number,
  degrees: Rotation,
  scale: number,
): readonly [number, number] {
  if (![x, y, width, height, scale].every(Number.isFinite) || scale <= 0 || width <= 0 || height <= 0) {
    throw new RangeError('invalid_rect')
  }
  const u = x / scale
  const v = y / scale
  let p: readonly [number, number]
  switch (degrees) {
    case 0:
      p = [u, height - v]
      break
    case 90:
      p = [v, u]
      break
    case 180:
      p = [width - u, v]
      break
    case 270:
      p = [width - v, height - u]
      break
    default:
      throw new RangeError('invalid_rect')
  }
  if (p[0] < 0 || p[0] > width || p[1] < 0 || p[1] > height) {
    throw new RangeError('invalid_rect')
  }
  return [roundMilliPt(p[0]), roundMilliPt(p[1])]
}

export function cssRectToPdfRect(
  rectCss: readonly [number, number, number, number],
  spec: CatalogPageSpec,
  scale: number,
): PdfRect {
  const { widthPt, heightPt } = pageDimensionsPt(spec)
  const [x0, y0, x1, y1] = rectCss
  const corners: ReadonlyArray<readonly [number, number]> = [
    fromViewPoint(x0, y0, widthPt, heightPt, spec.rotation, scale),
    fromViewPoint(x1, y0, widthPt, heightPt, spec.rotation, scale),
    fromViewPoint(x0, y1, widthPt, heightPt, spec.rotation, scale),
    fromViewPoint(x1, y1, widthPt, heightPt, spec.rotation, scale),
  ]
  let minX = Infinity
  let minY = Infinity
  let maxX = -Infinity
  let maxY = -Infinity
  for (const [px, py] of corners) {
    if (px < minX) minX = px
    if (py < minY) minY = py
    if (px > maxX) maxX = px
    if (py > maxY) maxY = py
  }
  if (maxX <= minX || maxY <= minY) {
    throw new RangeError('invalid_rect')
  }
  return [minX, minY, maxX, maxY]
}

export function isValidMarkRect(
  page: number,
  rectPt: unknown,
  catalog: string = 'act-v1',
): rectPt is PdfRect {
  if (!Array.isArray(rectPt) || rectPt.length !== 4) {
    return false
  }
  const [x0, y0, x1, y1] = rectPt as number[]
  if (![x0, y0, x1, y1].every((v) => typeof v === 'number' && Number.isFinite(v))) {
    return false
  }
  if (x1 <= x0 || y1 <= y0) {
    return false
  }
  if (catalog !== 'act-v1') {
    return false
  }
  const spec = ACT_V1_PAGES[page]
  if (!spec) {
    return false
  }
  const { widthPt, heightPt } = pageDimensionsPt(spec)
  return x0 >= 0 && y0 >= 0 && x1 <= widthPt && y1 <= heightPt
}

export function rectsEqual(a: PdfRect, b: PdfRect): boolean {
  return (
    Math.round(a[0] * 1000) === Math.round(b[0] * 1000) &&
    Math.round(a[1] * 1000) === Math.round(b[1] * 1000) &&
    Math.round(a[2] * 1000) === Math.round(b[2] * 1000) &&
    Math.round(a[3] * 1000) === Math.round(b[3] * 1000)
  )
}

export function verifyViewWitness(
  witness: ViewWitness,
  page: number,
  expectedRectPt: PdfRect,
  catalog: string = 'act-v1',
): boolean {
  if (catalog !== 'act-v1') return false
  const spec = ACT_V1_PAGES[page]
  if (!spec) return false
  try {
    const computed = cssRectToPdfRect(witness.rectCss, spec, witness.zoom)
    return rectsEqual(computed, expectedRectPt)
  } catch {
    return false
  }
}
