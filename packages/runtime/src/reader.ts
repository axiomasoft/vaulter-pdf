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

interface HandleState {
  id: string
  url: string
  revision: string
  length: number
  generation: number
  controller: AbortController
  closed: boolean
  fullBuffer?: Uint8Array
}

export class PdfReader {
  private handles = new Map<string, HandleState>()
  private inflight = new Map<string, Promise<Uint8Array>>()
  private nextHandle = 1
  private generation = 0
  private readonly log: Array<{ generation: number; offset: number; length: number; status: number; actualLength: number }> = []

  constructor(private readonly transport: PdfTransport) {}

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

    const dedupeKey = `${handle}:${state.generation}:${offset}:${length}`
    const existing = this.inflight.get(dedupeKey)
    if (existing) {
      return existing
    }

    const task = this.fetchRange(state, offset, length).finally(() => {
      this.inflight.delete(dedupeKey)
    })
    this.inflight.set(dedupeKey, task)
    return task
  }

  close(handle: string): void {
    const state = this.handles.get(handle)
    if (!state) return
    state.closed = true
    state.controller.abort()
    this.handles.delete(handle)
  }

  closeAll(): void {
    for (const state of this.handles.values()) {
      state.closed = true
      state.controller.abort()
    }
    this.handles.clear()
    this.inflight.clear()
  }

  requestLog() {
    return [...this.log]
  }

  private async fetchRange(state: HandleState, offset: number, length: number): Promise<Uint8Array> {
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
