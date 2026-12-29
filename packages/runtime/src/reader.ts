export interface PdfAbilities {
  view: boolean
  download: boolean
  print: boolean
  search: boolean
  outline: boolean
}

export interface PdfOpenResult {
  kind: 'pdf'
  revision: string
  writeMode: 'read-only'
  handle: string
  length: number
  abilities: PdfAbilities
}

export interface PdfRangeResponse {
  status: 200 | 206 | 302 | 403 | 404 | 416 | 423
  bytes?: Uint8Array
  revision?: string
  totalLength?: number
  contentRange?: string
}

export type PdfTransport = (
  url: string,
  headers: Record<string, string>,
  signal: AbortSignal,
) => Promise<PdfRangeResponse>

export const DEFAULT_CHUNK_BYTES = 64 * 1024
export const MAX_COALESCE_BYTES = 1024 * 1024
export const MAX_FULL_DOWNLOAD_FALLBACK_BYTES = 16 * 1024 * 1024

interface PendingRead {
  offset: number
  length: number
  resolve: (bytes: Uint8Array) => void
  reject: (reason: Error) => void
}

interface HandleState {
  id: string
  url: string
  revision: string
  length: number
  generation: number
  controller: AbortController
  closed: boolean
  fullBuffer?: Uint8Array
  pendingBatch: PendingRead[]
  flushScheduled: boolean
}

export interface PdfReaderOptions {
  chunkBytes?: number
  maxCoalesceBytes?: number
}

export class PdfReader {
  private readonly handles = new Map<string, HandleState>()
  private readonly inflight = new Map<string, Promise<Uint8Array>>()
  private nextHandle = 1
  private generation = 0
  private readonly chunkBytes: number
  private readonly maxCoalesceBytes: number
  private readonly log: Array<{ generation: number; offset: number; length: number; status: number; actualLength: number }> = []

  constructor(
    private readonly transport: PdfTransport,
    options: PdfReaderOptions = {},
  ) {
    this.chunkBytes = options.chunkBytes ?? DEFAULT_CHUNK_BYTES
    this.maxCoalesceBytes = options.maxCoalesceBytes ?? MAX_COALESCE_BYTES
    if (!Number.isSafeInteger(this.chunkBytes) || this.chunkBytes < 1) {
      throw new RangeError('chunkBytes must be a positive safe integer')
    }
    if (!Number.isSafeInteger(this.maxCoalesceBytes) || this.maxCoalesceBytes < this.chunkBytes) {
      throw new RangeError('maxCoalesceBytes must be >= chunkBytes')
    }
  }

  open(input: { url: string; revision: string; length: number; abilities: PdfAbilities }): PdfOpenResult {
    // Switching document cancels all prior generations immediately.
    this.closeAll()
    this.generation += 1
    const id = `pdf-${this.nextHandle++}`
    this.handles.set(id, {
      id,
      url: input.url,
      revision: input.revision,
      length: input.length,
      generation: this.generation,
      controller: new AbortController(),
      closed: false,
      pendingBatch: [],
      flushScheduled: false,
    })

    return {
      kind: 'pdf',
      revision: input.revision,
      writeMode: 'read-only',
      handle: id,
      length: input.length,
      abilities: input.abilities,
    }
  }

  async read(handle: string, offset: number, length: number): Promise<Uint8Array> {
    const state = this.handles.get(handle)
    if (!state || state.closed) {
      throw new Error('Reader handle is closed')
    }
    if (!Number.isSafeInteger(offset) || !Number.isSafeInteger(length) || offset < 0 || length < 0) {
      throw new Error('Invalid range arguments')
    }
    if (!Number.isSafeInteger(offset + length)) {
      throw new Error('Range offset + length overflow')
    }
    if (offset + length > state.length) {
      throw new Error('Range exceeds document EOF')
    }
    if (length === 0) {
      return new Uint8Array(0)
    }

    if (state.fullBuffer) {
      return state.fullBuffer.slice(offset, offset + length)
    }

    // Split oversized reads into bounded chunks <= maxCoalesceBytes
    if (length > this.maxCoalesceBytes) {
      const output = new Uint8Array(length)
      let cursor = 0
      while (cursor < length) {
        const chunkLen = Math.min(this.maxCoalesceBytes, length - cursor)
        const chunk = await this.readBounded(state, offset + cursor, chunkLen)
        output.set(chunk, cursor)
        cursor += chunkLen
      }
      return output
    }

    return this.readBounded(state, offset, length)
  }

  close(handle: string): void {
    const state = this.handles.get(handle)
    if (!state) return
    state.closed = true
    state.controller.abort()
    this.handles.delete(handle)

    // Reject any pending coalesced waiters for this handle
    const pending = state.pendingBatch.splice(0, state.pendingBatch.length)
    for (const waiter of pending) {
      waiter.reject(new Error('Stale response discarded after document switch'))
    }

    // Purge all inflight entries belonging to this handle so memory never leaks
    const prefix = `${handle}:`
    for (const key of Array.from(this.inflight.keys())) {
      if (key.startsWith(prefix)) {
        this.inflight.delete(key)
      }
    }
  }

  closeAll(): void {
    for (const handle of Array.from(this.handles.keys())) {
      this.close(handle)
    }
    this.handles.clear()
    this.inflight.clear()
  }

  inflightCount(): number {
    return this.inflight.size
  }

  requestLog() {
    return [...this.log]
  }

  private readBounded(state: HandleState, offset: number, length: number): Promise<Uint8Array> {
    const dedupeKey = `${state.id}:${state.generation}:${offset}:${length}`
    const existing = this.inflight.get(dedupeKey)
    if (existing) {
      return existing
    }

    const promise = new Promise<Uint8Array>((resolve, reject) => {
      state.pendingBatch.push({ offset, length, resolve, reject })
      if (!state.flushScheduled) {
        state.flushScheduled = true
        queueMicrotask(() => {
          this.flushBatch(state)
        })
      }
    }).finally(() => {
      this.inflight.delete(dedupeKey)
    })

    this.inflight.set(dedupeKey, promise)
    return promise
  }

  private flushBatch(state: HandleState): void {
    state.flushScheduled = false
    const batch = state.pendingBatch.splice(0, state.pendingBatch.length)
    if (batch.length === 0) {
      return
    }
    if (state.closed || state.generation !== this.generation) {
      const err = new Error('Stale response discarded after document switch')
      for (const req of batch) {
        req.reject(err)
      }
      return
    }

    // Sort by offset and coalesce nearby/adjacent ranges within chunkBytes gap up to maxCoalesceBytes
    batch.sort((a, b) => a.offset - b.offset || a.length - b.length)

    const groups: Array<{ start: number; end: number; requests: PendingRead[] }> = []
    for (const req of batch) {
      const reqEnd = req.offset + req.length
      const current = groups[groups.length - 1]
      if (
        current &&
        req.offset <= current.end + this.chunkBytes &&
        Math.max(current.end, reqEnd) - current.start <= this.maxCoalesceBytes
      ) {
        current.end = Math.max(current.end, reqEnd)
        current.requests.push(req)
      } else {
        groups.push({ start: req.offset, end: reqEnd, requests: [req] })
      }
    }

    for (const group of groups) {
      const groupLength = group.end - group.start
      void this.fetchRange(state, group.start, groupLength)
        .then((bytes) => {
          for (const req of group.requests) {
            const relStart = req.offset - group.start
            req.resolve(bytes.slice(relStart, relStart + req.length))
          }
        })
        .catch((err: unknown) => {
          const error = err instanceof Error ? err : new Error(String(err))
          for (const req of group.requests) {
            req.reject(error)
          }
        })
    }
  }

  private async fetchRange(state: HandleState, offset: number, length: number): Promise<Uint8Array> {
    if (state.closed || state.generation !== this.generation) {
      throw new Error('Stale response discarded after document switch')
    }
    if (state.fullBuffer) {
      return state.fullBuffer.slice(offset, offset + length)
    }

    const end = offset + length - 1
    const res = await this.transport(
      state.url,
      { Range: `bytes=${offset}-${end}` },
      state.controller.signal,
    )

    if (state.closed || state.generation !== this.generation) {
      throw new Error('Stale response discarded after document switch')
    }
    if (res.revision && res.revision !== state.revision) {
      this.close(state.id)
      throw new Error('Revision changed; reopen required')
    }

    const actualLength = res.bytes?.byteLength ?? 0
    this.log.push({ generation: state.generation, offset, length, status: res.status, actualLength })

    if (res.status === 200) {
      if (!res.bytes || res.bytes.byteLength > MAX_FULL_DOWNLOAD_FALLBACK_BYTES) {
        this.close(state.id)
        throw new Error('Full download fallback exceeded limit')
      }
      if (res.bytes.byteLength !== state.length) {
        this.close(state.id)
        throw new Error('Full download length mismatch')
      }
      state.fullBuffer = res.bytes
      return res.bytes.slice(offset, offset + length)
    }

    if (res.status === 302) {
      throw new Error('Redirect requires authorized download')
    }
    if (res.status === 423) {
      throw new Error('Document is locked')
    }
    if (res.status === 403 || res.status === 404) {
      this.close(state.id)
      throw new Error(`Access closed (${res.status})`)
    }
    if (res.status === 416) {
      throw new Error('Range not satisfiable; refresh metadata')
    }

    if (res.status !== 206 || !res.bytes || res.bytes.byteLength !== length) {
      this.close(state.id)
      throw new Error(`Short or invalid range response (${actualLength} !== ${length})`)
    }

    return res.bytes
  }
}
