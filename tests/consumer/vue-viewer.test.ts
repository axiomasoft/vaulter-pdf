// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { PdfApiError, PdfComments, PdfViewer, createPdfClient } from '../../packages/vue/src'
import type { LayerEvent } from '../../packages/runtime/src'

const sampleEvents: LayerEvent[] = [
  {
    eventId: 'evt-1',
    seq: 1,
    markId: 'm-1',
    expectedMarkVersion: 0,
    kind: 'note',
    page: 1,
    rectPt: [20, 700, 180, 740],
    body: 'Verify clause 4',
    internal: false,
  },
  {
    eventId: 'evt-2',
    seq: 2,
    markId: 'm-2',
    expectedMarkVersion: 0,
    kind: 'note',
    page: 2,
    rectPt: [20, 600, 180, 640],
    body: 'Internal legal check',
    internal: true,
  },
]

describe('Vaulter PDF Vue viewer and client', () => {
  it('navigates pages, zooms, rotates, renders overlays, and interacts with comments', async () => {
    const renderedPages: number[] = []
    const wrapper = mount(PdfViewer, {
      props: {
        revision: 'rev-10',
        pageCount: 3,
        commentsEnabled: true,
        canAnnotate: true,
        canRedact: true,
        comments: sampleEvents,
        redactionMasks: [{ id: 'mask-1', page: 1, rectPt: [10, 10, 100, 40] }],
        pageRenderer: async ({ page }) => {
          renderedPages.push(page)
        },
      },
    })

    expect(wrapper.find('[data-testid="page-indicator"]').text()).toBe('Page 1 / 3')
    expect(wrapper.find('[data-testid="zoom-indicator"]').text()).toBe('Zoom 100%')
    expect(wrapper.findAll('.vaulter-pdf-overlay-mark')).toHaveLength(1)
    expect(wrapper.findAll('.vaulter-pdf-redaction-mask')).toHaveLength(1)

    await wrapper.find('[data-action="next-page"]').trigger('click')
    expect(wrapper.find('[data-testid="page-indicator"]').text()).toBe('Page 2 / 3')
    expect(wrapper.emitted('update:page')?.[0]).toEqual([2])

    await wrapper.find('[data-action="zoom-in"]').trigger('click')
    expect(wrapper.find('[data-testid="zoom-indicator"]').text()).toBe('Zoom 125%')

    await wrapper.find('[data-action="rotate"]').trigger('click')
    expect(wrapper.emitted('update:rotation')?.[0]).toEqual([90])

    await wrapper.find('[data-action="toggle-redact"]').trigger('click')
    await wrapper.find('[data-action="mark-redaction"]').trigger('click')
    expect(wrapper.emitted('add-redaction-mask')?.[0]?.[0]).toMatchObject({ page: 2 })

    // Comment sidebar hides internal notes by default and supports jumping & adding
    const commentsComp = wrapper.findComponent(PdfComments)
    expect(commentsComp.findAll('.vaulter-pdf-comment-item')).toHaveLength(1)
    await commentsComp.find('[data-action="jump"]').trigger('click')
    expect(wrapper.find('[data-testid="page-indicator"]').text()).toBe('Page 1 / 3')

    await commentsComp.find('textarea').setValue('New review note')
    await commentsComp.find('form').trigger('submit.prevent')
    expect(wrapper.emitted('add-comment')?.[0]?.[0]).toEqual({
      page: 1,
      body: 'New review note',
      internal: false,
    })

    expect(renderedPages.length).toBeGreaterThanOrEqual(1)
    wrapper.unmount()
  })

  it('shows accessible error banner on renderer failure', async () => {
    const wrapper = mount(PdfViewer, {
      props: {
        revision: 'rev-err',
        pageCount: 1,
        pageRenderer: async () => {
          throw new Error('Range stream unauthorized')
        },
      },
    })

    await new Promise((r) => setTimeout(r, 10))
    expect(wrapper.find('[role="alert"]').text()).toContain('Range stream unauthorized')
    wrapper.unmount()
  })

  it('sends ETag preconditions and Idempotency-Key headers and parses RFC 9457 problems in createPdfClient', async () => {
    const calls: Array<{ url: string; init?: RequestInit }> = []
    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
      const url = String(input)
      calls.push({ url, init })
      if (url.endsWith('/documents/node-1')) {
        return new Response(
          JSON.stringify({ data: { node_id: 'node-1', page_count: 2, etag: '"node-1.0.0"' } }),
          { status: 200, headers: { 'Content-Type': 'application/json', ETag: '"node-1.0.0"' } },
        )
      }
      if (url.endsWith('/documents/node-1/layers')) {
        return new Response(
          JSON.stringify({
            type: 'urn:vaulter:pdf:problem:precondition_failed',
            title: 'Precondition failed',
            status: 412,
            code: 'precondition_failed',
            detail: 'Layer version changed',
            retryable: true,
            request_id: 'req-42',
          }),
          { status: 412, headers: { 'Content-Type': 'application/problem+json' } },
        )
      }
      return new Response(null, { status: 404 })
    })

    const client = createPdfClient({ baseUrl: '/api/vaulter-pdf/v1', fetch: mockFetch })
    const doc = await client.getDocument('node-1')
    expect(doc.etag).toBe('"node-1.0.0"')
    expect(doc.data.page_count).toBe(2)

    await expect(
      client.saveLayer(
        'node-1',
        { mark_id: 'm1', kind: 'note', page: 1, rect_pt: [10, 10, 50, 50], body: 'Hi' },
        { ifMatch: '"node-1.0.0"', idempotencyKey: 'idem-1' },
      ),
    ).rejects.toMatchObject({
      name: 'PdfApiError',
      status: 412,
      code: 'precondition_failed',
      retryable: true,
      requestId: 'req-42',
    })

    const saveHeaders = calls[1]?.init?.headers as Record<string, string>
    expect(saveHeaders['If-Match']).toBe('"node-1.0.0"')
    expect(saveHeaders['X-Vaulter-If-Match']).toBe('"node-1.0.0"')
    expect(saveHeaders['Idempotency-Key']).toBe('idem-1')
    expect(PdfApiError).toBeDefined()
  })
})
