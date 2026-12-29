export type Rotation = 0 | 90 | 180 | 270

/** Canonical PDF rectangle `[x0, y0, x1, y1]` in points in PDF user space (including CropBox origin). */
export type PdfRect = readonly [number, number, number, number]

export interface ViewRect {
  x: number
  y: number
  width: number
  height: number
}

export interface PageMetrics {
  /** `[cx0, cy0, cx1, cy1]` in PDF user units. */
  cropBox: readonly [number, number, number, number]
  /** PDF UserUnit multiplier (points per user unit). Defaults to 1. */
  userUnit?: number
  rotation: Rotation
  /** Viewport scale factor (pixels per PDF point). */
  scale: number
}

export interface CropBoxMetrics {
  cx0: number
  cy0: number
  widthPt: number
  heightPt: number
  unit: number
}

export function normalizeRotation(rotation: number): Rotation {
  const normalized = ((Math.round(rotation / 90) * 90) % 360 + 360) % 360
  if (normalized === 0 || normalized === 90 || normalized === 180 || normalized === 270) {
    return normalized
  }
  return 0
}

function assertFinite(value: number, label: string): void {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    throw new RangeError(`${label} must be a finite number`)
  }
}

export function getBoxDimensionsPt(metrics: PageMetrics): CropBoxMetrics {
  const unit = metrics.userUnit ?? 1
  assertFinite(unit, 'userUnit')
  assertFinite(metrics.scale, 'scale')
  if (unit <= 0 || metrics.scale <= 0) {
    throw new RangeError('userUnit and scale must be positive')
  }
  const [cx0, cy0, cx1, cy1] = metrics.cropBox
  assertFinite(cx0, 'cropBox[0]')
  assertFinite(cy0, 'cropBox[1]')
  assertFinite(cx1, 'cropBox[2]')
  assertFinite(cy1, 'cropBox[3]')
  const widthPt = (cx1 - cx0) * unit
  const heightPt = (cy1 - cy0) * unit
  if (widthPt <= 0 || heightPt <= 0) {
    throw new RangeError('cropBox dimensions must be positive')
  }
  return { cx0: cx0 * unit, cy0: cy0 * unit, widthPt, heightPt, unit }
}

function viewPointToPdfPoint(
  vx: number,
  vy: number,
  cx0: number,
  cy0: number,
  widthPt: number,
  heightPt: number,
  rotation: Rotation,
  scale: number,
): [number, number] {
  const sx = vx / scale
  const sy = vy / scale
  let pxRel: number
  let pyRel: number
  switch (rotation) {
    case 0:
      pxRel = sx
      pyRel = heightPt - sy
      break
    case 90:
      pxRel = sy
      pyRel = sx
      break
    case 180:
      pxRel = widthPt - sx
      pyRel = sy
      break
    case 270:
      pxRel = widthPt - sy
      pyRel = heightPt - sx
      break
  }
  return [cx0 + pxRel, cy0 + pyRel]
}

function pdfPointToViewPoint(
  px: number,
  py: number,
  cx0: number,
  cy0: number,
  widthPt: number,
  heightPt: number,
  rotation: Rotation,
  scale: number,
): [number, number] {
  const pxRel = px - cx0
  const pyRel = py - cy0
  let sx: number
  let sy: number
  switch (rotation) {
    case 0:
      sx = pxRel
      sy = heightPt - pyRel
      break
    case 90:
      sx = pyRel
      sy = pxRel
      break
    case 180:
      sx = widthPt - pxRel
      sy = pyRel
      break
    case 270:
      sx = heightPt - pyRel
      sy = widthPt - pxRel
      break
  }
  return [sx * scale, sy * scale]
}

export function validatePdfRect(rect: PdfRect, metrics: PageMetrics): void {
  const { cx0, cy0, widthPt, heightPt } = getBoxDimensionsPt(metrics)
  const [x0, y0, x1, y1] = rect
  assertFinite(x0, 'rect[0]')
  assertFinite(y0, 'rect[1]')
  assertFinite(x1, 'rect[2]')
  assertFinite(y1, 'rect[3]')

  if (x1 <= x0 || y1 <= y0) {
    throw new RangeError('PDF rect must be non-degenerate with x1 > x0 and y1 > y0')
  }

  const epsilon = 1e-3
  if (
    x0 < cx0 - epsilon ||
    y0 < cy0 - epsilon ||
    x1 > cx0 + widthPt + epsilon ||
    y1 > cy0 + heightPt + epsilon
  ) {
    throw new RangeError('PDF rect exceeds page CropBox bounds')
  }
}

/**
 * Convert all 4 corners of a viewport rectangle to PDF points including non-zero CropBox origin (cx0, cy0).
 */
export function viewToPdf(rect: ViewRect, metrics: PageMetrics): PdfRect {
  assertFinite(rect.x, 'rect.x')
  assertFinite(rect.y, 'rect.y')
  assertFinite(rect.width, 'rect.width')
  assertFinite(rect.height, 'rect.height')

  const { cx0, cy0, widthPt, heightPt } = getBoxDimensionsPt(metrics)
  const rotation = normalizeRotation(metrics.rotation)

  const corners: Array<[number, number]> = [
    [rect.x, rect.y],
    [rect.x + rect.width, rect.y],
    [rect.x, rect.y + rect.height],
    [rect.x + rect.width, rect.y + rect.height],
  ]

  let minX = Infinity
  let minY = Infinity
  let maxX = -Infinity
  let maxY = -Infinity

  for (const [vx, vy] of corners) {
    const [px, py] = viewPointToPdfPoint(vx, vy, cx0, cy0, widthPt, heightPt, rotation, metrics.scale)
    if (px < minX) minX = px
    if (py < minY) minY = py
    if (px > maxX) maxX = px
    if (py > maxY) maxY = py
  }

  const pdfRect: PdfRect = [minX, minY, maxX, maxY]
  validatePdfRect(pdfRect, metrics)
  return pdfRect
}

/**
 * Convert a PDF rectangle back to viewport coordinates under the specified rotation, scale,
 * non-zero CropBox origin (cx0, cy0), and UserUnit.
 */
export function pdfToView(rect: PdfRect, metrics: PageMetrics): ViewRect {
  validatePdfRect(rect, metrics)
  const { cx0, cy0, widthPt, heightPt } = getBoxDimensionsPt(metrics)
  const rotation = normalizeRotation(metrics.rotation)

  const [x0, y0, x1, y1] = rect
  const corners: Array<[number, number]> = [
    [x0, y0],
    [x1, y0],
    [x0, y1],
    [x1, y1],
  ]

  let minX = Infinity
  let minY = Infinity
  let maxX = -Infinity
  let maxY = -Infinity

  for (const [px, py] of corners) {
    const [vx, vy] = pdfPointToViewPoint(px, py, cx0, cy0, widthPt, heightPt, rotation, metrics.scale)
    if (vx < minX) minX = vx
    if (vy < minY) minY = vy
    if (vx > maxX) maxX = vx
    if (vy > maxY) maxY = vy
  }

  return {
    x: minX,
    y: minY,
    width: maxX - minX,
    height: maxY - minY,
  }
}
