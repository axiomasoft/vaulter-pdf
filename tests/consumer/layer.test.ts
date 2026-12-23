import { describe, expect, it } from 'vitest'
import {
  createLayerQueue,
  pdfToView,
  validateFormValue,
  validatePdfRect,
  viewToPdf,
  type PageMetrics,
  type Rotation,
} from '../../packages/runtime/src'

describe('PF03 geometry and layer queue', () => {
  const rotations: Rotation[] = [0, 90, 180, 270]

  it.each(rotations)('round-trips viewToPdf and pdfToView within 0.5pt for rotation %i', (rotation) => {
    const metrics: PageMetrics = {
      cropBox: [20, 30, 620, 830],
      userUnit: 1.5,
      rotation,
      scale: 1.25,
    }
    const input = { x: 40, y: 60, width: 120, height: 80 }
    const pdfRect = viewToPdf(input, metrics)
    const roundTrip = pdfToView(pdfRect, metrics)

    expect(Math.abs(roundTrip.x - input.x)).toBeLessThanOrEqual(0.5)
    expect(Math.abs(roundTrip.y - input.y)).toBeLessThanOrEqual(0.5)
    expect(Math.abs(roundTrip.width - input.width)).toBeLessThanOrEqual(0.5)
    expect(Math.abs(roundTrip.height - input.height)).toBeLessThanOrEqual(0.5)
  })

  it('rejects degenerate and out-of-bounds rects', () => {
    const metrics: PageMetrics = { cropBox: [0, 0, 600, 800], rotation: 0, scale: 1 }
    expect(() => validatePdfRect([10, 10, 10, 20], metrics)).toThrow(RangeError)
    expect(() => validatePdfRect([-5, 10, 20, 30], metrics)).toThrow(RangeError)
    expect(() => validatePdfRect([0, 0, 650, 100], metrics)).toThrow(RangeError)
    expect(() => validatePdfRect([Number.NaN, 0, 10, 10], metrics)).toThrow(RangeError)
  })

  it('keeps replies added during save for version 9 without duplicating', () => {
    const queue = createLayerQueue(7)
    const e1 = queue.enqueue({
      eventId: 'evt-1',
      markId: 'm-1',
      expectedMarkVersion: 1,
      kind: 'note',
      page: 1,
      rectPt: [10, 10, 50, 50],
      body: 'Initial note',
    })
    const e2 = queue.enqueue({
      eventId: 'evt-2',
      markId: 'm-1',
      expectedMarkVersion: 1,
      kind: 'reply',
      page: 1,
      rectPt: [10, 10, 50, 50],
      body: 'Reply added while saving v8',
      parentId: 'm-1',
    })

    // Duplicate event is idempotent
    expect(queue.enqueue({ ...e2 }).seq).toBe(e2.seq)

    // Save v8 confirms only up to e1
    queue.acknowledge(8, e1.seq)
    const snap = queue.snapshot()
    expect(snap.confirmedVersion).toBe(8)
    expect(snap.pendingEvents.map((e) => e.eventId)).toEqual(['evt-2'])
  })

  it('validates AcroForm fields including shared multi-widget fields', () => {
    expect(validateFormValue({ name: 'sharedField', type: 'text', maxLength: 10, widgets: 2 }, 'hello')).toBe(true)
    expect(validateFormValue({ name: 'sharedField', type: 'text', maxLength: 3, widgets: 2 }, 'hello')).toBe(false)
    expect(validateFormValue({ name: 'agree', type: 'checkbox' }, true)).toBe(true)
    expect(validateFormValue({ name: 'agree', type: 'checkbox' }, 'yes')).toBe(false)
    expect(validateFormValue({ name: 'status', type: 'choice', options: ['a', 'b'] }, 'a')).toBe(true)
    expect(validateFormValue({ name: 'status', type: 'choice', options: ['a', 'b'] }, 'c')).toBe(false)
  })
})
