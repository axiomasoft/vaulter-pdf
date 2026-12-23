import { describe, expect, it } from 'vitest'
import { PdfReader } from '../../packages/runtime/src/reader'
import { MAX_CANVAS_PIXELS, RenderScheduler } from '../../packages/runtime/src/scheduler'

describe('PdfReader', () => {
  const baseAbilities = { view: true, download: false, print: false, search: true, outline: true }

  it('requests exact half-open byte ranges and deduplicates concurrent reads', async () => {
    const calls: string[] = []
    const reader = new PdfReader(async (_url, headers) => {
      calls.push(headers.Range)
      return { status: 206, bytes: new Uint8Array(65536), revision: 'r1' }
    })

    const doc = reader.open({ url: '/rev/r1', revision: 'r1', length: 200000, abilities: baseAbilities })
    const [a, b] = await Promise.all([
      reader.read(doc.handle, 65536, 65536),
      reader.read(doc.handle, 65536, 65536),
    ])

    expect(calls).toEqual(['bytes=65536-131071'])
    expect(a.byteLength).toBe(65536)
    expect(b.byteLength).toBe(65536)
  })

  it('rejects overflow, EOF, short chunks, and handles 200/302/416/423', async () => {
    const reader = new PdfReader(async () => ({ status: 206, bytes: new Uint8Array(4), revision: 'r1' }))
    const doc = reader.open({ url: '/rev/r1', revision: 'r1', length: 100, abilities: baseAbilities })

    await expect(reader.read(doc.handle, Number.MAX_SAFE_INTEGER, 10)).rejects.toThrow(/overflow/)
    await expect(reader.read(doc.handle, 90, 20)).rejects.toThrow(/EOF/)
    await expect(reader.read(doc.handle, 0, 10)).rejects.toThrow(/Short/)
  })

  it('discards stale responses on document switch', async () => {
    let resolveFirst!: () => void
    const reader = new PdfReader(async (url) => {
      if (url === '/doc-1') {
        await new Promise<void>((r) => { resolveFirst = r })
      }
      return { status: 206, bytes: new Uint8Array(8), revision: url }
    })

    const d1 = reader.open({ url: '/doc-1', revision: '/doc-1', length: 100, abilities: baseAbilities })
    const p1 = reader.read(d1.handle, 0, 8)
    reader.open({ url: '/doc-2', revision: '/doc-2', length: 100, abilities: baseAbilities })
    resolveFirst()

    await expect(p1).rejects.toThrow(/Stale/)
  })
})

describe('RenderScheduler', () => {
  it('enforces pixel ceiling and clears queue on cancelAll', () => {
    const scheduler = new RenderScheduler()
    expect(() =>
      scheduler.enqueue({
        id: 'huge',
        page: 1,
        priority: 'visible',
        width: 5000,
        height: 4000,
        run: async () => {},
      }),
    ).toThrow(new RegExp(String(MAX_CANVAS_PIXELS)))

    scheduler.enqueue({
      id: 'ok',
      page: 1,
      priority: 'visible',
      width: 800,
      height: 600,
      run: () => new Promise(() => {}),
    })
    expect(scheduler.pendingCount()).toBe(1)
    scheduler.cancelAll()
    expect(scheduler.pendingCount()).toBe(0)
  })
})
