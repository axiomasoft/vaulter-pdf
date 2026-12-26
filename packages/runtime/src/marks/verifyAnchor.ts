import type { PdfRect, Rotation } from './geometry'

export interface CatalogPageSpec {
  page: number
  cropBox: readonly [number, number, number, number]
  userUnit: number
  rotation: Rotation
}

export interface PageGeometryCatalog {
  readonly id?: string
  readonly pages: Readonly<Record<number, CatalogPageSpec>>
}

export interface ViewWitness {
  markId: string
  zoom: number
  rectCss: readonly [number, number, number, number]
}

/** Test preset for MG07 contract vector verification. Production callers pass a dynamic PageGeometryCatalog. */
export const ACT_V1_PAGES: Readonly<Record<number, CatalogPageSpec>> = Object.freeze({
  1: Object.freeze({ page: 1, cropBox: [0, 0, 600, 800] as const, userUnit: 1, rotation: 0 as const }),
  2: Object.freeze({ page: 2, cropBox: [10, 20, 310, 420] as const, userUnit: 2, rotation: 90 as const }),
})

/** Named test preset catalog for MG07 contract vectors. */
export const ACT_V1_PAGE_CATALOG: PageGeometryCatalog = Object.freeze({
  id: 'act-v1',
  pages: ACT_V1_PAGES,
})

export function createPageGeometryCatalog(
  pages: Iterable<CatalogPageSpec> | Readonly<Record<number, CatalogPageSpec>>,
  id?: string,
): PageGeometryCatalog {
  const map: Record<number, CatalogPageSpec> = Object.create(null) as Record<number, CatalogPageSpec>
  if (Symbol.iterator in Object(pages)) {
    for (const spec of pages as Iterable<CatalogPageSpec>) {
      if (!Number.isInteger(spec.page) || spec.page < 1) {
        throw new RangeError(`Invalid catalog page number: ${spec.page}`)
      }
      map[spec.page] = { ...spec, cropBox: [...spec.cropBox] as [number, number, number, number] }
    }
  } else {
    for (const [k, spec] of Object.entries(pages as Readonly<Record<number, CatalogPageSpec>>)) {
      const pageNum = Number(k)
      if (!Number.isInteger(pageNum) || pageNum < 1) {
        continue
      }
      map[pageNum] = { ...spec, cropBox: [...spec.cropBox] as [number, number, number, number] }
    }
  }
  return id !== undefined ? { id, pages: map } : { pages: map }
}

export function resolvePageCatalog(catalog: PageGeometryCatalog | string): PageGeometryCatalog | null {
  if (typeof catalog === 'string') {
    return catalog === 'act-v1' ? ACT_V1_PAGE_CATALOG : null
  }
  return catalog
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
  catalog: PageGeometryCatalog | string = ACT_V1_PAGE_CATALOG,
): rectPt is PdfRect {
  if (!Number.isInteger(page) || page < 1) {
    return false
  }
  if (!Array.isArray(rectPt) || rectPt.length !== 4) {
    return false
  }
  const [x0, y0, x1, y1] = rectPt as unknown[]
  if (
    typeof x0 !== 'number' || !Number.isFinite(x0) ||
    typeof y0 !== 'number' || !Number.isFinite(y0) ||
    typeof x1 !== 'number' || !Number.isFinite(x1) ||
    typeof y1 !== 'number' || !Number.isFinite(y1)
  ) {
    return false
  }
  if (x1 <= x0 || y1 <= y0) {
    return false
  }
  const resolved = resolvePageCatalog(catalog)
  if (!resolved) {
    return false
  }
  const spec = Object.prototype.hasOwnProperty.call(resolved.pages, page) ? resolved.pages[page] : undefined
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
  catalog: PageGeometryCatalog | string = ACT_V1_PAGE_CATALOG,
): boolean {
  const resolved = resolvePageCatalog(catalog)
  if (!resolved) return false
  const spec = Object.prototype.hasOwnProperty.call(resolved.pages, page) ? resolved.pages[page] : undefined
  if (!spec) return false
  try {
    const computed = cssRectToPdfRect(witness.rectCss, spec, witness.zoom)
    return rectsEqual(computed, expectedRectPt)
  } catch {
    return false
  }
}
