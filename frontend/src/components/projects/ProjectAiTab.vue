<template>
  <section class="space-y-4" data-testid="section-project-ai">
    <ProjectMemoryRule />
    <div class="flex flex-wrap gap-2" role="group" :aria-label="$t('projects.ai.partsLabel')">
      <button
        v-for="option in PARTS"
        :key="option"
        type="button"
        :class="['pill text-sm', part === option && 'pill--active']"
        :aria-pressed="part === option"
        :data-testid="`btn-project-ai-${option}`"
        @click="part = option"
      >
        {{ $t(`projects.ai.parts.${option}`) }}
      </button>
    </div>
    <!-- Both stay mounted, so what is typed in one survives a look at the other. -->
    <ProjectNotes
      v-show="part === 'memory'"
      :project-id="project.id"
      :board="board"
      @open-chat="(chatId) => emit('openChat', chatId)"
      @open-file="(fileId) => emit('openFile', fileId)"
    />
    <ProjectInstructionsTab v-show="part === 'instructions'" :project="project" />
  </section>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import ProjectInstructionsTab from './ProjectInstructionsTab.vue'
import ProjectMemoryRule from './ProjectMemoryRule.vue'
import ProjectNotes from './ProjectNotes.vue'
import { useBoardSpot } from '@/composables/useBoardSpot'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { ProjectItem } from '@/services/api/projectsApi'

/**
 * The AI tab of a project with a board: what the AI keeps in mind here
 * (Memory) and how it should answer (Instructions).
 */
defineProps<{ project: ProjectItem; board: ProjectItems }>()
const emit = defineEmits<{ openChat: [chatId: number]; openFile: [fileId: number] }>()

const PARTS = ['memory', 'instructions'] as const
const part = ref<(typeof PARTS)[number]>('memory')

useBoardSpot((item) => {
  if (item.kind === 'note') part.value = 'memory'
})
</script>
