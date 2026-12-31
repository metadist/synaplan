<template>
  <section class="space-y-4" data-testid="section-project-files">
    <div class="flex items-center gap-3">
      <div class="relative min-w-0 flex-1">
        <MagnifyingGlassIcon
          class="pointer-events-none absolute left-3 top-1/2 z-10 h-4 w-4 -translate-y-1/2 txt-secondary"
          aria-hidden="true"
        />
        <input
          v-model="query"
          type="search"
          autocomplete="off"
          class="w-full pl-9 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          :placeholder="$t('projects.files.search')"
          :aria-label="$t('projects.files.search')"
          data-testid="input-project-files-search"
        />
      </div>
      <ProjectNewMenu v-if="owns" @add="onAdd" @create="onCreate" />
      <input
        ref="fileInput"
        type="file"
        multiple
        class="sr-only"
        tabindex="-1"
        aria-hidden="true"
        data-testid="input-project-files-upload"
        @change="onPicked"
      />
    </div>

    <p v-if="!owns" class="text-sm txt-secondary" data-testid="text-project-files-read-only">
      {{ $t('projects.files.readOnly') }}
    </p>
    <ProjectFilesNotices v-else :files="files" />

    <div v-if="files.loadFailed.value" class="flex flex-col items-start gap-3">
      <p class="text-sm text-red-600 dark:text-red-400" role="alert">
        {{ $t('projects.files.loadFailed') }}
      </p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-project-files-retry"
        @click="void files.load()"
      >
        {{ $t('projects.files.retry') }}
      </button>
    </div>
    <p v-else-if="!files.loaded.value" class="text-sm txt-secondary" role="status">
      {{ $t('common.loading') }}
    </p>
    <EmptyState
      v-else-if="files.count.value === 0 && !files.uploading.value"
      :title="$t(owns ? 'projects.files.empty' : 'projects.files.emptyMember')"
      :icon="FolderOpenIcon"
      :action-label="owns ? $t('projects.files.newMenu.upload') : undefined"
      :action-icon="CloudArrowUpIcon"
      test-id="text-project-files-empty"
      action-test-id="btn-project-files-empty-upload"
      @action="fileInput?.click()"
    />
    <p
      v-else-if="groups.length === 0 && files.count.value > 0"
      class="rounded-xl border border-dashed border-light-border/40 dark:border-dark-border/30 px-4 py-8 text-center text-sm txt-secondary"
      data-testid="text-project-files-no-match"
    >
      {{ $t('projects.files.noMatch') }}
    </p>
    <div
      v-else
      class="space-y-4"
      data-testid="list-project-files"
      @pointerenter="steady.onPointerEnter"
      @pointerleave="steady.onPointerLeave"
      @focusin="steady.onFocusIn"
      @focusout="steady.onFocusOut"
    >
      <ProjectFileGroup
        v-for="group in groups"
        :key="group.name ?? ''"
        v-slot="{ file }"
        :name="group.name"
        :files="group.files"
        :fixed="!owns"
        @rename="(from, to) => void renameGroup(from, to)"
      >
        <ProjectFileRow
          :file="file"
          :mail-from="file.parentId ? mails.get(file.parentId)?.from : null"
          :mail-date="file.parentId ? mails.get(file.parentId)?.date : null"
          :selected="picked.has(file.id)"
          :fixed="!owns"
          :busy="files.busyIds.value.has(file.id)"
          @toggle="toggle"
          @open="openId = $event"
          @read="(id) => void files.read(id)"
          @download="download"
          @move="openMove"
          @remove="remove"
        />
      </ProjectFileGroup>
    </div>

    <div
      v-if="picked.size > 0"
      class="sticky bottom-2 z-10 flex flex-wrap items-center justify-between gap-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2 shadow-lg"
      role="region"
      :aria-label="$t('projects.files.selected', picked.size)"
      data-testid="bar-project-files-selection"
    >
      <p class="text-sm font-medium txt-primary" aria-live="polite">
        {{ $t('projects.files.selected', picked.size) }}
      </p>
      <div class="flex items-center gap-1">
        <ProjectMoveMenu
          variant="bar"
          :groups="names"
          :disabled="pickedBusy"
          @move="moveSelected"
        />
        <button
          type="button"
          class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
          :disabled="pickedBusy"
          data-testid="btn-project-files-remove-selected"
          @click="void removeSelected()"
        >
          <TrashIcon class="h-4 w-4" aria-hidden="true" />
          {{ $t('projects.files.remove') }}
        </button>
        <button
          type="button"
          class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
          :aria-label="$t('projects.files.clearSelection')"
          :title="$t('projects.files.clearSelection')"
          data-testid="btn-project-files-clear-selection"
          @click="picked = new Set()"
        >
          <XMarkIcon class="h-5 w-5" aria-hidden="true" />
        </button>
      </div>
    </div>

    <ProjectMoveMenu
      ref="rowMenu"
      :groups="names"
      :current="moveCurrent"
      @move="moveOne"
      @toggled="steady.onRowMenu"
    />
    <AddSourceDialog
      :open="dialogKind !== null"
      :project-id="project.id"
      :kind="dialogKind ?? 'link'"
      @close="dialogKind = null"
      @added="onAdded"
    />
    <ProjectFilePreview
      :file="openFile"
      :attachments="openAttachments"
      @close="openId = null"
      @open="openId = $event"
    />
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  CloudArrowUpIcon,
  FolderOpenIcon,
  MagnifyingGlassIcon,
  TrashIcon,
  XMarkIcon,
} from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import AddSourceDialog from './AddSourceDialog.vue'
import ProjectFileGroup from './ProjectFileGroup.vue'
import ProjectFilePreview from './ProjectFilePreview.vue'
import ProjectFileRow from './ProjectFileRow.vue'
import ProjectFilesNotices from './ProjectFilesNotices.vue'
import ProjectMoveMenu from './ProjectMoveMenu.vue'
import ProjectNewMenu, { type CreateKind, type NewFileKind } from './ProjectNewMenu.vue'
import type { AddSourcesResult, ProjectItem, ProjectSourceItem } from '@/services/api/projectsApi'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { useProjectFileActions } from '@/composables/useProjectFileActions'
import { useSteadyRows } from '@/composables/useSteadyRows'
import { ownsProject } from '@/utils/projectAccess'
import { groupFiles, groupNames } from '@/utils/projectFiles'

/**
 * The Files tab: search, "New", the files under their groups, and moving one
 * or several of them. The page owns the files, so a drop anywhere lands here.
 */
const props = defineProps<{ project: ProjectItem; files: ProjectFiles }>()

const { locale } = useI18n()
const { download, remove, removeMany, createWithAi } = useProjectFileActions(
  () => props.project.id,
  props.files
)

/** Somebody else's project: its files are there to read, not to change. */
const owns = computed(() => ownsProject(props.project))
const query = ref('')
const picked = ref(new Set<number>())
const openId = ref<number | null>(null)
const dialogKind = ref<'link' | 'text' | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const rowMenu = ref<InstanceType<typeof ProjectMoveMenu> | null>(null)
const moveId = ref<number | null>(null)

const all = computed(() => props.files.files.value)
/** The rows hold still while the person is on the list. */
const steady = useSteadyRows(all)
const groups = computed(() => groupFiles(steady.rows.value, query.value, locale.value))
const names = computed(() => groupNames(all.value, locale.value))
const openFile = computed(() => all.value.find((f) => f.id === openId.value) ?? null)
const openAttachments = computed(() => all.value.filter((f) => f.parentId === openId.value))
const moveCurrent = computed(() => all.value.find((f) => f.id === moveId.value)?.group ?? null)
/** While a picked file is being deleted the bar waits, as that file's own row does. */
const pickedBusy = computed(() => [...picked.value].some((id) => props.files.busyIds.value.has(id)))

/** The head of each mail, for "from the mail of …" and the sent date on its attachments. */
const mails = computed(() => {
  const map = new Map<number, NonNullable<ProjectSourceItem['mail']>>()
  for (const file of all.value) {
    if (file.mail) map.set(file.id, file.mail)
  }
  return map
})

// "Undo" stands in a message over the list, so the pointer is on the rows when it is done.
watch(() => props.files.undone.value, steady.settle)

// A file that left the project leaves the selection and the preview too.
watch(all, (list) => {
  const ids = new Set(list.map((f) => f.id))
  const kept = [...picked.value].filter((id) => ids.has(id))
  if (kept.length !== picked.value.size) picked.value = new Set(kept)
  if (openId.value !== null && !ids.has(openId.value)) openId.value = null
})

function toggle(fileId: number): void {
  const next = new Set(picked.value)
  if (next.has(fileId)) next.delete(fileId)
  else next.add(fileId)
  picked.value = next
}

function onAdd(kind: NewFileKind): void {
  if (kind === 'upload') fileInput.value?.click()
  else dialogKind.value = kind
}

function onCreate(kind: CreateKind): void {
  void createWithAi(kind)
}

function onPicked(event: Event): void {
  const input = event.target as HTMLInputElement
  const selection = Array.from(input.files ?? [])
  input.value = ''
  void props.files.upload(selection)
}

function onAdded(result: AddSourcesResult): void {
  dialogKind.value = null
  props.files.add(result)
}

function openMove(fileId: number, button: HTMLElement | null): void {
  moveId.value = fileId
  rowMenu.value?.openAt(button)
}

async function moveOne(group: string | null): Promise<void> {
  if (moveId.value === null) return
  await props.files.move([moveId.value], group)
  steady.settle()
}

async function renameGroup(from: string, to: string): Promise<void> {
  await props.files.renameGroup(from, to)
  steady.settle()
}

async function moveSelected(group: string | null): Promise<void> {
  const ids = [...picked.value]
  picked.value = new Set()
  await props.files.move(ids, group)
  steady.settle()
}

// A deleted file leaves the selection through the watch above; one that stayed stays picked.
async function removeSelected(): Promise<void> {
  await removeMany([...picked.value])
  steady.settle()
}
</script>
