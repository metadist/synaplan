<template>
  <ProjectPopMenu
    ref="menu"
    :label="$t('projects.files.moveTo')"
    testid="menu-project-file-move"
    @toggled="emit('toggled', $event)"
  >
    <template v-if="variant === 'bar'" #trigger="{ open, toggle }">
      <button
        type="button"
        class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
        :disabled="disabled"
        :aria-expanded="open"
        aria-haspopup="menu"
        data-testid="btn-project-files-move-selected"
        @click="toggle"
      >
        <FolderArrowDownIcon class="h-4 w-4" aria-hidden="true" />
        {{ $t('projects.files.moveTo') }}
      </button>
    </template>
    <template #default="{ close }">
      <button
        v-for="group in groups"
        :key="group"
        type="button"
        role="menuitemradio"
        class="dropdown-item"
        :class="group === current && 'dropdown-item--active'"
        :aria-checked="group === current"
        data-testid="btn-project-file-move-group"
        @click="pick(group, close)"
      >
        <FolderIcon class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        <span class="min-w-0 flex-1 truncate">{{ group }}</span>
        <CheckIcon v-if="group === current" class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
      </button>
      <button
        type="button"
        role="menuitemradio"
        class="dropdown-item"
        :class="current === null && 'dropdown-item--active'"
        :aria-checked="current === null"
        data-testid="btn-project-file-move-other"
        @click="pick(null, close)"
      >
        <FolderIcon class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        <span class="min-w-0 flex-1 truncate">{{ $t('projects.files.other') }}</span>
        <CheckIcon v-if="current === null" class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
      </button>
      <div class="my-1 border-t border-light-border/30 dark:border-dark-border/20" role="none" />
      <button
        type="button"
        role="menuitem"
        class="dropdown-item"
        data-testid="btn-project-file-move-new"
        @click="newGroup(close)"
      >
        <FolderPlusIcon class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        {{ $t('projects.files.newGroup') }}
      </button>
    </template>
  </ProjectPopMenu>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  CheckIcon,
  FolderArrowDownIcon,
  FolderIcon,
  FolderPlusIcon,
} from '@heroicons/vue/24/outline'
import ProjectPopMenu from './ProjectPopMenu.vue'
import { useDialog } from '@/composables/useDialog'
import { cleanGroupName } from '@/utils/projectFiles'

/**
 * "Move to …": the project's groups, "Other", and a new group. `current`
 * marks where one file stands; leave it out for several picked files. A row
 * opens it under its own button with `openAt`; the bar brings its button.
 */
withDefaults(
  defineProps<{
    groups: string[]
    current?: string | null
    variant?: 'row' | 'bar'
    disabled?: boolean
  }>(),
  { current: undefined, variant: 'row', disabled: false }
)

const emit = defineEmits<{ move: [group: string | null]; toggled: [open: boolean] }>()

const { t } = useI18n()
const { prompt } = useDialog()
const menu = ref<InstanceType<typeof ProjectPopMenu> | null>(null)

function openAt(target: HTMLElement | null): void {
  void menu.value?.openAt(target)
}

defineExpose({ openAt })

function pick(group: string | null, close: (refocus?: boolean) => void): void {
  close()
  emit('move', group)
}

async function newGroup(close: (refocus?: boolean) => void): Promise<void> {
  close(false)
  const name = await prompt({
    title: t('projects.files.newGroupTitle'),
    message: t('projects.files.newGroupMessage'),
    placeholder: t('projects.files.groupPlaceholder'),
    confirmText: t('projects.files.moveHere'),
    cancelText: t('common.cancel'),
  })
  const cleaned = cleanGroupName(name ?? '')
  if (cleaned !== '') emit('move', cleaned)
}
</script>
