<template>
  <div
    class="sticky bottom-2 z-10 flex flex-wrap items-center justify-between gap-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2 shadow-lg"
    role="region"
    :aria-label="$t('projects.files.selected', count)"
    data-testid="bar-project-files-selection"
  >
    <p class="text-sm font-medium txt-primary" aria-live="polite">
      {{ $t('projects.files.selected', count) }}
    </p>
    <div class="flex flex-wrap items-center gap-1">
      <ProjectMoveMenu
        variant="bar"
        :groups="groups"
        :disabled="busy"
        @move="(group) => emit('move', group)"
      />
      <button
        type="button"
        class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
        :disabled="busy"
        data-testid="btn-project-files-remove-selected"
        @click="emit('remove')"
      >
        <TrashIcon class="h-4 w-4" aria-hidden="true" />
        {{ $t(theirs ? 'projects.files.takeOut' : 'projects.files.remove') }}
      </button>
      <button
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="$t('projects.files.clearSelection')"
        :title="$t('projects.files.clearSelection')"
        data-testid="btn-project-files-clear-selection"
        @click="emit('clear')"
      >
        <XMarkIcon class="h-5 w-5" aria-hidden="true" />
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
import { TrashIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import ProjectMoveMenu from './ProjectMoveMenu.vue'

/** What can be done with the picked files of a project, under the list. */
defineProps<{
  count: number
  /** The groups they can move to. */
  groups: string[]
  busy: boolean
  /** Some of them were added by somebody else. */
  theirs: boolean
}>()
const emit = defineEmits<{ move: [group: string | null]; remove: []; clear: [] }>()
</script>
