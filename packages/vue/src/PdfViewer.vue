<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import {
  PdfReader,
  RenderScheduler,
  normalizeRotation,
  pdfToView,
  type LayerEvent,
  type PageMetrics,
  type PdfAbilities,
  type PdfRect,
  type PdfTransport,
  type Rotation,
} from '@vaulter/pdf-runtime'
import PdfComments, { type CommentAddPayload } from './annotations/PdfComments.vue'

export interface ViewerRedactionMask {
  id: string
  page: number
  rectPt: PdfRect
}

export type PageRenderCallback = (context: {
  page: number
  zoom: number
  rotation: Rotation
  widthPx: number
  heightPx: number
  canvas: HTMLCanvasElement | null
  reader: PdfReader | null
  handle: string | null
  signal: AbortSignal
}) => Promise<void>

const DEFAULT_PAGE_WIDTH_PT = 595.28
const DEFAULT_PAGE_HEIGHT_PT = 841.89

const props = withDefaults(
  defineProps<{
    revision: string
    pageCount?: number
    streamUrl?: string
    byteLength?: number
    abilities?: PdfAbilities
    transport?: PdfTransport
    pageRenderer?: PageRenderCallback
    searchEnabled?: boolean
    outlineEnabled?: boolean
    commentsEnabled?: boolean
    showInternalComments?: boolean
    canAnnotate?: boolean
    canRedact?: boolean
    comments?: readonly LayerEvent[]
    resolvedMarkIds?: readonly string[]
    redactionMasks?: readonly ViewerRedactionMask[]
    initialPage?: number
    initialZoom?: number
    initialRotation?: Rotation
  }>(),
  {
    pageCount: 1,
    searchEnabled: true,
    outlineEnabled: true,
    commentsEnabled: false,
    showInternalComments: false,
    canAnnotate: false,
    canRedact: false,
    comments: () => [],
    resolvedMarkIds: () => [],
    redactionMasks: () => [],
    initialPage: 1,
    initialZoom: 100,
    initialRotation: 0,
  },
)

const emit = defineEmits<{
  (e: 'update:page', page: number): void
  (e: 'update:zoom', zoom: number): void
  (e: 'update:rotation', rotation: Rotation): void
  (e: 'search', query: string): void
  (e: 'add-comment', payload: CommentAddPayload): void
  (e: 'resolve-comment', markId: string): void
  (e: 'select-mark', markId: string): void
  (e: 'add-redaction-mask', mask: { page: number; rectPt: PdfRect }): void
  (e: 'error', message: string): void
}>()

const currentPage = ref(Math.max(1, props.initialPage))
const zoom = ref(Math.min(300, Math.max(50, props.initialZoom)))
const rotation = ref<Rotation>(normalizeRotation(props.initialRotation))
const query = ref('')
const redactionMode = ref(false)
const renderStatus = ref<'idle' | 'rendering' | 'ready' | 'error'>('idle')
const errorMessage = ref<string | null>(null)
const canvasRef = ref<HTMLCanvasElement | null>(null)

const scheduler = new RenderScheduler({ maxConcurrency: 2 })
let reader: PdfReader | null = null
let activeHandle: string | null = null

const totalPages = computed(() => Math.max(1, props.pageCount))
const scale = computed(() => zoom.value / 100)

const pageMetrics = computed<PageMetrics>(() => ({
  cropBox: [0, 0, DEFAULT_PAGE_WIDTH_PT, DEFAULT_PAGE_HEIGHT_PT],
  userUnit: 1,
  rotation: rotation.value,
  scale: scale.value,
}))

const viewportSize = computed(() => {
  const swapped = rotation.value === 90 || rotation.value === 270
  const widthPt = swapped ? DEFAULT_PAGE_HEIGHT_PT : DEFAULT_PAGE_WIDTH_PT
  const heightPt = swapped ? DEFAULT_PAGE_WIDTH_PT : DEFAULT_PAGE_HEIGHT_PT
  return {
    width: Math.max(1, Math.round(widthPt * scale.value)),
    height: Math.max(1, Math.round(heightPt * scale.value)),
  }
})

const pageMarks = computed(() =>
  props.comments
    .filter((event) => event.page === currentPage.value && (props.showInternalComments || !event.internal))
    .map((event) => {
      try {
        return { event, box: pdfToView(event.rectPt, pageMetrics.value) }
      } catch {
        return null
      }
    })
    .filter((item): item is NonNullable<typeof item> => item !== null),
)

const pageMasks = computed(() =>
  props.redactionMasks
    .filter((mask) => mask.page === currentPage.value)
    .map((mask) => {
      try {
        return { mask, box: pdfToView(mask.rectPt, pageMetrics.value) }
      } catch {
        return null
      }
    })
    .filter((item): item is NonNullable<typeof item> => item !== null),
)

function reopenReader(): void {
  if (reader) {
    reader.closeAll()
    reader = null
    activeHandle = null
  }
  if (!props.transport || !props.streamUrl || props.byteLength === undefined) {
    return
  }
  reader = new PdfReader(props.transport)
  const opened = reader.open({
    url: props.streamUrl,
    revision: props.revision,
    length: props.byteLength,
    abilities: props.abilities ?? {
      view: true,
      download: false,
      print: false,
      search: props.searchEnabled,
      outline: props.outlineEnabled,
    },
  })
  activeHandle = opened.handle
}

function scheduleCurrentPageRender(): void {
  scheduler.cancelAll()
  errorMessage.value = null
  renderStatus.value = 'rendering'

  const targetPage = currentPage.value
  const targetZoom = zoom.value
  const targetRotation = rotation.value
  const { width, height } = viewportSize.value

  try {
    scheduler.enqueue({
      id: `${props.revision}:p${targetPage}:z${targetZoom}:r${targetRotation}`,
      page: targetPage,
      priority: 'visible',
      width,
      height,
      run: async (signal) => {
        try {
          if (props.pageRenderer) {
            await props.pageRenderer({
              page: targetPage,
              zoom: targetZoom,
              rotation: targetRotation,
              widthPx: width,
              heightPx: height,
              canvas: canvasRef.value,
              reader,
              handle: activeHandle,
              signal,
            })
          } else if (reader && activeHandle && props.byteLength && props.byteLength > 0) {
            await reader.read(activeHandle, 0, Math.min(1024, props.byteLength))
          }
          if (!signal.aborted) {
            renderStatus.value = 'ready'
          }
        } catch (err: unknown) {
          if (signal.aborted) return
          const msg = err instanceof Error ? err.message : 'Unable to render PDF page.'
          errorMessage.value = msg
          renderStatus.value = 'error'
          emit('error', msg)
        }
      },
    })
  } catch (err: unknown) {
    const msg = err instanceof Error ? err.message : 'Canvas render budget exceeded.'
    errorMessage.value = msg
    renderStatus.value = 'error'
    emit('error', msg)
  }
}

function goToPage(page: number): void {
  const clamped = Math.min(totalPages.value, Math.max(1, Math.trunc(page)))
  if (clamped !== currentPage.value) {
    currentPage.value = clamped
    emit('update:page', clamped)
  }
}

function setZoom(next: number): void {
  const clamped = Math.min(300, Math.max(50, Math.round(next)))
  if (clamped !== zoom.value) {
    zoom.value = clamped
    emit('update:zoom', clamped)
  }
}

function rotateClockwise(): void {
  const next = normalizeRotation(rotation.value + 90)
  rotation.value = next
  emit('update:rotation', next)
}

function triggerSearch(): void {
  emit('search', query.value.trim())
}

function handleAddQuickRedaction(): void {
  if (!props.canRedact) return
  emit('add-redaction-mask', {
    page: currentPage.value,
    rectPt: [40, 680, 240, 720],
  })
}

watch(
  () => [props.revision, props.streamUrl, props.byteLength] as const,
  () => {
    reopenReader()
    scheduleCurrentPageRender()
  },
  { immediate: true },
)

watch([currentPage, zoom, rotation], () => {
  scheduleCurrentPageRender()
})

onBeforeUnmount(() => {
  scheduler.cancelAll()
  reader?.closeAll()
  reader = null
  activeHandle = null
})
</script>

<template>
  <div
    class="vaulter-pdf-viewer"
    data-write-mode="read-only"
    :data-revision="revision"
    :data-render-status="renderStatus"
  >
    <div class="vaulter-pdf-toolbar" role="toolbar" aria-label="PDF controls">
      <div class="vaulter-pdf-toolbar-group">
        <button
          type="button"
          class="vaulter-pdf-btn"
          data-action="prev-page"
          :disabled="currentPage <= 1"
          @click="goToPage(currentPage - 1)"
        >
          Prev
        </button>
        <span data-testid="page-indicator">Page {{ currentPage }} / {{ totalPages }}</span>
        <button
          type="button"
          class="vaulter-pdf-btn"
          data-action="next-page"
          :disabled="currentPage >= totalPages"
          @click="goToPage(currentPage + 1)"
        >
          Next
        </button>
      </div>

      <div class="vaulter-pdf-toolbar-group">
        <button
          type="button"
          class="vaulter-pdf-btn"
          data-action="zoom-out"
          :disabled="zoom <= 50"
          @click="setZoom(zoom - 25)"
        >
          -
        </button>
        <span data-testid="zoom-indicator">Zoom {{ zoom }}%</span>
        <button
          type="button"
          class="vaulter-pdf-btn"
          data-action="zoom-in"
          :disabled="zoom >= 300"
          @click="setZoom(zoom + 25)"
        >
          +
        </button>
      </div>

      <div class="vaulter-pdf-toolbar-group">
        <button
          type="button"
          class="vaulter-pdf-btn"
          data-action="rotate"
          @click="rotateClockwise"
        >
          Rotate {{ rotation }}°
        </button>
        <button
          v-if="canRedact"
          type="button"
          class="vaulter-pdf-btn"
          :class="{ 'vaulter-pdf-btn--active': redactionMode }"
          data-action="toggle-redact"
          @click="redactionMode = !redactionMode"
        >
          Redact
        </button>
        <button
          v-if="canRedact && redactionMode"
          type="button"
          class="vaulter-pdf-btn"
          data-action="mark-redaction"
          @click="handleAddQuickRedaction"
        >
          Add Mask
        </button>
      </div>

      <input
        v-if="searchEnabled !== false"
        v-model="query"
        class="vaulter-pdf-search"
        type="search"
        placeholder="Search document"
        aria-label="Search document"
        @keyup.enter="triggerSearch"
      >
    </div>

    <div class="vaulter-pdf-stage">
      <div v-if="errorMessage" class="vaulter-pdf-error" role="alert">
        {{ errorMessage }}
      </div>

      <div
        class="vaulter-pdf-canvas-wrapper"
        role="document"
        aria-label="PDF Document"
        :style="{ width: `${viewportSize.width}px`, height: `${viewportSize.height}px` }"
      >
        <canvas
          ref="canvasRef"
          class="vaulter-pdf-canvas"
          :width="viewportSize.width"
          :height="viewportSize.height"
        />

        <div class="vaulter-pdf-overlay" aria-label="Annotations and redactions">
          <button
            v-for="item in pageMarks"
            :key="item.event.eventId"
            type="button"
            class="vaulter-pdf-overlay-mark"
            :data-mark-id="item.event.markId"
            :style="{
              left: `${item.box.x}px`,
              top: `${item.box.y}px`,
              width: `${item.box.width}px`,
              height: `${item.box.height}px`,
            }"
            :title="item.event.body"
            @click="emit('select-mark', item.event.markId)"
          />

          <div
            v-for="entry in pageMasks"
            :key="entry.mask.id"
            class="vaulter-pdf-redaction-mask"
            :data-mask-id="entry.mask.id"
            :style="{
              left: `${entry.box.x}px`,
              top: `${entry.box.y}px`,
              width: `${entry.box.width}px`,
              height: `${entry.box.height}px`,
            }"
          />
        </div>
      </div>
    </div>

    <PdfComments
      v-if="commentsEnabled"
      :events="comments"
      :current-page="currentPage"
      :show-internal="showInternalComments"
      :can-add="canAnnotate"
      :resolved-mark-ids="resolvedMarkIds"
      @add-comment="emit('add-comment', $event)"
      @resolve-comment="emit('resolve-comment', $event)"
      @jump-to-page="goToPage($event)"
    />
  </div>
</template>
