<template>
  <ProjectPopMenu :label="label" testid="menu-project-item">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="label"
        :title="label"
        :aria-expanded="open"
        aria-haspopup="menu"
        data-testid="btn-project-item-menu"
        @click="toggle"
      >
        <EllipsisHorizontalIcon class="h-5 w-5" aria-hidden="true" />
      </button>
    </template>
    <template #default="{ close }">
      <button
        type="button"
        role="menuitem"
        class="dropdown-item"
        data-testid="btn-project-item-download"
        @click="download(close)"
      >
        <ArrowDownTrayIcon class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        {{ $t('projects.items.downloadDate') }}
      </button>
    </template>
  </ProjectPopMenu>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowDownTrayIcon, EllipsisHorizontalIcon } from '@heroicons/vue/24/outline'
import ProjectPopMenu from './ProjectPopMenu.vue'

/** What can be done with a date of the board beside removing it. */
const props = defineProps<{ title: string }>()
const emit = defineEmits<{ download: [] }>()

const { t } = useI18n()
const label = computed(() => t('projects.items.dateMenu', { name: props.title }))

function download(close: () => void): void {
  close()
  emit('download')
}
</script>
