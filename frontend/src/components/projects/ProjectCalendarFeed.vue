<template>
  <div class="mb-4">
    <button
      type="button"
      class="btn-secondary flex w-full items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium"
      aria-haspopup="dialog"
      data-testid="btn-project-calendar-feed"
      @click="open = true"
    >
      <RssIcon class="h-5 w-5 flex-shrink-0" aria-hidden="true" />
      {{ $t('projects.calendarFeed.title') }}
    </button>
    <ProjectCalendarFeedDialog :open="open" :project-id="projectId" @close="open = false" />
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { RssIcon } from '@heroicons/vue/24/outline'
import ProjectCalendarFeedDialog from './ProjectCalendarFeedDialog.vue'

/** The way to have a project's dates in the person's own calendar app. */
defineProps<{ projectId: string }>()

const open = ref(false)
</script>
