import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { mergeLayer, type PdfLayerSnapshot } from '../../packages/runtime/src/marks/mergeLayer.ts'

interface Vector {
  id: string
  base: PdfLayerSnapshot
  local: PdfLayerSnapshot
  remote: PdfLayerSnapshot
  expected: Record<string, unknown>
}

const vectorsPath = resolve(
  process.env.VAULTER_VECTORS ??
    '../vaulter/plan/office-next/examples/contracts/MG07.json',
)
const vectors = JSON.parse(readFileSync(vectorsPath, 'utf8')) as Vector[]

describe('MG07 mergeLayer vectors', () => {
  it('loads all 22 vectors', () => {
    expect(vectors).toHaveLength(22)
  })

  for (const vec of vectors) {
    it(vec.id, () => {
      const baseBefore = structuredClone(vec.base)
      const localBefore = structuredClone(vec.local)
      const remoteBefore = structuredClone(vec.remote)
      const pdfRefBefore = vec.remote.pdfRef

      const first = mergeLayer(vec.base, vec.local, vec.remote)
      const second = mergeLayer(vec.base, vec.local, vec.remote)

      // Immutability of B, L, R
      expect(vec.base).toEqual(baseBefore)
      expect(vec.local).toEqual(localBefore)
      expect(vec.remote).toEqual(remoteBefore)

      // Determinism
      expect(second).toEqual(first)

      // PDF invariant
      expect(vec.remote.pdfRef).toBe(pdfRefBefore)
      if (first.candidate) {
        expect(first.candidate.pdfRef).toBe(pdfRefBefore)
      }

      // Contract assertions
      expect(first).toEqual(vec.expected)
    })
  }
})
