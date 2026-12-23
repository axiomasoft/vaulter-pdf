import type { PdfRect } from './geometry'

export type MarkKind = 'highlight' | 'underline' | 'note' | 'reply' | 'form'

export interface LayerEvent {
  eventId: string
  seq: number
  markId: string
  expectedMarkVersion: number
  kind: MarkKind
  page: number
  rectPt: PdfRect
  body: string
  parentId?: string
  internal?: boolean
}

export interface FormFieldSpec {
  name: string
  type: 'text' | 'checkbox' | 'choice'
  maxLength?: number
  options?: readonly string[]
  widgets?: number
}

export interface LayerSnapshot {
  confirmedVersion: number
  lastAckedSeq: number
  pendingEvents: readonly LayerEvent[]
}

export function validateFormValue(spec: FormFieldSpec, value: unknown): boolean {
  if (spec.type === 'text') {
    if (typeof value !== 'string') return false
    if (spec.maxLength !== undefined && value.length > spec.maxLength) return false
    return true
  }
  if (spec.type === 'checkbox') {
    return typeof value === 'boolean'
  }
  if (spec.type === 'choice') {
    if (typeof value !== 'string') return false
    if (!spec.options || !spec.options.includes(value)) return false
    return true
  }
  return false
}

export interface LayerQueue {
  enqueue(event: Omit<LayerEvent, 'seq'>): LayerEvent
  acknowledge(version: number, upToSeq: number): void
  snapshot(): LayerSnapshot
}

/**
 * Local unconfirmed snapshot queue.
 * On acknowledge(version, upToSeq), only events with seq <= upToSeq are removed,
 * so any reply added during an in-flight save stays visible and lands in version+1 once.
 */
export function createLayerQueue(initialVersion = 0): LayerQueue {
  let confirmedVersion = initialVersion
  let lastAckedSeq = 0
  let nextSeq = 1
  const seenEventIds = new Set<string>()
  const pending: LayerEvent[] = []

  return {
    enqueue(input: Omit<LayerEvent, 'seq'>): LayerEvent {
      if (input.page < 1) {
        throw new RangeError('page must be >= 1')
      }
      if (seenEventIds.has(input.eventId)) {
        const existing = pending.find((e) => e.eventId === input.eventId)
        if (existing) return existing
        return { ...input, seq: lastAckedSeq }
      }
      seenEventIds.add(input.eventId)
      const event: LayerEvent = { ...input, seq: nextSeq++ }
      pending.push(event)
      return event
    },

    acknowledge(version: number, upToSeq: number): void {
      if (version > confirmedVersion) {
        confirmedVersion = version
      }
      if (upToSeq > lastAckedSeq) {
        lastAckedSeq = upToSeq
      }
      for (let i = pending.length - 1; i >= 0; i--) {
        if (pending[i].seq <= lastAckedSeq) {
          pending.splice(i, 1)
        }
      }
    },

    snapshot(): LayerSnapshot {
      return {
        confirmedVersion,
        lastAckedSeq,
        pendingEvents: [...pending],
      }
    },
  }
}
