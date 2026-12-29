import { describe, expect, it } from 'vitest'
import { DEFAULT_CHUNK_BYTES, MAX_COALESCE_BYTES, PdfReader } from '../../packages/runtime/src/reader'
import {
  MAX_CANVAS_PIXELS,
  MAX_TOTAL_ACTIVE_PIXELS,
  RenderScheduler,
} from '../../packages/runtime/src/scheduler'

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

  it('coalesces nearby concurrent reads within DEFAULT_CHUNK_BYTES up to MAX_COALESCE_BYTES', async () => {
    const calls: string[] = []
    const full = new Uint8Array(2 * 1024 * 1024)
    for (let i = 0; i < full.length; i++) full[i] = i % 251

    const reader = new PdfReader(async (_url, headers) => {
      calls.push(headers.Range)
      const match = /^bytes=(\d+)-(\d+)$/.exec(headers.Range)
      const start = Number(match?.[1] ?? 0)
      const end = Number(match?.[2] ?? 0)
      return { status: 206, bytes: full.slice(start, end + 1), revision: 'r1' }
    })

    const doc = reader.open({ url: '/rev/r1', revision: 'r1', length: full.length, abilities: baseAbilities })
    const [first, second] = await Promise.all([
      reader.read(doc.handle, 0, 1024),
      reader.read(doc.handle, 1024 + DEFAULT_CHUNK_BYTES - 512, 2048),
    ])

    expect(calls).toHaveLength(1)
    expect(calls[0]).toBe(`bytes=0-${1024 + DEFAULT_CHUNK_BYTES - 512 + 2048 - 1}`)
    expect(first).toEqual(full.slice(0, 1024))
    expect(second).toEqual(full.slice(1024 + DEFAULT_CHUNK_BYTES - 512, 1024 + DEFAULT_CHUNK_BYTES - 512 + 2048))

    // Reads larger than MAX_COALESCE_BYTES are split into bounded chunks
    calls.length = 0
    const big = await reader.read(doc.handle, 0, MAX_COALESCE_BYTES + 4096)
    expect(calls).toEqual([`bytes=0-${MAX_COALESCE_BYTES - 1}`, `bytes=${MAX_COALESCE_BYTES}-${MAX_COALESCE_BYTES + 4095}`])
    expect(big.byteLength).toBe(MAX_COALESCE_BYTES + 4096)
  })

  it('rejects overflow, EOF, short chunks, and purges inflight entries on close(handle)', async () => {
    const reader = new PdfReader(async () => ({ status: 206, bytes: new Uint8Array(4), revision: 'r1' }))
    const doc = reader.open({ url: '/rev/r1', revision: 'r1', length: 100, abilities: baseAbilities })

    await expect(reader.read(doc.handle, Number.MAX_SAFE_INTEGER, 10)).rejects.toThrow(/overflow/)
    await expect(reader.read(doc.handle, 90, 20)).rejects.toThrow(/EOF/)
    await expect(reader.read(doc.handle, 0, 10)).rejects.toThrow(/Short/)

    let resolveSlow!: () => void
    const slowReader = new PdfReader(async () => {
      await new Promise<void>((r) => {
        resolveSlow = r
      })
      return { status: 206, bytes: new Uint8Array(8), revision: 'r1' }
    })
    const d2 = slowReader.open({ url: '/rev/slow', revision: 'r1', length: 100, abilities: baseAbilities })
    const inflightPromise = slowReader.read(d2.handle, 0, 8)
    expect(slowReader.inflightCount()).toBe(1)
    slowReader.close(d2.handle)
    expect(slowReader.inflightCount()).toBe(0)
    await expect(inflightPromise).rejects.toThrow(/Stale/)
    if (resolveSlow) resolveSlow()
  })

  it('discards stale responses on document switch', async () => {
    let resolveFirst!: () => void
    const reader = new PdfReader(async (url) => {
      if (url === '/doc-1') {
        await new Promise<void>((r) => {
          resolveFirst = r
        })
      }
      return { status: 206, bytes: new Uint8Array(8), revision: url }
    })

    const d1 = reader.open({ url: '/doc-1', revision: '/doc-1', length: 100, abilities: baseAbilities })
    const p1 = reader.read(d1.handle, 0, 8)
    await Promise.resolve()
    reader.open({ url: '/doc-2', revision: '/doc-2', length: 100, abilities: baseAbilities })
    if (resolveFirst) resolveFirst()

    await expect(p1).rejects.toThrow(/Stale/)
  })
})

describe('RenderScheduler', () => {
  it('validates finite positive dimensions, enforces pixel ceilings, and clears queue on cancelAll', () => {
    const scheduler = new RenderScheduler()

    expect(() =>
      scheduler.enqueue({ id: 'nan', page: 1, priority: 'visible', width: Number.NaN, height: 600, run: async () => {} }),
    ).toThrow(RangeError)
    expect(() =>
      scheduler.enqueue({ id: 'inf', page: 1, priority: 'visible', width: Number.POSITIVE_INFINITY, height: 600, run: async () => {} }),
    ).toThrow(RangeError)
    expect(() =>
      scheduler.enqueue({ id: 'zero', page: 1, priority: 'visible', width: 0, height: 600, run: async () => {} }),
    ).toThrow(RangeError)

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

  it('enforces MAX_TOTAL_ACTIVE_PIXELS budget and evicts lower-priority tasks for visible renders', async () => {
    const aborted: string[] = []
    const started: string[] = []

    const scheduler = new RenderScheduler({
      maxConcurrency: 4,
      maxCanvasPixels: MAX_CANVAS_PIXELS,
      maxTotalActivePixels: MAX_TOTAL_ACTIVE_PIXELS,
    })

    // Fill 48M budget with 3 thumbnail tasks of 16M pixels each (4000x4000)
    for (let i = 1; i <= 3; i++) {
      scheduler.enqueue({
        id: `thumb-${i}`,
        page: i,
        priority: 'thumbnail',
        width: 4000,
        height: 4000,
        run: (signal) =>
          new Promise<void>((resolve) => {
            started.push(`thumb-${i}`)
            signal.addEventListener('abort', () => {
              aborted.push(`thumb-${i}`)
              resolve()
            })
          }),
      })
    }

    expect(scheduler.activePixelCount()).toBe(MAX_TOTAL_ACTIVE_PIXELS)
    expect(scheduler.activeCount()).toBe(3)

    // Enqueue a visible task (16M px) -> must evict a thumbnail to stay within 48M active pixel budget
    let visibleDone!: () => void
    scheduler.enqueue({
      id: 'visible-1',
      page: 10,
      priority: 'visible',
      width: 4000,
      height: 4000,
      run: () =>
        new Promise<void>((resolve) => {
          started.push('visible-1')
          visibleDone = resolve
        }),
    })

    await Promise.resolve()
    expect(aborted.length).toBeGreaterThanOrEqual(1)
    expect(started).toContain('visible-1')
    expect(scheduler.activePixelCount()).toBeLessThanOrEqual(MAX_TOTAL_ACTIVE_PIXELS)

    visibleDone()
    scheduler.cancelAll()
  })
})
