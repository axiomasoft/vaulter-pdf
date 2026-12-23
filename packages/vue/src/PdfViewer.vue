<script setup lang="ts">
import { ref } from 'vue'
import PdfComments from './annotations/PdfComments.vue'
import type { LayerEvent } from '@vaulter/pdf-runtime'

defineProps<{
  revision: string
  pageCount?: number
  searchEnabled?: boolean
  outlineEnabled?: boolean
  commentsEnabled?: boolean
  comments?: readonly LayerEvent[]
}>()

const currentPage = ref(1)
const zoom = ref(100)
const query = ref('')
</script>

<template>
  <div class="vaulter-pdf-viewer" data-write-mode="read-only" :data-revision="revision">
    <div class="vaulter-pdf-toolbar">
      <span>Page {{ currentPage }}<template v-if="pageCount"> / {{ pageCount }}</template></span>
      <span>Zoom {{ zoom }}%</span>
      <input
        v-if="searchEnabled !== false"
        v-model="query"
        type="search"
        placeholder="Search document"
        aria-label="Search document"
      >
    </div>
    <div class="vaulter-pdf-canvas" role="document" aria-label="PDF Document" />
    <PdfComments v-if="commentsEnabled && comments" :events="comments" />
  </div>
</template>
