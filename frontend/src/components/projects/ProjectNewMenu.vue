<template>
  <ProjectPopMenu :label="$t('projects.files.new')" testid="menu-project-files-new">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        class="btn-primary inline-flex flex-shrink-0 items-center gap-1.5 px-4 py-2.5 text-sm font-medium"
        :aria-expanded="open"
        aria-haspopup="menu"
        data-testid="btn-project-files-new"
        @click="toggle"
      >
        {{ $t('projects.files.new') }}
        <ChevronDownIcon class="h-4 w-4" aria-hidden="true" />
      </button>
    </template>
    <template #default="{ close }">
      <button
        v-for="entry in ADD"
        :key="entry.id"
        type="button"
        role="menuitem"
        class="dropdown-item"
        :data-testid="`btn-project-files-new-${entry.id}`"
        @click="pick(() => emit('add', entry.id), close)"
      >
        <component :is="entry.icon" class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        {{ $t(`projects.files.newMenu.${entry.id}`) }}
      </button>
      <div class="my-1 border-t border-light-border/30 dark:border-dark-border/20" role="none" />
      <p class="px-3 pb-1 pt-1 text-xs font-medium txt-secondary" role="none">
        {{ $t('projects.files.createWithAi') }}
      </p>
      <button
        v-for="entry in CREATE"
        :key="entry.id"
        type="button"
        role="menuitem"
        class="dropdown-item"
        :data-testid="`btn-project-files-create-${entry.id}`"
        @click="pick(() => emit('create', entry.id), close)"
      >
        <component :is="entry.icon" class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        {{ $t(`projects.files.createMenu.${entry.id}`) }}
      </button>
    </template>
  </ProjectPopMenu>
</template>

<script setup lang="ts">
import {
  ChevronDownIcon,
  CloudArrowUpIcon,
  DocumentTextIcon,
  GlobeAltIcon,
  LinkIcon,
  PencilSquareIcon,
  PresentationChartBarIcon,
  TableCellsIcon,
} from '@heroicons/vue/24/outline'
import ProjectPopMenu from './ProjectPopMenu.vue'

export type NewFileKind = 'upload' | 'link' | 'text'
export type CreateKind = 'document' | 'sheet' | 'slides' | 'page'

/**
 * "New": add what exists (upload, link, text), or have the AI make a file.
 * A "Create" entry opens a new chat in the project with the sentence started.
 */
const emit = defineEmits<{ add: [kind: NewFileKind]; create: [kind: CreateKind] }>()

const ADD = [
  { id: 'upload', icon: CloudArrowUpIcon },
  { id: 'link', icon: LinkIcon },
  { id: 'text', icon: PencilSquareIcon },
] as const

const CREATE = [
  { id: 'document', icon: DocumentTextIcon },
  { id: 'sheet', icon: TableCellsIcon },
  { id: 'slides', icon: PresentationChartBarIcon },
  { id: 'page', icon: GlobeAltIcon },
] as const

function pick(run: () => void, close: (refocus?: boolean) => void): void {
  close(false)
  run()
}
</script>
