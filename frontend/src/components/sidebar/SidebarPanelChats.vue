<template>
  <div
    v-if="isGuest"
    class="flex flex-col gap-3 px-4 pt-2"
    data-testid="section-sidebar-chats-guest"
  >
    <p class="text-sm txt-secondary">{{ $t('guest.banner.subtitle') }}</p>
    <button
      type="button"
      class="btn-secondary w-full px-4 py-2.5 text-sm font-medium min-h-11"
      data-testid="btn-guest-tour"
      @click="startGuestTour"
    >
      {{ $t('tours.common.start') }}
    </button>
    <router-link
      :to="isSelfSignupOpen(configStore.auth) ? '/register' : '/login'"
      class="btn-primary w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium min-h-11"
      data-testid="btn-sidebar-v2-guest-signup"
    >
      {{ isSelfSignupOpen(configStore.auth) ? $t('guest.banner.signUp') : $t('auth.signIn') }}
    </router-link>
  </div>
  <div v-else data-testid="section-sidebar-chats" :data-chats-loading="chatsLoading">
    <div
      v-if="iamSharingEnabled && !archiveStore.viewingArchived"
      class="mt-4"
      data-testid="section-sidebar-incoming"
    >
      <div class="group/section relative">
        <button
          type="button"
          :class="sectionToggleClass"
          :aria-expanded="incomingExpanded"
          aria-controls="sidebar-incoming-list"
          data-testid="btn-sidebar-v2-incoming-toggle"
          :title="$t('iam.incoming.purpose')"
          @click="incomingExpanded = !incomingExpanded"
        >
          <InboxArrowDownIcon :class="sectionIconClass" aria-hidden="true" />
          <span class="truncate">{{ $t('iam.incoming.menu') }}</span>
          <span
            v-if="incomingStore.hasNew"
            class="text-[11px] font-semibold px-1.5 py-0.5 rounded-full bg-[var(--status-error-muted)] text-[var(--status-error-text)] tabular-nums"
            data-testid="text-sidebar-v2-incoming-count"
            >{{ incomingStore.unseenCount }}</span
          >
          <ChevronDownIcon :class="chevronClass(incomingExpanded)" aria-hidden="true" />
        </button>
        <router-link
          v-if="groupsEnabled"
          to="/groups"
          :class="sectionHoverLinkClass"
          data-testid="btn-sidebar-v2-incoming-groups"
          :title="$t('nav.myGroups')"
          :aria-label="$t('nav.myGroups')"
        >
          <UserGroupIcon class="w-4 h-4" aria-hidden="true" />
        </router-link>
      </div>
      <div v-show="incomingExpanded" id="sidebar-incoming-list" class="px-2">
        <p
          v-if="incomingChatList.length === 0"
          class="sidebar-empty-hint px-3 py-2 text-sm"
          data-testid="text-sidebar-v2-incoming-empty"
        >
          {{ $t('iam.incoming.emptyText') }}
        </p>
        <ChatHistoryList
          v-else
          :chats="incomingChatList"
          list-test-id="list-chat-v2-incoming"
          :active-chat-id="highlightedChatId"
          :title-of="displayTitle"
          :time-of="(chat) => formatTimestamp(chat.updatedAt || chat.createdAt)"
          :generating="isGenerating"
          :answer-ready="isAnswerReady"
          @select="selectChat"
          @share="shareChat"
          @rename="renameChat"
          @delete="deleteChat"
          @archive="archiveChat"
          @export="exportChat"
          @print="printChat"
          @pin="toggleChatPin"
        />
      </div>
    </div>

    <ProjectsSidebarSection v-if="!archiveStore.viewingArchived" />

    <div v-if="pinnedChats.length > 0" class="mt-5" data-testid="section-sidebar-pinned">
      <div class="group/section relative">
        <button
          type="button"
          :class="sectionToggleClass"
          :aria-expanded="pinnedExpanded"
          aria-controls="sidebar-pinned-list"
          data-testid="btn-sidebar-v2-pinned-toggle"
          @click="pinnedExpanded = !pinnedExpanded"
        >
          <Icon icon="ph:push-pin" :class="sectionIconClass" aria-hidden="true" />
          {{ $t('nav.pinned') }}
          <ChevronDownIcon :class="chevronClass(pinnedExpanded)" aria-hidden="true" />
        </button>
      </div>
      <div v-show="pinnedExpanded" id="sidebar-pinned-list" class="px-2">
        <ChatHistoryList
          :chats="pinnedChats"
          list-test-id="list-chat-v2-pinned"
          :allow-move="projectsStore.loaded && projectsStore.available"
          :project-name-of="projectNameOf"
          :active-chat-id="highlightedChatId"
          :title-of="displayTitle"
          :time-of="(chat) => formatTimestamp(chat.updatedAt || chat.createdAt)"
          :generating="isGenerating"
          :answer-ready="isAnswerReady"
          @select="selectChat"
          @share="shareChat"
          @rename="renameChat"
          @delete="deleteChat"
          @archive="archiveChat"
          @export="exportChat"
          @print="printChat"
          @pin="toggleChatPin"
          @move="openMoveDialog"
        />
      </div>
    </div>

    <div class="mt-5">
      <div class="group/section relative">
        <button
          type="button"
          :class="sectionToggleClass"
          :aria-expanded="chatsExpanded"
          aria-controls="sidebar-chat-list"
          data-testid="btn-sidebar-v2-chats-toggle"
          @click="chatsExpanded = !chatsExpanded"
        >
          <ClockIcon :class="sectionIconClass" aria-hidden="true" />
          {{ archiveStore.viewingArchived ? $t('chat.archivedFilter') : $t('nav.chatHistory') }}
          <ChevronDownIcon :class="chevronClass(chatsExpanded)" aria-hidden="true" />
        </button>
        <router-link
          v-if="!archiveStore.viewingArchived"
          to="/chats"
          :class="sectionHoverLinkClass"
          data-testid="btn-chat-v2-show-all"
          :title="$t('chat.showAll')"
          :aria-label="$t('chat.showAll')"
        >
          <ArrowUpRightIcon class="w-4 h-4" aria-hidden="true" />
        </router-link>
      </div>

      <div v-show="chatsExpanded" id="sidebar-chat-list" class="px-2">
        <ChatHistoryList
          :chats="unpinnedChats"
          :active-chat-id="highlightedChatId"
          :title-of="displayTitle"
          :time-of="(chat) => formatTimestamp(chat.updatedAt || chat.createdAt)"
          :generating="isGenerating"
          :answer-ready="isAnswerReady"
          :group-of="dateGroupLabel"
          :allow-move="projectsStore.loaded && projectsStore.available"
          :project-name-of="projectNameOf"
          @select="selectChat"
          @share="shareChat"
          @rename="renameChat"
          @delete="deleteChat"
          @archive="archiveChat"
          @export="exportChat"
          @print="printChat"
          @pin="toggleChatPin"
          @move="openMoveDialog"
        >
          <template #empty>
            <p
              v-if="archiveStore.viewingArchived && archiveStore.loadFailed"
              class="sidebar-empty-hint px-3 py-2 text-sm"
              data-testid="text-sidebar-v2-archived-error"
            >
              {{ $t('chat.archiveLoadFailed') }}
            </p>
            <p
              v-else-if="
                archiveStore.viewingArchived && !archiveStore.loading && pinnedChats.length === 0
              "
              class="sidebar-empty-hint px-3 py-2 text-sm"
              data-testid="text-sidebar-v2-archived-empty"
            >
              {{ $t('chat.archivedEmpty') }}
            </p>
            <p
              v-else-if="!archiveStore.viewingArchived && chatsReady && pinnedChats.length === 0"
              class="sidebar-empty-hint px-3 py-2 text-sm"
              data-testid="text-sidebar-v2-chats-empty"
            >
              {{ $t('nav.chatsEmpty') }}
            </p>
          </template>
        </ChatHistoryList>
      </div>
    </div>
    <ChatProjectPickerDialog
      :open="moveChatId !== null"
      :chat-id="moveChatId"
      @close="moveChatId = null"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import {
  ArrowUpRightIcon,
  ChevronDownIcon,
  ClockIcon,
  InboxArrowDownIcon,
  UserGroupIcon,
} from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import ChatHistoryList from './ChatHistoryList.vue'
import ProjectsSidebarSection from '@/components/projects/ProjectsSidebarSection.vue'
import { useProjectsStore } from '@/stores/projects'
import ChatProjectPickerDialog from '@/components/projects/ChatProjectPickerDialog.vue'
import { chatDateGroup } from './chatDateGroups'
import { listOverflows, scrollerGrewWithContent } from './chatHistoryPaging'
import { chatsPanelRefresh } from '@/composables/useNavSections'
import { useMidnightNow } from '@/composables/useMidnightNow'
import { useI18n } from 'vue-i18n'
import { useChatHistory, type HistoryChat } from '@/composables/useChatHistory'
import { requestChatPrint } from '@/composables/useChatPrint'
import { useChatArchiveStore } from '@/stores/chatArchive'
import { isIamGroupsEnabled } from '@/composables/useIamFeature'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { isSelfSignupOpen } from '@/utils/selfSignup'
import { useTour } from '@/composables/useTour'
import { GUEST_CHATS_TOUR_ID } from '@/tours'

const {
  iamSharingEnabled,
  pinnedChats,
  unpinnedChats,
  incomingChatList,
  displayTitle,
  formatTimestamp,
  isGenerating,
  isAnswerReady,
  selectChat,
  renameChat,
  toggleChatPin,
  deleteChat,
  archiveChat,
  exportChat,
  shareChat,
  chatsStore,
  incomingStore,
} = useChatHistory()
const archiveStore = useChatArchiveStore()

/** Opens the chat; the chat page loads all of it and prints it. */
function printChat(chatId: number): void {
  selectChat(chatId)
  requestChatPrint(chatId)
}

const CHATS_EXPANDED_KEY = 'sidebar-chats-expanded'
const PINNED_EXPANDED_KEY = 'sidebar-pinned-expanded'
const INCOMING_EXPANDED_KEY = 'sidebar-incoming-expanded'

const readExpanded = (key: string): boolean => {
  try {
    return localStorage.getItem(key) !== 'false'
  } catch {
    return true
  }
}

const rememberExpanded = (key: string, open: boolean) => {
  try {
    localStorage.setItem(key, String(open))
  } catch {
    // Private mode can block storage. The section still toggles for this visit.
  }
}

const props = withDefaults(defineProps<{ chatHighlighted?: boolean }>(), { chatHighlighted: true })

/** The open chat is only marked while the chat itself is on screen, not on a project page. */
const highlightedChatId = computed(() => (props.chatHighlighted ? chatsStore.activeChatId : null))

const projectNameOf = (chat: { id: number }): string | undefined =>
  projectsStore.available ? projectsStore.projectOfChat(chat.id)?.name : undefined

const sectionToggleClass =
  'sidebar-section-label mb-0.5 flex w-full items-center gap-1.5 bg-transparent px-4 py-1 text-left text-[15px] font-semibold hover:bg-transparent focus:bg-transparent focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--brand)]'

const sectionIconClass = 'h-4 w-4 flex-shrink-0 txt-secondary'

const sectionChevronBase =
  'h-3.5 w-3.5 flex-shrink-0 transition-[opacity,rotate] duration-200 ease-out motion-reduce:transition-none'

/**
 * An open section shows its chevron on hover only. A folded one always shows
 * it, pointing right, or the heading would look like an empty list.
 */
const chevronClass = (expanded: boolean): string =>
  expanded
    ? `${sectionChevronBase} opacity-0 group-hover/section:opacity-100 group-focus-visible/section:opacity-100`
    : `${sectionChevronBase} -rotate-90 opacity-100`

const sectionSideLinkClass =
  'absolute right-3 top-1/2 z-10 inline-flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-md txt-secondary transition-opacity hover:text-[var(--txt-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]'

const sectionHoverLinkClass =
  sectionSideLinkClass +
  ' pointer-events-none opacity-0 focus-visible:pointer-events-auto focus-visible:opacity-100 group-hover/section:pointer-events-auto group-hover/section:opacity-100'

const groupsEnabled = computed(() => isIamGroupsEnabled())

const { t } = useI18n()
/**
 * One "now" per list change, so every row is bucketed against the same day —
 * and a fresh one at midnight, so the headings cannot go stale while the
 * sidebar stays mounted overnight.
 */
const midnightNow = useMidnightNow()
const dateGroupLabels = computed(() => {
  const now = midnightNow.value
  return new Map(
    unpinnedChats.value.map((chat) => [
      chat.id,
      t(`chat.browser.${chatDateGroup(chat.updatedAt || chat.createdAt, now)}`),
    ])
  )
})
const dateGroupLabel = (chat: HistoryChat): string | null =>
  dateGroupLabels.value.get(chat.id) ?? null

const authStore = useAuthStore()
const configStore = useConfigStore()
const { startTour } = useTour()
const isGuest = computed(() => !authStore.isAuthenticated)

function startGuestTour(): void {
  startTour(GUEST_CHATS_TOUR_ID)
}

const projectsStore = useProjectsStore()
const moveChatId = ref<number | null>(null)
const openMoveDialog = (chatId: number) => {
  moveChatId.value = chatId
}

const chatsExpanded = ref(readExpanded(CHATS_EXPANDED_KEY))
const pinnedExpanded = ref(readExpanded(PINNED_EXPANDED_KEY))
const incomingExpanded = ref(readExpanded(INCOMING_EXPANDED_KEY))
const chatsReady = ref(false)
let filling = false

const chatsLoading = computed(() => {
  if (archiveStore.viewingArchived) return archiveStore.loading ? 'true' : 'false'
  return !chatsReady.value || chatsStore.loading ? 'true' : 'false'
})

watch(chatsExpanded, (open) => {
  rememberExpanded(CHATS_EXPANDED_KEY, open)
  if (open) void nextTick(() => fillUntilScrollable())
})
watch(pinnedExpanded, (open) => rememberExpanded(PINNED_EXPANDED_KEY, open))
watch(incomingExpanded, (open) => rememberExpanded(INCOMING_EXPANDED_KEY, open))

const scrollRoot = (): HTMLElement | null => {
  const root = document.querySelector('[data-testid="section-sidebar-scroll"]')
  return root instanceof HTMLElement ? root : null
}

/**
 * If the loaded page does not fill the menu, ask for the next page. Stop once
 * the list can scroll, or if the pane grows with the rows (it is not a real
 * scrollport, and continuing would download every chat).
 *
 * Progress tracks the server offset, not the visible row count: a fetched
 * page of only pinned, empty, or widget-session chats adds no visible rows,
 * but the older valid chats are still waiting on later pages.
 */
const paging = () =>
  archiveStore.viewingArchived
    ? {
        hasMore: archiveStore.hasMore,
        loading: archiveStore.loading,
        offset: archiveStore.offset,
        load: () => archiveStore.loadArchivedChats(false),
      }
    : {
        hasMore: chatsStore.railHasMore,
        loading: chatsStore.railLoading,
        offset: chatsStore.railOffset,
        load: () => chatsStore.loadRailChats(false),
      }

const fillUntilScrollable = async () => {
  const page = paging()
  if (filling || !chatsExpanded.value || !page.hasMore || page.loading) return
  const root = scrollRoot()
  if (!root || root.clientHeight === 0) return
  if (listOverflows(root.clientHeight, root.scrollHeight)) return
  const before = { clientHeight: root.clientHeight, scrollHeight: root.scrollHeight }
  const beforeOffset = page.offset
  filling = true
  try {
    await page.load()
  } finally {
    filling = false
  }
  await nextTick()
  const next = scrollRoot()
  if (!next || scrollerGrewWithContent(before, next)) return
  if (paging().offset === beforeOffset) return
  await fillUntilScrollable()
}

/** One more page from the server. Further pages wait for the next scroll. */
const showMoreChats = () => {
  if (!chatsExpanded.value) return
  return paging().load()
}

watch(
  () => unpinnedChats.value.length,
  () => {
    if (chatsReady.value) void nextTick(() => fillUntilScrollable())
  }
)

defineExpose({ showMoreChats })

const refreshChats = async () => {
  // The chats store sends signed-out callers to the login page.
  if (isGuest.value) return
  chatsReady.value = false
  // Incoming has its own section and fails closed; a slow share lookup must
  // not hold the user's own list in its loading state.
  void incomingStore.load()
  try {
    if (archiveStore.viewingArchived) await archiveStore.loadArchivedChats(true)
    else await chatsStore.loadRailChats(true)
  } finally {
    chatsReady.value = true
    void nextTick(() => fillUntilScrollable())
  }
}

watch(chatsPanelRefresh, () => {
  void refreshChats()
})

watch(isGuest, (guest) => {
  if (!guest) void refreshChats()
})

onMounted(() => {
  void refreshChats()
})
</script>

<style scoped>
/* Empty hint is the darkest ink. Section labels sit between it and the
   lighter chat titles (#3b4353 / #cdd1da). Both stay above WCAG AA on the
   list column. */
.sidebar-empty-hint {
  color: #293141;
}

.sidebar-section-label {
  color: #2d3545;
}

.dark .sidebar-empty-hint {
  color: #a7afbe;
}

.dark .sidebar-section-label {
  color: #b0b7c4;
}
</style>
