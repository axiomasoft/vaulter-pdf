import type { PdfRect } from './geometry'
import {
  isSafeRecordKey,
  mergeFields,
  validateCrossFields,
  validateFieldEntry,
  type AcroFormFieldCatalog,
  type FieldValue,
  type MergeConflict,
} from './mergeFields'
import {
  isValidMarkRect,
  rectsEqual,
  verifyViewWitness,
  type PageGeometryCatalog,
  type ViewWitness,
} from './verifyAnchor'

export interface LayerMark {
  body: string
  page: number
  rectPt: PdfRect
  color?: string
  parentId?: string
}

export interface PdfLayerSnapshot {
  profile?: string
  catalog?: string
  pdfRef: string
  marks: Readonly<Record<string, LayerMark>>
  fields: Readonly<Record<string, FieldValue>>
  access?: 'granted' | 'revoked'
  viewWitness?: ViewWitness
}

export interface MergeLayerOptions {
  pageCatalog?: PageGeometryCatalog
  fieldCatalog?: AcroFormFieldCatalog
}

export type LayerMergeDecision = 'merge' | 'noop' | 'conflict' | 'copy' | 'blocked'

export interface LayerMergeResult {
  decision: LayerMergeDecision
  conflicts: MergeConflict[]
  losses: []
  reason?: string
  candidate?: {
    pdfRef: string
    marks: Record<string, LayerMark>
    fields: Record<string, FieldValue>
  }
}

const MISSING = Symbol('missing')

function marksEqual(a: LayerMark, b: LayerMark): boolean {
  return (
    a.body === b.body &&
    a.page === b.page &&
    a.color === b.color &&
    a.parentId === b.parentId &&
    rectsEqual(a.rectPt, b.rectPt)
  )
}

function cloneMark(m: LayerMark): LayerMark {
  const out: LayerMark = {
    body: m.body,
    page: m.page,
    rectPt: [m.rectPt[0], m.rectPt[1], m.rectPt[2], m.rectPt[3]],
  }
  if (m.color !== undefined) out.color = m.color
  if (m.parentId !== undefined) out.parentId = m.parentId
  return out
}

function setSafeProperty<T>(target: Record<string, T>, key: string, value: T): void {
  Object.defineProperty(target, key, {
    value,
    writable: true,
    enumerable: true,
    configurable: true,
  })
}

function snapshotsEqual(
  a: { pdfRef: string; marks: Readonly<Record<string, LayerMark>>; fields: Readonly<Record<string, FieldValue>> },
  b: { pdfRef: string; marks: Readonly<Record<string, LayerMark>>; fields: Readonly<Record<string, FieldValue>> },
): boolean {
  if (a.pdfRef !== b.pdfRef) return false
  const aMarkKeys = Object.keys(a.marks)
  const bMarkKeys = Object.keys(b.marks)
  if (aMarkKeys.length !== bMarkKeys.length) return false
  for (const k of aMarkKeys) {
    if (!Object.prototype.hasOwnProperty.call(b.marks, k)) return false
    if (!marksEqual(a.marks[k], b.marks[k])) return false
  }
  const aFieldKeys = Object.keys(a.fields)
  const bFieldKeys = Object.keys(b.fields)
  if (aFieldKeys.length !== bFieldKeys.length) return false
  for (const k of aFieldKeys) {
    if (!Object.prototype.hasOwnProperty.call(b.fields, k)) return false
    if (!Object.is(a.fields[k], b.fields[k])) return false
  }
  return true
}

function validateSnapshot(
  snap: PdfLayerSnapshot,
  pageCatalog: PageGeometryCatalog | string,
  fieldCatalog: AcroFormFieldCatalog | string,
): string | null {
  for (const [key, mark] of Object.entries(snap.marks)) {
    if (!isSafeRecordKey(key)) {
      return 'forbidden_mark_id'
    }
    if (!isValidMarkRect(mark.page, mark.rectPt, pageCatalog)) {
      return 'invalid_rect'
    }
  }
  for (const [name, value] of Object.entries(snap.fields)) {
    const res = validateFieldEntry(name, value, fieldCatalog)
    if (!res.ok) {
      return res.reason
    }
  }
  if (snap.viewWitness) {
    if (!isSafeRecordKey(snap.viewWitness.markId) || !Object.prototype.hasOwnProperty.call(snap.marks, snap.viewWitness.markId)) {
      return 'invalid_rect'
    }
    const target = snap.marks[snap.viewWitness.markId]
    if (!target || !verifyViewWitness(snap.viewWitness, target.page, target.rectPt, pageCatalog)) {
      return 'invalid_rect'
    }
  }
  return null
}

function mergeMark(
  key: string,
  b: LayerMark,
  l: LayerMark,
  r: LayerMark,
): { mark?: LayerMark; conflicts: MergeConflict[] } {
  const conflicts: MergeConflict[] = []

  const lPageChanged = l.page !== b.page
  const rPageChanged = r.page !== b.page
  const lParentChanged = l.parentId !== b.parentId
  const rParentChanged = r.parentId !== b.parentId

  const lAnchorChanged = lPageChanged || lParentChanged
  const rAnchorChanged = rPageChanged || rParentChanged

  const lContentChanged = l.body !== b.body || l.color !== b.color || !rectsEqual(l.rectPt, b.rectPt)
  const rContentChanged = r.body !== b.body || r.color !== b.color || !rectsEqual(r.rectPt, b.rectPt)

  if ((lAnchorChanged && rContentChanged) || (rAnchorChanged && lContentChanged)) {
    conflicts.push({ code: 'retarget', path: `/marks/${key}/anchor` })
    return { conflicts }
  }

  let body: string
  if (l.body === r.body || l.body === b.body) {
    body = r.body
  } else if (r.body === b.body) {
    body = l.body
  } else {
    conflicts.push({ code: 'field_diverged', path: `/marks/${key}/body` })
    body = b.body
  }

  let color: string | undefined
  if (l.color === r.color || l.color === b.color) {
    color = r.color
  } else if (r.color === b.color) {
    color = l.color
  } else {
    conflicts.push({ code: 'field_diverged', path: `/marks/${key}/color` })
    color = b.color
  }

  let page: number
  if (l.page === r.page || l.page === b.page) {
    page = r.page
  } else if (r.page === b.page) {
    page = l.page
  } else {
    conflicts.push({ code: 'retarget', path: `/marks/${key}/anchor` })
    page = b.page
  }

  let parentId: string | undefined
  if (l.parentId === r.parentId || l.parentId === b.parentId) {
    parentId = r.parentId
  } else if (r.parentId === b.parentId) {
    parentId = l.parentId
  } else {
    conflicts.push({ code: 'retarget', path: `/marks/${key}/anchor` })
    parentId = b.parentId
  }

  let rectPt: PdfRect
  if (rectsEqual(l.rectPt, r.rectPt) || rectsEqual(l.rectPt, b.rectPt)) {
    rectPt = [r.rectPt[0], r.rectPt[1], r.rectPt[2], r.rectPt[3]]
  } else if (rectsEqual(r.rectPt, b.rectPt)) {
    rectPt = [l.rectPt[0], l.rectPt[1], l.rectPt[2], l.rectPt[3]]
  } else {
    conflicts.push({ code: 'field_diverged', path: `/marks/${key}/rectPt` })
    rectPt = [b.rectPt[0], b.rectPt[1], b.rectPt[2], b.rectPt[3]]
  }

  if (conflicts.length > 0) {
    return { conflicts }
  }

  const out: LayerMark = { body, page, rectPt }
  if (color !== undefined) out.color = color
  if (parentId !== undefined) out.parentId = parentId
  return { mark: out, conflicts: [] }
}

export function mergeLayer(
  base: PdfLayerSnapshot,
  local: PdfLayerSnapshot,
  remote: PdfLayerSnapshot,
  options?: MergeLayerOptions,
): LayerMergeResult {
  if (remote.access === 'revoked' || local.access === 'revoked' || base.access === 'revoked') {
    return { decision: 'blocked', conflicts: [], losses: [], reason: 'access_revoked' }
  }

  const pageCatalog: PageGeometryCatalog | string = options?.pageCatalog ?? base.catalog ?? 'act-v1'
  const fieldCatalog: AcroFormFieldCatalog | string = options?.fieldCatalog ?? base.catalog ?? 'act-v1'

  for (const snap of [base, local, remote]) {
    const err = validateSnapshot(snap, pageCatalog, fieldCatalog)
    if (err !== null) {
      return { decision: 'blocked', conflicts: [], losses: [], reason: err }
    }
  }

  if (local.pdfRef !== remote.pdfRef || base.pdfRef !== remote.pdfRef) {
    if (!snapshotsEqual(local, base)) {
      return { decision: 'copy', conflicts: [], losses: [], reason: 'pdf_changed' }
    }
    return { decision: 'noop', conflicts: [], losses: [], reason: 'already_current' }
  }

  const markKeys = Array.from(
    new Set([
      ...Object.keys(base.marks),
      ...Object.keys(local.marks),
      ...Object.keys(remote.marks),
    ]),
  )
    .filter(isSafeRecordKey)
    .sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))

  const mergedMarks: Record<string, LayerMark> = {}
  const conflicts: MergeConflict[] = []

  for (const key of markKeys) {
    const b = Object.prototype.hasOwnProperty.call(base.marks, key) ? base.marks[key] : MISSING
    const l = Object.prototype.hasOwnProperty.call(local.marks, key) ? local.marks[key] : MISSING
    const r = Object.prototype.hasOwnProperty.call(remote.marks, key) ? remote.marks[key] : MISSING

    if (b === MISSING) {
      if (l !== MISSING && r !== MISSING) {
        if (marksEqual(l, r)) {
          setSafeProperty(mergedMarks, key, cloneMark(r))
        } else {
          conflicts.push({ code: 'id_collision', path: `/marks/${key}` })
        }
      } else if (l !== MISSING) {
        setSafeProperty(mergedMarks, key, cloneMark(l))
      } else if (r !== MISSING) {
        setSafeProperty(mergedMarks, key, cloneMark(r))
      }
      continue
    }

    if (l === MISSING && r === MISSING) {
      continue
    }

    if (l === MISSING && r !== MISSING) {
      if (!marksEqual(r, b)) {
        conflicts.push({ code: 'delete_edit', path: `/marks/${key}` })
      }
      continue
    }

    if (r === MISSING && l !== MISSING) {
      if (!marksEqual(l, b)) {
        conflicts.push({ code: 'delete_edit', path: `/marks/${key}` })
      }
      continue
    }

    if (l !== MISSING && r !== MISSING) {
      if (marksEqual(l, r)) {
        setSafeProperty(mergedMarks, key, cloneMark(r))
      } else if (marksEqual(l, b)) {
        setSafeProperty(mergedMarks, key, cloneMark(r))
      } else if (marksEqual(r, b)) {
        setSafeProperty(mergedMarks, key, cloneMark(l))
      } else {
        const res = mergeMark(key, b, l, r)
        if (res.conflicts.length > 0) {
          conflicts.push(...res.conflicts)
        } else if (res.mark) {
          setSafeProperty(mergedMarks, key, res.mark)
        }
      }
    }
  }

  for (const [, mark] of Object.entries(mergedMarks)) {
    if (mark.parentId !== undefined && !Object.prototype.hasOwnProperty.call(mergedMarks, mark.parentId)) {
      const existsInConflict = conflicts.some((c) => c.path === `/marks/${mark.parentId}`)
      if (!existsInConflict) {
        conflicts.push({ code: 'parent_deleted', path: `/marks/${mark.parentId}` })
      }
    }
  }

  const fieldResult = mergeFields(base.fields, local.fields, remote.fields)
  conflicts.push(...fieldResult.conflicts)

  if (conflicts.length === 0) {
    conflicts.push(...validateCrossFields(fieldResult.fields, fieldCatalog))
  }

  if (conflicts.length > 0) {
    return {
      decision: 'conflict',
      conflicts,
      losses: [],
      reason: conflicts[0].code,
    }
  }

  const candidate = {
    pdfRef: remote.pdfRef,
    marks: mergedMarks,
    fields: fieldResult.fields,
  }

  if (snapshotsEqual(candidate, remote)) {
    return {
      decision: 'noop',
      conflicts: [],
      losses: [],
      reason: 'already_current',
    }
  }

  return {
    decision: 'merge',
    conflicts: [],
    losses: [],
    candidate,
  }
}
