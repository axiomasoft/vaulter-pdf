export type PagePermission = 'read' | 'extract' | 'merge' | 'rotate' | 'redact' | 'annotate'
export type PageOperation = 'extract' | 'merge' | 'rotate' | 'redact'
export type RotationDegrees = 0 | 90 | 180 | 270

export interface SourcePageSpec {
  page: number
  widthPt: number
  heightPt: number
  rotation?: RotationDegrees
  permissions?: PagePermission[]
}

export interface SourceDocumentRef {
  sourceId: string
  revision: string
  sha256: string
  pageCount: number
  permissions: PagePermission[]
  pages?: SourcePageSpec[]
}

export interface PageSelection {
  sourceId: string
  revision: string
  page: number
  rotationDelta?: RotationDegrees
}

export interface PlannedPage {
  instanceId: string
  sourceId: string
  revision: string
  sourcePage: number
  outputPage: number
  rotation: RotationDegrees
  widthPt: number
  heightPt: number
  permissions: PagePermission[]
}

export interface SourceToOutputEntry {
  instanceId: string
  sourceRef: string
  outputPage: number
}

export interface RedactionMaskRect {
  instanceId: string
  x: number
  y: number
  width: number
  height: number
}

export interface AnnotationRect {
  sourceId: string
  revision: string
  sourcePage: number
  x: number
  y: number
  width: number
  height: number
  kind: string
}

export interface TransferredAnnotation {
  instanceId: string
  outputPage: number
  x: number
  y: number
  width: number
  height: number
  kind: string
}

export interface PagePlan {
  schemaVersion: '1.0'
  operation: PageOperation
  entries: PlannedPage[]
  sourceToOutputMap: SourceToOutputEntry[]
  warnings: string[]
}

export interface PagePlanOptions {
  maxOutputPages?: number
  defaultWidthPt?: number
  defaultHeightPt?: number
}

const DEFAULT_WIDTH_PT = 595.28
const DEFAULT_HEIGHT_PT = 841.89

function normalizeRotation(deg: number): RotationDegrees {
  if (!Number.isFinite(deg)) {
    throw new Error(`invalid_rotation:${deg}`)
  }
  const normalized = ((deg % 360) + 360) % 360
  if (normalized === 0 || normalized === 90 || normalized === 180 || normalized === 270) {
    return normalized
  }
  throw new Error(`invalid_rotation:${deg}`)
}

function requiredPermissionFor(operation: PageOperation): PagePermission {
  switch (operation) {
    case 'extract':
      return 'extract'
    case 'merge':
      return 'merge'
    case 'rotate':
      return 'rotate'
    case 'redact':
      return 'redact'
  }
}

export function buildPagePlan(
  operation: PageOperation,
  sources: SourceDocumentRef[],
  selections: PageSelection[],
  options: PagePlanOptions = {},
): PagePlan {
  if (selections.length === 0) {
    throw new Error('empty_page_selection')
  }
  if (options.maxOutputPages !== undefined && selections.length > options.maxOutputPages) {
    throw new Error(`output_quota_exceeded:${selections.length}>${options.maxOutputPages}`)
  }

  const sourceMap = new Map<string, SourceDocumentRef>()
  for (const src of sources) {
    const key = `${src.sourceId}@${src.revision}`
    sourceMap.set(key, src)
  }

  const requiredPermission = requiredPermissionFor(operation)
  const occurrenceCounter = new Map<string, number>()
  const entries: PlannedPage[] = []
  const sourceToOutputMap: SourceToOutputEntry[] = []
  const warnings: string[] = []

  for (let i = 0; i < selections.length; i += 1) {
    const sel = selections[i]
    const key = `${sel.sourceId}@${sel.revision}`
    const src = sourceMap.get(key)
    if (!src) {
      throw new Error(`source_not_found:${key}`)
    }
    if (!Number.isInteger(sel.page) || sel.page < 1 || sel.page > src.pageCount) {
      throw new Error(`page_out_of_range:${key}:${sel.page}`)
    }

    const pageSpec = src.pages?.find((p) => p.page === sel.page)
    const effectivePermissions = pageSpec?.permissions ?? src.permissions
    if (!effectivePermissions.includes(requiredPermission)) {
      throw new Error(`permission_denied:${requiredPermission}:${key}:${sel.page}`)
    }

    const refKey = `${sel.sourceId}:${sel.revision}:${sel.page}`
    const occurrence = (occurrenceCounter.get(refKey) ?? 0) + 1
    occurrenceCounter.set(refKey, occurrence)
    const instanceId = `${sel.sourceId}:${sel.revision}:p${sel.page}#${occurrence}`
    if (occurrence > 1) {
      warnings.push(`duplicate_source_page:${refKey}:instance=${instanceId}`)
    }

    const baseRotation = pageSpec?.rotation ?? 0
    const rotation = normalizeRotation(baseRotation + (sel.rotationDelta ?? 0))
    const rawW = pageSpec?.widthPt ?? options.defaultWidthPt ?? DEFAULT_WIDTH_PT
    const rawH = pageSpec?.heightPt ?? options.defaultHeightPt ?? DEFAULT_HEIGHT_PT
    if (!Number.isFinite(rawW) || !Number.isFinite(rawH) || rawW <= 0 || rawH <= 0) {
      throw new Error(`invalid_page_dimensions:${instanceId}`)
    }
    const swapAxes = rotation === 90 || rotation === 270
    const widthPt = swapAxes ? rawH : rawW
    const heightPt = swapAxes ? rawW : rawH
    const outputPage = i + 1

    entries.push({
      instanceId,
      sourceId: sel.sourceId,
      revision: sel.revision,
      sourcePage: sel.page,
      outputPage,
      rotation,
      widthPt,
      heightPt,
      permissions: [...effectivePermissions],
    })
    sourceToOutputMap.push({
      instanceId,
      sourceRef: `${sel.sourceId}:${sel.page}`,
      outputPage,
    })
  }

  return {
    schemaVersion: '1.0',
    operation,
    entries,
    sourceToOutputMap,
    warnings,
  }
}

export function extractPages(
  sources: SourceDocumentRef[],
  selections: PageSelection[],
  options: PagePlanOptions = {},
): PagePlan {
  return buildPagePlan('extract', sources, selections, options)
}

export function mergePages(
  sources: SourceDocumentRef[],
  selections: PageSelection[],
  options: PagePlanOptions = {},
): PagePlan {
  return buildPagePlan('merge', sources, selections, options)
}

export function rotatePages(
  sources: SourceDocumentRef[],
  selections: PageSelection[],
  rotationDelta: RotationDegrees,
  options: PagePlanOptions = {},
): PagePlan {
  const rotated = selections.map((sel) => ({
    ...sel,
    rotationDelta: normalizeRotation((sel.rotationDelta ?? 0) + rotationDelta),
  }))
  return buildPagePlan('rotate', sources, rotated, options)
}

export function validateMaskCoordinates(plan: PagePlan, masks: RedactionMaskRect[]): void {
  const byInstance = new Map<string, PlannedPage>()
  for (const entry of plan.entries) {
    byInstance.set(entry.instanceId, entry)
  }

  for (const mask of masks) {
    const entry = byInstance.get(mask.instanceId)
    if (!entry) {
      throw new Error(`mask_instance_not_found:${mask.instanceId}`)
    }
    if (
      !Number.isFinite(mask.x) ||
      !Number.isFinite(mask.y) ||
      !Number.isFinite(mask.width) ||
      !Number.isFinite(mask.height)
    ) {
      throw new Error(`mask_non_finite_coordinates:${mask.instanceId}`)
    }
    if (mask.width <= 0 || mask.height <= 0) {
      throw new Error(`mask_invalid_size:${mask.instanceId}`)
    }
    if (
      mask.x < 0 ||
      mask.y < 0 ||
      mask.x + mask.width > entry.widthPt ||
      mask.y + mask.height > entry.heightPt
    ) {
      throw new Error(`mask_out_of_bounds:${mask.instanceId}`)
    }
  }
}

export function transferAllowedAnnotations(
  plan: PagePlan,
  annotations: AnnotationRect[],
): TransferredAnnotation[] {
  const result: TransferredAnnotation[] = []
  for (const ann of annotations) {
    if (
      !Number.isFinite(ann.x) ||
      !Number.isFinite(ann.y) ||
      !Number.isFinite(ann.width) ||
      !Number.isFinite(ann.height) ||
      ann.width <= 0 ||
      ann.height <= 0
    ) {
      throw new Error(`annotation_invalid_coordinates:${ann.sourceId}:${ann.sourcePage}`)
    }

    for (const entry of plan.entries) {
      if (
        entry.sourceId !== ann.sourceId ||
        entry.revision !== ann.revision ||
        entry.sourcePage !== ann.sourcePage ||
        !entry.permissions.includes('annotate')
      ) {
        continue
      }

      let x = ann.x
      let y = ann.y
      let width = ann.width
      let height = ann.height

      if (entry.rotation === 90) {
        x = entry.widthPt - (ann.y + ann.height)
        y = ann.x
        width = ann.height
        height = ann.width
      } else if (entry.rotation === 180) {
        x = entry.widthPt - (ann.x + ann.width)
        y = entry.heightPt - (ann.y + ann.height)
      } else if (entry.rotation === 270) {
        x = ann.y
        y = entry.heightPt - (ann.x + ann.width)
        width = ann.height
        height = ann.width
      }

      result.push({
        instanceId: entry.instanceId,
        outputPage: entry.outputPage,
        x,
        y,
        width,
        height,
        kind: ann.kind,
      })
    }
  }
  return result
}
