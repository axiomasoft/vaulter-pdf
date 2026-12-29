<script setup lang="ts">
import { computed, ref } from 'vue'
import type { LayerEvent } from '@vaulter/pdf-runtime'

export interface CommentAddPayload {
  page: number
  body: string
  internal: boolean
}

const props = withDefaults(
  defineProps<{
    events: readonly LayerEvent[]
    currentPage?: number
    showInternal?: boolean
    canAdd?: boolean
    resolvedMarkIds?: readonly string[]
  }>(),
  {
    currentPage: 1,
    showInternal: false,
    canAdd: true,
    resolvedMarkIds: () => [],
  },
)

const emit = defineEmits<{
  (e: 'add-comment', payload: CommentAddPayload): void
  (e: 'resolve-comment', markId: string): void
  (e: 'jump-to-page', page: number): void
}>()

const draftBody = ref('')
const draftInternal = ref(false)
const internalVisible = ref(props.showInternal)

const visibleEvents = computed(() =>
  props.events.filter((event) => (internalVisible.value || props.showInternal) || !event.internal),
)

const resolvedSet = computed(() => new Set(props.resolvedMarkIds))

function submitComment(): void {
  const trimmed = draftBody.value.trim()
  if (trimmed.length === 0) return
  emit('add-comment', {
    page: Math.max(1, props.currentPage),
    body: trimmed,
    internal: draftInternal.value && props.showInternal,
  })
  draftBody.value = ''
  draftInternal.value = false
}
</script>

<template>
  <aside class="vaulter-pdf-comments" aria-label="Page comments">
    <div class="vaulter-pdf-comments-header">
      <strong>Comments ({{ visibleEvents.length }})</strong>
      <label v-if="showInternal">
        <input v-model="internalVisible" type="checkbox">
        Internal
      </label>
    </div>

    <ul class="vaulter-pdf-comments-list">
      <li
        v-for="event in visibleEvents"
        :key="event.eventId"
        class="vaulter-pdf-comment-item"
        :class="{ 'vaulter-pdf-comment-item--resolved': resolvedSet.has(event.markId) }"
        :data-mark-id="event.markId"
        :data-page="event.page"
      >
        <div>
          <strong>{{ event.kind }}</strong> (p. {{ event.page }})
          <span v-if="event.internal" class="vaulter-pdf-badge">Internal</span>
        </div>
        <p>{{ event.body }}</p>
        <div class="vaulter-pdf-comment-actions">
          <button
            type="button"
            class="vaulter-pdf-btn"
            data-action="jump"
            @click="emit('jump-to-page', event.page)"
          >
            Go to p. {{ event.page }}
          </button>
          <button
            type="button"
            class="vaulter-pdf-btn"
            data-action="resolve"
            @click="emit('resolve-comment', event.markId)"
          >
            {{ resolvedSet.has(event.markId) ? 'Reopen' : 'Resolve' }}
          </button>
        </div>
      </li>
    </ul>

    <form v-if="canAdd" class="vaulter-pdf-comment-form" @submit.prevent="submitComment">
      <textarea
        v-model="draftBody"
        class="vaulter-pdf-comment-input"
        :placeholder="`Add comment on page ${currentPage}...`"
        aria-label="New comment"
      />
      <label v-if="showInternal">
        <input v-model="draftInternal" type="checkbox">
        Internal thread
      </label>
      <button type="submit" class="vaulter-pdf-btn" data-action="add-comment">
        Add Comment
      </button>
    </form>
  </aside>
</template>
