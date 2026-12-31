<template>
  <div
    class="edge-safe pointer-events-none fixed inset-0 z-[90] flex items-center justify-center bg-[var(--brand-alpha-light)] p-6 backdrop-blur-sm"
    data-testid="overlay-project-drop"
  >
    <div
      class="flex max-w-md flex-col items-center gap-3 rounded-2xl surface-card border-2 border-dashed border-[var(--brand)] px-8 py-10 text-center shadow-2xl"
    >
      <CloudArrowUpIcon class="h-10 w-10 txt-brand" aria-hidden="true" />
      <p class="text-lg font-semibold txt-primary">
        {{ $t('projects.files.dropHere', { project: name }) }}
      </p>
      <p v-if="calendar" class="text-sm txt-secondary" data-testid="text-project-drop-calendar">
        {{ $t('projects.calendarFile.drop') }}
      </p>
    </div>
  </div>
</template>

<script setup lang="ts">
import { CloudArrowUpIcon } from '@heroicons/vue/24/outline'

/** Shown while something is dragged over the project page. It never takes the pointer. */
defineProps<{
  name: string
  /** A calendar file dropped here adds its dates. */
  calendar?: boolean
}>()
</script>
