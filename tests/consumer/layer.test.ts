import { describe, expect, it } from 'vitest'
import {
  createAcroFormFieldCatalog,
  createLayerQueue,
  createPageGeometryCatalog,
  mergeLayer,
  pdfToView,
  validateFormValue,
  validatePdfRect,
  viewToPdf,
  type PageMetrics,
  type Rotation,
} from '../../packages/runtime/src'

describe('PF03 geometry, dynamic catalogs, and layer queue', () => {
  const rotations: Rotation[] = [0, 90, 180, 270]

  it.each(rotations)('round-trips viewToPdf and pdfToView with non-zero CropBox origin within 0.5pt for rotation %i', (rotation) => {
    const metrics: PageMetrics = {
      cropBox: [20, 30, 620, 830],
      userUnit: 1.5,
      rotation,
      scale: 1.25,
    }
    const input = { x: 40, y: 60, width: 120, height: 80 }
    const pdfRect = viewToPdf(input, metrics)

    // Non-zero CropBox origin (20*1.5 = 30, 30*1.5 = 45) MUST be applied in PDF space
    expect(pdfRect[0]).toBeGreaterThanOrEqual(30)
    expect(pdfRect[1]).toBeGreaterThanOrEqual(45)
    expect(pdfRect[2]).toBeLessThanOrEqual(930)
    expect(pdfRect[3]).toBeLessThanOrEqual(1245)

    const roundTrip = pdfToView(pdfRect, metrics)

    expect(Math.abs(roundTrip.x - input.x)).toBeLessThanOrEqual(0.5)
    expect(Math.abs(roundTrip.y - input.y)).toBeLessThanOrEqual(0.5)
    expect(Math.abs(roundTrip.width - input.width)).toBeLessThanOrEqual(0.5)
    expect(Math.abs(roundTrip.height - input.height)).toBeLessThanOrEqual(0.5)
  })

  it('rejects degenerate, non-finite, and out-of-CropBox rects (including below non-zero origin)', () => {
    const metrics: PageMetrics = { cropBox: [0, 0, 600, 800], rotation: 0, scale: 1 }
    expect(() => validatePdfRect([10, 10, 10, 20], metrics)).toThrow(RangeError)
    expect(() => validatePdfRect([-5, 10, 20, 30], metrics)).toThrow(RangeError)
    expect(() => validatePdfRect([0, 0, 650, 100], metrics)).toThrow(RangeError)
    expect(() => validatePdfRect([Number.NaN, 0, 10, 10], metrics)).toThrow(RangeError)

    const offsetMetrics: PageMetrics = { cropBox: [50, 100, 650, 900], rotation: 0, scale: 1 }
    expect(() => validatePdfRect([10, 110, 100, 200], offsetMetrics)).toThrow(RangeError)
    expect(() => validatePdfRect([50, 100, 200, 300], offsetMetrics)).not.toThrow()
  })

  it('supports arbitrary dynamic PageGeometryCatalog and AcroFormFieldCatalog in mergeLayer', () => {
    const pageCatalog = createPageGeometryCatalog([
      { page: 1, cropBox: [0, 0, 595, 842], userUnit: 1, rotation: 0 },
      { page: 12, cropBox: [0, 0, 842, 595], userUnit: 1, rotation: 0 },
    ], 'invoice-2026')

    const fieldCatalog = createAcroFormFieldCatalog({
      vendorName: { type: 'text', maxLength: 80 },
      paid: { type: 'checkbox' },
      paymentTerm: { type: 'choice', options: ['NET15', 'NET30', 'NET60'] },
    }, { id: 'invoice-2026' })

    const base = { pdfRef: 'inv-1', marks: {}, fields: { vendorName: 'Acme' } }
    const local = {
      pdfRef: 'inv-1',
      marks: { n1: { body: 'Check page 12 appendix', page: 12, rectPt: [10, 20, 700, 400] as const } },
      fields: { vendorName: 'Acme', paid: true },
    }
    const remote = {
      pdfRef: 'inv-1',
      marks: {},
      fields: { vendorName: 'Acme', paymentTerm: 'NET30' },
    }

    const merged = mergeLayer(base, local, remote, { pageCatalog, fieldCatalog })
    expect(merged.decision).toBe('merge')
    expect(merged.candidate?.marks.n1.page).toBe(12)
    expect(merged.candidate?.fields).toEqual({
      vendorName: 'Acme',
      paid: true,
      paymentTerm: 'NET30',
    })

    // Prototype pollution keys are blocked
    const pollutedLocal = {
      pdfRef: 'inv-1',
      marks: {},
      fields: JSON.parse('{"__proto__":"polluted"}') as Record<string, string>,
    }
    const blocked = mergeLayer(base, pollutedLocal, remote, { pageCatalog, fieldCatalog })
    expect(blocked.decision).toBe('blocked')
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

    expect(queue.enqueue({ ...e2 }).seq).toBe(e2.seq)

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
