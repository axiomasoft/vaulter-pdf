import type { PdfAbilities, PdfRangeResponse, PdfTransport } from '@vaulter/pdf-runtime'

export interface PdfProblemPayload {
  type?: string
  title?: string
  status: number
  code: string
  detail: string
  retryable?: boolean
  request_id?: string
  meta?: Record<string, unknown>
}

export class PdfApiError extends Error {
  readonly status: number
  readonly code: string
  readonly detail: string
  readonly retryable: boolean
  readonly requestId: string

  constructor(problem: PdfProblemPayload) {
    super(problem.detail || problem.code)
    this.name = 'PdfApiError'
    this.status = problem.status
    this.code = problem.code
    this.detail = problem.detail
    this.retryable = problem.retryable ?? false
    this.requestId = problem.request_id ?? ''
  }
}

export interface PdfDocumentMetadata {
  node_id: string
  filename: string
  mime_type: string
  size_bytes: number
  original_revision_id: string
  original_sha256: string
  page_count: number
  has_signature: boolean
  abilities: PdfAbilities & { comment: boolean; fill_form: boolean }
  layer: {
    head_version: number
    generation: number
    last_event_seq: number
    layer_id: string
  }
  etag: string
}

export interface PdfLayerRevisionRecord {
  id: string
  revision_version: number
  event_seq: number
  event_id: string
  mark_id: string
  kind: 'highlight' | 'underline' | 'note' | 'reply' | 'form'
  page: number
  rect_pt: readonly [number, number, number, number]
  body: string
  parent_id: string | null
  is_internal: boolean
  author_id: string
}

export interface PdfLayersResponse {
  node_id: string
  original_revision_id: string
  original_sha256: string
  head_version: number
  generation: number
  last_event_seq: number
  snapshot: {
    marks: Record<string, unknown>
    fields: Record<string, string | boolean>
  }
  revisions: PdfLayerRevisionRecord[]
  etag: string
}

export interface SaveLayerPayload {
  mark_id: string
  kind: 'highlight' | 'underline' | 'note' | 'reply' | 'form'
  page: number
  rect_pt: readonly [number, number, number, number]
  body?: string
  parent_id?: string | null
  is_internal?: boolean
  field_name?: string | null
  field_value?: string | boolean | null
}

export interface MergeLayerPayload {
  candidate: {
    marks: Record<string, unknown>
    fields: Record<string, string | boolean>
  }
  acked_seq?: number
  original_sha256?: string
  local_pending_events?: Array<Record<string, unknown>>
}

export interface ExportPdfPayload {
  include_comments?: boolean
  include_internal_threads?: boolean
  redaction_masks?: Array<{
    page: number
    x: number
    y: number
    width: number
    height: number
  }>
}

export interface ExportJobRecord {
  job_id: string
  copy_id: string
  state: 'queued' | 'running' | 'succeeded' | 'failed'
  resource_id: string
  original_revision_id: string
  original_sha256: string
  output_blob_id: string | null
  output_sha256: string | null
  signature_status: string
  warnings: string[]
}

export interface PdfClientOptions {
  baseUrl?: string
  fetch?: typeof globalThis.fetch
  headers?: () => Record<string, string> | Promise<Record<string, string>>
}

export interface PdfClient {
  getDocument(nodeId: string, signal?: AbortSignal): Promise<{ data: PdfDocumentMetadata; etag: string }>
  createRangeTransport(nodeId: string): PdfTransport
  getLayers(nodeId: string, signal?: AbortSignal): Promise<{ data: PdfLayersResponse; etag: string }>
  saveLayer(
    nodeId: string,
    payload: SaveLayerPayload,
    options: { ifMatch: string; idempotencyKey: string; signal?: AbortSignal },
  ): Promise<{ data: Record<string, unknown>; etag: string }>
  mergeLayer(
    nodeId: string,
    payload: MergeLayerPayload,
    options: { ifMatch: string; idempotencyKey: string; signal?: AbortSignal },
  ): Promise<{ data: Record<string, unknown>; etag: string }>
  createExport(
    nodeId: string,
    payload: ExportPdfPayload,
    options?: { idempotencyKey?: string; signal?: AbortSignal },
  ): Promise<{ data: ExportJobRecord }>
  getExportJob(nodeId: string, jobId: string, signal?: AbortSignal): Promise<{ data: ExportJobRecord }>
}

async function parseErrorResponse(res: Response): Promise<PdfApiError> {
  try {
    const json = (await res.json()) as Partial<PdfProblemPayload>
    return new PdfApiError({
      status: json.status ?? res.status,
      code: json.code ?? 'http_error',
      detail: typeof json.detail === 'string' ? json.detail : res.statusText || `HTTP ${res.status}`,
      retryable: Boolean(json.retryable),
      request_id: typeof json.request_id === 'string' ? json.request_id : '',
    })
  } catch {
    return new PdfApiError({
      status: res.status,
      code: 'http_error',
      detail: res.statusText || `HTTP ${res.status}`,
    })
  }
}

export function createPdfClient(options: PdfClientOptions = {}): PdfClient {
  const baseUrl = (options.baseUrl ?? '/api/vaulter-pdf/v1').replace(/\/+$/, '')
  const fetchFn = options.fetch ?? globalThis.fetch.bind(globalThis)

  async function buildHeaders(extra: Record<string, string> = {}): Promise<Record<string, string>> {
    const dynamic = options.headers ? await options.headers() : {}
    return {
      Accept: 'application/json',
      ...dynamic,
      ...extra,
    }
  }

  async function requestJson<T>(
    path: string,
    init: { method: string; headers?: Record<string, string>; body?: string; signal?: AbortSignal },
  ): Promise<{ data: T; etag: string }> {
    const res = await fetchFn(`${baseUrl}${path}`, {
      method: init.method,
      headers: await buildHeaders(init.headers),
      body: init.body,
      signal: init.signal,
    })
    if (!res.ok) {
      throw await parseErrorResponse(res)
    }
    const body = (await res.json()) as { data: T }
    const etag = res.headers.get('ETag') ?? ''
    return { data: body.data, etag }
  }

  return {
    getDocument(nodeId, signal) {
      return requestJson<PdfDocumentMetadata>(`/documents/${encodeURIComponent(nodeId)}`, {
        method: 'GET',
        signal,
      })
    },

    createRangeTransport(nodeId): PdfTransport {
      const defaultUrl = `${baseUrl}/documents/${encodeURIComponent(nodeId)}/stream`
      return async (url, headers, signal): Promise<PdfRangeResponse> => {
        const target = url || defaultUrl
        const res = await fetchFn(target, {
          method: 'GET',
          headers: await buildHeaders({ Accept: 'application/pdf', ...headers }),
          signal,
        })
        const status = res.status as PdfRangeResponse['status']
        const revision = res.headers.get('X-Vaulter-Pdf-Revision') ?? undefined
        const contentRange = res.headers.get('Content-Range') ?? undefined
        if (status === 200 || status === 206) {
          const buf = new Uint8Array(await res.arrayBuffer())
          return { status, bytes: buf, revision, contentRange }
        }
        return { status, revision, contentRange }
      }
    },

    getLayers(nodeId, signal) {
      return requestJson<PdfLayersResponse>(`/documents/${encodeURIComponent(nodeId)}/layers`, {
        method: 'GET',
        signal,
      })
    },

    saveLayer(nodeId, payload, reqOptions) {
      return requestJson<Record<string, unknown>>(`/documents/${encodeURIComponent(nodeId)}/layers`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'If-Match': reqOptions.ifMatch,
          'X-Vaulter-If-Match': reqOptions.ifMatch,
          'Idempotency-Key': reqOptions.idempotencyKey,
        },
        body: JSON.stringify(payload),
        signal: reqOptions.signal,
      })
    },

    mergeLayer(nodeId, payload, reqOptions) {
      return requestJson<Record<string, unknown>>(`/documents/${encodeURIComponent(nodeId)}/layers/merge`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'If-Match': reqOptions.ifMatch,
          'X-Vaulter-If-Match': reqOptions.ifMatch,
          'Idempotency-Key': reqOptions.idempotencyKey,
        },
        body: JSON.stringify(payload),
        signal: reqOptions.signal,
      })
    },

    async createExport(nodeId, payload, reqOptions = {}) {
      const headers: Record<string, string> = { 'Content-Type': 'application/json' }
      if (reqOptions.idempotencyKey) {
        headers['Idempotency-Key'] = reqOptions.idempotencyKey
      }
      const res = await requestJson<ExportJobRecord>(`/documents/${encodeURIComponent(nodeId)}/exports`, {
        method: 'POST',
        headers,
        body: JSON.stringify(payload),
        signal: reqOptions.signal,
      })
      return { data: res.data }
    },

    async getExportJob(nodeId, jobId, signal) {
      const res = await requestJson<ExportJobRecord>(
        `/documents/${encodeURIComponent(nodeId)}/exports/${encodeURIComponent(jobId)}`,
        { method: 'GET', signal },
      )
      return { data: res.data }
    },
  }
}
