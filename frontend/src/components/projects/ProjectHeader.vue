<template>
  <header class="mb-6 flex items-center justify-between gap-3">
    <!-- Title and field share one box (height, padding, border, size), so the text does not move when renaming. -->
    <div class="-ml-3 min-w-0 flex-1">
      <input
        v-if="renaming"
        ref="nameInput"
        v-model="nameDraft"
        type="text"
        maxlength="120"
        class="h-11 w-full px-3 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-2xl font-semibold focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        :aria-label="$t('projects.nameLabel')"
        data-testid="input-project-name"
        @keydown.enter.prevent="saveName"
        @keydown.esc="renaming = false"
        @blur="saveName"
      />
      <h1
        v-else
        class="h-11 truncate border border-transparent px-3 text-2xl font-semibold leading-[2.625rem] txt-primary"
        :title="owns ? $t('projects.rename') : project.name"
        data-testid="text-project-name"
        @dblclick="owns && startRename()"
      >
        {{ project.name }}
      </h1>
      <p
        v-if="ownerName"
        class="-mt-1 truncate px-3 text-sm txt-secondary"
        data-testid="text-project-from"
      >
        {{ $t('projects.from', { name: ownerName }) }}
      </p>
    </div>
    <div class="flex flex-shrink-0 items-center gap-1">
      <slot name="actions" />
      <button
        v-if="owns"
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="$t('projects.rename')"
        :title="$t('projects.rename')"
        data-testid="btn-project-rename"
        @click="startRename"
      >
        <PencilSquareIcon class="h-5 w-5" aria-hidden="true" />
      </button>
      <button
        v-if="exports.onIn(project)"
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="$t('projects.export.label')"
        :title="$t('projects.export.label')"
        data-testid="btn-project-export"
        @click="actions.exportProject(project)"
      >
        <ArrowDownTrayIcon class="h-5 w-5" aria-hidden="true" />
      </button>
      <button
        v-if="owns"
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="$t('projects.delete')"
        :title="$t('projects.delete')"
        data-testid="btn-project-delete"
        @click="actions.deleteProject(project)"
      >
        <TrashIcon class="h-5 w-5" aria-hidden="true" />
      </button>
    </div>
  </header>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowDownTrayIcon, PencilSquareIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { useProjectActions } from '@/composables/useProjectActions'
import { useNotification } from '@/composables/useNotification'
import { useProjectExportStore } from '@/stores/projectExport'
import { useProjectsStore } from '@/stores/projects'
import type { ProjectItem } from '@/services/api/projectsApi'
import { ownsProject, projectOwnerName } from '@/utils/projectAccess'

/**
 * A project's name with rename, export and delete; the page adds its own
 * buttons in front. Of somebody else's project it says whose it is instead.
 */
const props = defineProps<{ project: ProjectItem }>()

const { t } = useI18n()
const store = useProjectsStore()
const actions = useProjectActions()
const exports = useProjectExportStore()
const { error: showError } = useNotification()

const owns = computed(() => ownsProject(props.project))
const ownerName = computed(() => projectOwnerName(props.project))
const renaming = ref(false)
const nameDraft = ref('')
const nameInput = ref<HTMLInputElement | null>(null)

async function startRename(): Promise<void> {
  nameDraft.value = props.project.name
  renaming.value = true
  await nextTick()
  nameInput.value?.focus()
  nameInput.value?.select()
}

async function saveName(): Promise<void> {
  if (!renaming.value) return
  renaming.value = false
  const name = nameDraft.value.trim()
  if (name === '' || name === props.project.name) return
  try {
    await store.update(props.project.id, { name })
  } catch {
    showError(t('projects.renameFailed'))
  }
}
</script>
