<template>
  <MainLayout>
    <div
      class="relative flex h-full flex-col overflow-y-auto bg-chat px-3 py-4 sm:p-4 md:p-8 scroll-thin"
      data-testid="page-project"
      v-on="drop.handlers"
    >
      <ProjectDropOverlay v-if="drop.dragging.value && project" :name="project.name" />
      <div class="mx-auto w-full max-w-4xl">
        <p
          v-if="!store.available"
          class="rounded-xl surface-card px-4 py-8 text-center text-sm txt-secondary"
          data-testid="text-project-unavailable"
        >
          {{ $t('projects.unavailable') }}
        </p>
        <p
          v-else-if="notFound"
          class="rounded-xl surface-card px-4 py-8 text-center text-sm txt-secondary"
          data-testid="text-project-not-found"
        >
          {{ $t('projects.notFound') }}
        </p>
        <p
          v-else-if="loadFailed"
          class="rounded-xl surface-card px-4 py-8 text-center text-sm text-red-600 dark:text-red-400"
          role="alert"
        >
          {{ $t('projects.loadFailed') }}
        </p>

        <template v-else-if="project">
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
                :title="$t('projects.rename')"
                data-testid="text-project-name"
                @dblclick="startRename"
              >
                {{ project.name }}
              </h1>
            </div>
            <div class="flex flex-shrink-0 items-center gap-1">
              <button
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
                type="button"
                class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
                :aria-label="$t('projects.delete')"
                :title="$t('projects.delete')"
                data-testid="btn-project-delete"
                @click="deleteProject"
              >
                <TrashIcon class="h-5 w-5" aria-hidden="true" />
              </button>
            </div>
          </header>

          <TabNav v-model="tab" :tabs="tabs" :aria-label="project.name" testid="tabs-project" />

          <div class="mt-4">
            <ProjectChatsTab v-if="tab === 'chats'" :project-id="project.id" />
            <ProjectFilesTab v-else-if="tab === 'files'" :project="project" :files="files" />
            <!-- Stays mounted so an unsaved draft survives a tab switch. -->
            <ProjectInstructionsTab v-show="tab === 'ai'" :project="project" />
          </div>
        </template>

        <p v-else class="text-sm txt-secondary" role="status">{{ $t('common.loading') }}</p>
      </div>
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { PencilSquareIcon, TrashIcon } from '@heroicons/vue/24/outline'
import MainLayout from '@/components/MainLayout.vue'
import TabNav, { type TabNavItem } from '@/components/TabNav.vue'
import ProjectChatsTab from '@/components/projects/ProjectChatsTab.vue'
import ProjectDropOverlay from '@/components/projects/ProjectDropOverlay.vue'
import ProjectFilesTab from '@/components/projects/ProjectFilesTab.vue'
import ProjectInstructionsTab from '@/components/projects/ProjectInstructionsTab.vue'
import { useProjectsStore } from '@/stores/projects'
import { useProjectChatsStore } from '@/stores/projectChats'
import { projectsApi } from '@/services/api/projectsApi'
import { ApiError } from '@/services/api/httpClient'
import { featureNotConfigured } from '@/services/api/featureNotConfigured'
import { useProjectActions } from '@/composables/useProjectActions'
import { useNotification } from '@/composables/useNotification'
import { usePageDrop } from '@/composables/usePageDrop'
import { useProjectFiles } from '@/composables/useProjectFiles'

type TabId = 'chats' | 'files' | 'ai'

const { t } = useI18n()
const route = useRoute()
const store = useProjectsStore()
const chats = useProjectChatsStore()
const actions = useProjectActions()
const { error: showError, warning: showWarning } = useNotification()

const tab = ref<TabId>('chats')
const notFound = ref(false)
const loadFailed = ref(false)
const renaming = ref(false)
const nameDraft = ref('')
const nameInput = ref<HTMLInputElement | null>(null)

const projectId = computed(() => String(route.params.id ?? ''))
const project = computed(() => store.projectById(projectId.value))
const files = useProjectFiles(projectId)

const tabs = computed<TabNavItem[]>(() => [
  {
    id: 'chats',
    label: t('projects.tabs.chats'),
    testid: 'tab-project-chats',
    badge: chats.chatsOf(projectId.value).length,
  },
  {
    id: 'files',
    label: t('projects.tabs.files'),
    testid: 'tab-project-files',
    badge: files.count.value,
  },
  { id: 'ai', label: t('projects.tabs.ai'), testid: 'tab-project-ai' },
])

/** Whatever is dropped anywhere on the page goes to the project's files. */
const drop = usePageDrop(
  (dropped) => {
    tab.value = 'files'
    if (dropped.folders > 0) showWarning(t('projects.files.dropFolder'))
    else if (dropped.files.length === 0) files.dropWithoutFile.value = true
    void files.upload(dropped.files)
  },
  () => project.value !== undefined
)

/** A project without a chat opens on Files: that is where a new one is filled. */
function openingTab(): TabId {
  return chats.chatsOf(projectId.value).length === 0 ? 'files' : 'chats'
}

async function load(): Promise<void> {
  notFound.value = false
  loadFailed.value = false
  await store.loadOnce()
  tab.value = openingTab()
  if (!store.available || store.projectById(projectId.value)) return
  try {
    await projectsApi.get(projectId.value)
    await store.load()
    if (!store.projectById(projectId.value)) loadFailed.value = true
  } catch (error) {
    if (featureNotConfigured(error)) {
      store.available = false
    } else if (error instanceof ApiError && (error.status === 404 || error.status === 422)) {
      notFound.value = true
    } else {
      loadFailed.value = true
    }
  }
}

watch(projectId, () => void load(), { immediate: true })

async function startRename(): Promise<void> {
  nameDraft.value = project.value?.name ?? ''
  renaming.value = true
  await nextTick()
  nameInput.value?.focus()
  nameInput.value?.select()
}

async function saveName(): Promise<void> {
  if (!renaming.value) return
  renaming.value = false
  const name = nameDraft.value.trim()
  if (!project.value || name === '' || name === project.value.name) return
  try {
    await store.update(project.value.id, { name })
  } catch {
    showError(t('projects.renameFailed'))
  }
}

function deleteProject(): Promise<void> {
  return project.value ? actions.deleteProject(project.value) : Promise.resolve()
}
</script>
