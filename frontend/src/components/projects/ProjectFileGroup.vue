<template>
  <section data-testid="section-project-file-group" :data-group="name ?? ''">
    <div class="flex items-center gap-1">
      <button
        type="button"
        class="icon-ghost flex min-h-9 min-w-0 flex-1 items-center gap-2 rounded-lg px-2 py-1.5 text-left"
        :aria-expanded="!folded"
        :aria-controls="listId"
        data-testid="btn-project-file-group-fold"
        @click="folded = !folded"
      >
        <ChevronDownIcon
          class="h-4 w-4 flex-shrink-0 transition-transform"
          :class="folded && '-rotate-90'"
          aria-hidden="true"
        />
        <h2 class="min-w-0 truncate text-sm font-semibold txt-primary">
          <span data-testid="text-project-file-group-name">{{ label }}</span>
          <span class="font-normal txt-secondary"> · {{ files.length }}</span>
        </h2>
      </button>
      <button
        v-if="name !== null && !fixed"
        type="button"
        class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
        :aria-label="$t('projects.files.renameGroupOf', { group: name })"
        :title="$t('projects.files.renameGroup')"
        data-testid="btn-project-file-group-rename"
        @click="rename"
      >
        <PencilSquareIcon class="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
    <ProjectRows
      v-show="!folded"
      :id="listId"
      v-slot="{ row }"
      :rows="files"
      class="mt-1 space-y-2"
    >
      <slot :file="row" />
    </ProjectRows>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDownIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import ProjectRows from './ProjectRows.vue'
import { useDialog } from '@/composables/useDialog'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { cleanGroupName } from '@/utils/projectFiles'

/** One group of files: its name with the count, a fold, and "Rename group". */
const props = defineProps<{
  /** `null` is the section "Other", which has no name to change. */
  name: string | null
  files: ProjectSourceItem[]
  /** The person cannot change the project's files. */
  fixed?: boolean
}>()

const emit = defineEmits<{ rename: [from: string, to: string] }>()
defineSlots<{ default(slot: { file: ProjectSourceItem }): unknown }>()

const { t } = useI18n()
const { prompt } = useDialog()

const folded = ref(false)
const listId = `project-file-group-${useId()}`
const label = computed(() => props.name ?? t('projects.files.other'))

async function rename(): Promise<void> {
  if (props.name === null) return
  const answer = await prompt({
    title: t('projects.files.renameGroup'),
    message: t('projects.files.renameGroupMessage'),
    defaultValue: props.name,
    placeholder: t('projects.files.groupPlaceholder'),
    confirmText: t('common.rename'),
    cancelText: t('common.cancel'),
  })
  const to = cleanGroupName(answer ?? '')
  if (to !== '' && to !== props.name) emit('rename', props.name, to)
}
</script>
