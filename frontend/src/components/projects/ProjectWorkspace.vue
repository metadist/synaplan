<template>
  <div
    ref="root"
    class="flex h-full min-h-0 bg-chat"
    :class="wide ? 'flex-row' : 'flex-col'"
    :data-layout="wide ? 'panes' : 'column'"
    data-testid="page-project"
  >
    <!-- One chat pane per project: another project starts its own chat. -->
    <ProjectChatPane
      v-show="chatShown"
      :key="project.id"
      ref="chatPane"
      :project-id="project.id"
      :class="wide ? (tabsShown ? 'flex-none' : 'flex-1') : 'order-2 flex-1'"
      :style="wide && tabsShown ? { width: `${chatPercent}%` } : {}"
      @turn="readFiles"
    >
      <template v-if="wide" #actions>
        <button
          type="button"
          class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
          :aria-label="tabsLabel"
          :title="tabsLabel"
          :aria-pressed="!tabsShown"
          data-testid="btn-project-toggle-tabs"
          @click="layout.toggle('tabs')"
        >
          <component
            :is="tabsShown ? ChevronDoubleRightIcon : ChevronDoubleLeftIcon"
            class="h-5 w-5"
            aria-hidden="true"
          />
        </button>
      </template>
    </ProjectChatPane>

    <ProjectPaneDivider
      v-if="wide && chatShown && tabsShown"
      :percent="chatPercent"
      :min="minPercent"
      @move="dragTo"
      @step="stepBy"
      @edge="(edge) => layout.setChatWidth(edge === 'min' ? minPercent : CHAT_WIDTH_MAX)"
    />

    <section
      v-show="tabsShown"
      class="relative min-w-0 scroll-thin"
      :class="tabsClass"
      :aria-label="$t('projects.panes.tabs')"
      data-testid="section-project-tabs"
      v-on="drop.handlers"
    >
      <ProjectDropOverlay v-if="drop.dragging.value" :name="project.name" />
      <div
        class="mx-auto w-full max-w-4xl px-3 sm:px-4 md:px-6"
        :class="[wide ? 'pt-4' : 'pt-2', { 'pb-4': !chatTab }]"
      >
        <!-- One column leaves the room to the chat: the head is tighter there. -->
        <ProjectHeader :project="project" :class="{ '!mb-2': !wide }">
          <template v-if="wide" #actions>
            <button
              type="button"
              class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
              :aria-label="chatLabel"
              :title="chatLabel"
              :aria-pressed="!chatShown"
              data-testid="btn-project-toggle-chat"
              @click="layout.toggle('chat')"
            >
              <component
                :is="chatShown ? ChevronDoubleLeftIcon : ChevronDoubleRightIcon"
                class="h-5 w-5"
                aria-hidden="true"
              />
            </button>
          </template>
        </ProjectHeader>

        <TabNav
          :model-value="tab"
          :tabs="tabs"
          :aria-label="project.name"
          testid="tabs-project"
          @update:model-value="pick"
        />

        <div v-show="!chatTab" class="mt-4">
          <ProjectOverviewTab
            v-if="tab === 'overview'"
            :board="board"
            :currency="project.currency"
            :status="status"
            :files="boardFiles"
            @open="openFrom"
            @open-file="showFile"
          />
          <ProjectBoardTab
            v-else-if="tab === 'tasks'"
            kind="task"
            :board="board"
            :quick="quick"
            @open-file="showFile"
          />
          <ProjectBoardTab
            v-else-if="tab === 'calendar'"
            kind="date"
            :board="board"
            :quick="quick"
            @open-file="showFile"
          />
          <ProjectFilesTab v-if="tab === 'files'" :project="project" :files="files" />
          <!-- Stays mounted so an unsaved draft survives a tab switch. -->
          <ProjectAiTab
            v-show="tab === 'ai'"
            :project="project"
            :board="board"
            @open-chat="showChat"
            @open-file="showFile"
          />
        </div>
      </div>
    </section>
    <ProjectFilePreview
      :file="sourceFile.file.value"
      :attachments="sourceFile.attachments.value"
      @close="sourceFile.close"
      @open="showFile"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDoubleLeftIcon, ChevronDoubleRightIcon } from '@heroicons/vue/24/outline'
import TabNav, { type TabNavItem } from '@/components/TabNav.vue'
import ProjectAiTab from './ProjectAiTab.vue'
import ProjectBoardTab from './ProjectBoardTab.vue'
import ProjectChatPane from './ProjectChatPane.vue'
import ProjectDropOverlay from './ProjectDropOverlay.vue'
import ProjectFilePreview from './ProjectFilePreview.vue'
import ProjectFilesTab from './ProjectFilesTab.vue'
import ProjectHeader from './ProjectHeader.vue'
import ProjectOverviewTab from './ProjectOverviewTab.vue'
import ProjectPaneDivider from './ProjectPaneDivider.vue'
import { usePageDrop, type PageDrop } from '@/composables/usePageDrop'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { useProjectBoardFiles } from '@/composables/useProjectBoardFiles'
import { useProjectItems } from '@/composables/useProjectItems'
import { useProjectQuickAdd } from '@/composables/useProjectQuickAdd'
import { useProjectSourceFile } from '@/composables/useProjectSourceFile'
import { useProjectStatus } from '@/composables/useProjectStatus'
import { useProjectWorkspaceTab } from '@/composables/useProjectWorkspaceTab'
import {
  CHAT_WIDTH_MAX,
  CHAT_WIDTH_MIN,
  CHAT_WIDTH_STEP,
  useProjectLayout,
} from '@/composables/useProjectLayout'
import type { ProjectItem } from '@/services/api/projectsApi'

/**
 * A project page in two panes: the chat on the left, the project's tabs on
 * the right, a divider between them, and either side can be hidden. Where
 * the page is too narrow for both, it is one column and the chat is the
 * first tab.
 */
const props = defineProps<{ project: ProjectItem; files: ProjectFiles }>()
const emit = defineEmits<{ dropped: [drop: PageDrop] }>()

/** Below this width of the page the two panes do not fit. */
const PANES_MIN_WIDTH = 800
/** The chat is never narrower than this many pixels beside the tabs. */
const CHAT_MIN_WIDTH = 420

const { t, locale } = useI18n()
const layout = useProjectLayout()
/** The board's items, for the Tasks and Calendar tabs and the count on the tab. */
const projectId = toRef(() => props.project.id)
const board = useProjectItems(projectId)
/** The written status on top of the Overview; it outlives a change of the tab. */
const status = useProjectStatus(projectId, board, locale)
/** The files the board has yet to read; asking has it read them. */
const boardFiles = useProjectBoardFiles(projectId, props.files, board)
/** The lines to add a task or a date: what is typed there survives a change of the tab. */
const quick = useProjectQuickAdd(projectId, board.add)

/** The file an item was read from, opened from the item. */
const sourceFile = useProjectSourceFile(projectId, props.files, () => void board.load())
const showFile = sourceFile.open

const root = ref<HTMLElement | null>(null)
const chatPane = ref<InstanceType<typeof ProjectChatPane> | null>(null)
const wide = ref(true)
const pageWidth = ref(0)
const { tab, pick, fitted } = useProjectWorkspaceTab(projectId, board, wide)

/** The narrowest chat, as a share of this page: its smallest share, or its smallest width. */
const minPercent = computed(() => {
  if (pageWidth.value === 0) return CHAT_WIDTH_MIN
  const share = Math.ceil((CHAT_MIN_WIDTH / pageWidth.value) * 100)
  return Math.min(CHAT_WIDTH_MAX, Math.max(CHAT_WIDTH_MIN, share))
})
/** The chat's share on screen: what the person chose, held at the narrowest chat. */
const chatPercent = computed(() => Math.max(layout.chatWidth.value, minPercent.value))

const chatTab = computed(() => !wide.value && tab.value === 'chat')
const chatShown = computed(() => (wide.value ? layout.hidden.value !== 'chat' : chatTab.value))
const tabsShown = computed(() => !wide.value || layout.hidden.value !== 'tabs')
const tabsClass = computed(() => {
  if (wide.value) return 'flex-1 overflow-y-auto'
  return chatTab.value ? 'order-1 flex-none' : 'order-1 flex-1 overflow-y-auto'
})
const tabsLabel = computed(() =>
  t(tabsShown.value ? 'projects.panes.hideTabs' : 'projects.panes.showTabs')
)
const chatLabel = computed(() =>
  t(chatShown.value ? 'projects.panes.hideChat' : 'projects.panes.showChat')
)

const tabs = computed<TabNavItem[]>(() => [
  ...(wide.value
    ? []
    : [{ id: 'chat', label: t('projects.tabs.chat'), testid: 'tab-project-chat' }]),
  { id: 'overview', label: t('projects.tabs.overview'), testid: 'tab-project-overview' },
  {
    id: 'tasks',
    label: t('projects.tabs.tasks'),
    testid: 'tab-project-tasks',
    badge: board.openTasks.value,
  },
  { id: 'calendar', label: t('projects.tabs.calendar'), testid: 'tab-project-calendar' },
  {
    id: 'files',
    label: t('projects.tabs.files'),
    testid: 'tab-project-files',
    badge: props.files.count.value,
  },
  { id: 'ai', label: t('projects.tabs.ai'), testid: 'tab-project-ai' },
])

/** Whatever is dropped on the project's side goes to its files; the chat keeps its own drop. */
const drop = usePageDrop((dropped) => {
  pick('files')
  emit('dropped', dropped)
})

/** From the Overview to a tab: the keyboard goes along, to the tab, to its line or to one item. */
async function openFrom(
  id: 'tasks' | 'calendar',
  focus: 'tab' | 'line' | 'item',
  itemId?: string
): Promise<void> {
  pick(id)
  await nextTick()
  const first = (target: string): HTMLElement | undefined => {
    const found = [...(root.value?.querySelectorAll<HTMLElement>(target) ?? [])]
    return found.find((el) => el.offsetParent !== null) ?? found[0]
  }
  // An item that is not in the tab's list leaves the keyboard on the tab.
  const row = focus === 'item' ? `[data-testid="item-project-board-${itemId}"]` : null
  const inRow = row ? first(`${row} input, ${row} button`) : undefined
  inRow?.scrollIntoView?.({ block: 'nearest' })
  const target =
    focus === 'line' ? '[data-testid="input-project-quick"]' : `[data-testid="tab-project-${id}"]`
  ;(inRow ?? first(target))?.focus()
}

/** The chat a note was said in: on screen, also where the chat side was hidden. */
function showChat(chatId: number): void {
  if (!wide.value) pick('chat')
  else if (!chatShown.value) layout.toggle('chat')
  chatPane.value?.open(chatId)
}

/** One arrow key: a step from where the divider stands, never under the narrowest chat. */
function stepBy(direction: -1 | 1): void {
  layout.setChatWidth(Math.max(minPercent.value, chatPercent.value + direction * CHAT_WIDTH_STEP))
}

/** A file given to the chat becomes a file of the project: the list beside it is read again. */
function readFiles(): void {
  void props.files.load()
}

function dragTo(clientX: number): void {
  const box = root.value?.getBoundingClientRect()
  if (!box || box.width === 0) return
  layout.setChatWidth(Math.max(minPercent.value, ((clientX - box.left) / box.width) * 100))
}

/** Two panes have no chat tab; one column lands in the chat unless a tab was asked for. */
function fit(width: number, first: boolean): void {
  pageWidth.value = width
  wide.value = width >= PANES_MIN_WIDTH
  fitted(first)
}

let observer: ResizeObserver | null = null

onMounted(() => {
  const el = root.value
  if (!el || typeof ResizeObserver === 'undefined') return
  if (el.clientWidth > 0) fit(el.clientWidth, true)
  observer = new ResizeObserver(([entry]) => {
    if (entry && entry.contentRect.width > 0) fit(entry.contentRect.width, false)
  })
  observer.observe(el)
})

onBeforeUnmount(() => observer?.disconnect())
</script>
