<script setup lang="ts">
import type { LayerEvent } from '@vaulter/pdf-runtime'

defineProps<{
  events: readonly LayerEvent[]
  showInternal?: boolean
}>()
</script>

<template>
  <aside class="vaulter-pdf-comments" aria-label="Page comments">
    <ul>
      <li
        v-for="event in events.filter((e) => showInternal || !e.internal)"
        :key="event.eventId"
        :data-mark-id="event.markId"
        :data-page="event.page"
      >
        <strong>{{ event.kind }}</strong> (p. {{ event.page }})
        <span v-if="event.internal" class="vaulter-pdf-badge">Internal</span>
        <p>{{ event.body }}</p>
      </li>
    </ul>
  </aside>
</template>
