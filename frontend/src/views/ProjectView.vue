<template>
  <MainLayout>
    <ProjectWorkspace
      v-if="project && board.onIn(project)"
      ref="workspace"
      :project="project"
      :files="files"
      @dropped="takeDrop"
    />
    <div
      v-else
      ref="page"
      class="relative flex h-full flex-col overflow-y-auto bg-chat px-3 py-4 sm:p-4 md:p-8 scroll-thin"
      data-testid="page-project"
      v-on="drop.handlers"
    >
      <ProjectDropOverlay v-if="drop.dragging.value && project" :name="project.name" />
      <div class="mx-auto w-full max-w-4xl">
        <ProjectLostPanel v-if="lostName !== null" :name="lostName" :typed="typed" />
        <p
          v-else-if="!store.available"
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
          <ProjectHeader :project="project" class="!mb-2" />
          <ProjectSearch
            :project-id="project.id"
            @open-chat="openChat"
            @open-file="sourceFile.open"
          />

          <TabNav
            v-model="tab"
            :tabs="tabs"
            :aria-label="project.name"
            testid="tabs-project"
            :class="{ 'tab-nav-fit': hasPeopleTab(project) }"
          />

          <div class="mt-4">
            <ProjectChatsTab v-if="tab === 'chats'" :project-id="project.id" />
            <ProjectFilesTab v-else-if="tab === 'files'" :project="project" :files="files" />
            <ProjectPeopleTab v-else-if="tab === 'people'" :project="project" />
            <!-- Stays mounted so an unsaved draft survives a tab switch. -->
            <div v-show="tab === 'ai'" class="space-y-4">
              <ProjectMemoryRule />
              <ProjectInstructionsTab :project="project" />
            </div>
          </div>
        </template>

        <p v-else class="text-sm txt-secondary" role="status">{{ $t('common.loading') }}</p>
      </div>
      <ProjectFilePreview
        :file="sourceFile.file.value"
        :attachments="sourceFile.attachments.value"
        @close="sourceFile.close"
        @open="sourceFile.open"
      />
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { openingProjectTab, type ProjectTabId } from '@/utils/projectLinks'
import MainLayout from '@/components/MainLayout.vue'
import TabNav, { type TabNavItem } from '@/components/TabNav.vue'
import ProjectChatsTab from '@/components/projects/ProjectChatsTab.vue'
import ProjectDropOverlay from '@/components/projects/ProjectDropOverlay.vue'
import ProjectFilePreview from '@/components/projects/ProjectFilePreview.vue'
import ProjectFilesTab from '@/components/projects/ProjectFilesTab.vue'
import ProjectHeader from '@/components/projects/ProjectHeader.vue'
import ProjectInstructionsTab from '@/components/projects/ProjectInstructionsTab.vue'
import ProjectLostPanel from '@/components/projects/ProjectLostPanel.vue'
import ProjectMemoryRule from '@/components/projects/ProjectMemoryRule.vue'
import ProjectPeopleTab from '@/components/projects/ProjectPeopleTab.vue'
import ProjectSearch from '@/components/projects/ProjectSearch.vue'
import ProjectWorkspace from '@/components/projects/ProjectWorkspace.vue'
import { useProjectsStore } from '@/stores/projects'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'
import { projectsApi } from '@/services/api/projectsApi'
import { ApiError } from '@/services/api/httpClient'
import { featureNotConfigured } from '@/services/api/featureNotConfigured'
import { useNotification } from '@/composables/useNotification'
import { usePageDrop, type PageDrop } from '@/composables/usePageDrop'
import { useProjectFiles } from '@/composables/useProjectFiles'
import { useProjectPresence } from '@/composables/useProjectPresence'
import { useProjectSourceFile } from '@/composables/useProjectSourceFile'
import { openMessageLocation } from '@/composables/useScrollToMessage'
import { addsFiles, hasPeopleTab } from '@/utils/projectAccess'

type TabId = ProjectTabId

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const store = useProjectsStore()
const chats = useProjectChatsStore()
/** With the board on, the page is the chat beside the project's tabs. */
const board = useProjectBoardSwitch()
const { warning: showWarning } = useNotification()

const tab = ref<TabId>('chats')
const notFound = ref(false)
const loadFailed = ref(false)

const projectId = computed(() => String(route.params.id ?? ''))
const project = computed(() => store.projectById(projectId.value))
/** The page of a project without a board, and the one with it. */
const page = ref<HTMLElement | null>(null)
const workspace = ref<InstanceType<typeof ProjectWorkspace> | null>(null)
const { lostName, typed } = useProjectPresence(
  projectId,
  computed(() => page.value ?? (workspace.value?.$el as HTMLElement | undefined) ?? null)
)
const people = computed(() => project.value !== undefined && hasPeopleTab(project.value))
const files = useProjectFiles(projectId)
/** A file the search found, shown over the tab the person is on. */
const sourceFile = useProjectSourceFile(projectId, files, () => undefined)

/** Without the board a project's chats open on the chat page. */
function openChat(chatId: number, messageId?: number): void {
  void router.push(
    messageId === undefined
      ? { path: '/', query: { chat: String(chatId) } }
      : openMessageLocation(chatId, messageId)
  )
}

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
  ...(people.value
    ? [{ id: 'people', label: t('projects.tabs.people'), testid: 'tab-project-people' }]
    : []),
])

/** What was dropped becomes files of the project; a folder or an empty drop is said. */
function takeDrop(dropped: PageDrop): void {
  if (dropped.folders > 0) showWarning(t('projects.files.dropFolder'))
  else if (dropped.files.length === 0) files.dropWithoutFile.value = true
  void files.upload(dropped.files)
}

/** Whatever is dropped anywhere on the page goes to the project's files. */
const drop = usePageDrop(
  (dropped) => {
    tab.value = 'files'
    takeDrop(dropped)
  },
  () => project.value !== undefined && addsFiles(project.value)
)

function openingTab(): TabId {
  return openingProjectTab(
    route.query.tab,
    chats.chatsOf(projectId.value).length,
    // A project that is still to be read may have the tab: the watch below knows then.
    project.value === undefined || people.value
  )
}

// Sharing was switched off: there are no people to show any more.
watch(people, (shown) => {
  if (!shown && project.value && tab.value === 'people') tab.value = openingTab()
})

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
</script>
