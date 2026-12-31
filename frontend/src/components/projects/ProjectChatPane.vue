<template>
  <section
    ref="pane"
    class="flex min-h-0 min-w-0 flex-col bg-chat focus:outline-none"
    :aria-label="$t('projects.panes.chat')"
    tabindex="-1"
    data-testid="section-project-chat"
  >
    <header
      class="flex h-12 flex-shrink-0 items-center gap-2 border-b border-light-border/30 px-2 dark:border-dark-border/20"
    >
      <div class="min-w-0 flex-1">
        <ProjectChatSwitcher
          :project-id="projectId"
          :active-id="boot.ready.value && !newChat.starting.value ? chats.activeChatId : null"
          @pick="open"
          @new="startNew"
        />
      </div>
      <ProjectChatShare
        :project-id="projectId"
        :active-id="boot.ready.value && !newChat.starting.value ? chats.activeChatId : null"
        @changed="emit('turn')"
      />
      <slot name="actions" />
    </header>

    <ChatArea
      v-if="boot.ready.value"
      ref="chatArea"
      class="flex-1"
      :loads="loads"
      :pinned="pinned"
      :opening="newChat.starting.value"
      @sent="readChats"
    >
      <template #chrome>
        <!-- Always there: a screen reader says a line that appears in it. -->
        <div class="pointer-events-none absolute inset-x-0 top-0 z-30" role="status">
          <p
            v-if="newChat.starting.value"
            class="px-4 py-8 text-center text-sm txt-secondary"
            data-testid="text-project-chat-creating"
          >
            {{ $t('projects.chats.creating') }}
          </p>
        </div>
      </template>
    </ChatArea>
    <p
      v-else-if="boot.failed.value"
      class="px-4 py-8 text-center text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-project-chat-failed"
    >
      {{ $t('projects.panes.chatFailed') }}
    </p>
    <p v-else class="px-4 py-8 text-center text-sm txt-secondary" role="status">
      {{ newChat.starting.value ? $t('projects.chats.creating') : $t('common.loading') }}
    </p>
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import ChatArea from '@/components/chat/ChatArea.vue'
import ProjectChatShare from './ProjectChatShare.vue'
import ProjectChatSwitcher from './ProjectChatSwitcher.vue'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import { useChatWindowEvents } from '@/composables/useChatWindowEvents'
import { hasComposerDraft, moveComposerDraft } from '@/composables/useComposerDrafts'
import { useFirstRunSetup } from '@/composables/useFirstRunSetup'
import { useNotification } from '@/composables/useNotification'
import { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import { useProjectChatBoot } from '@/composables/useProjectChatBoot'
import { useProjectNewChat } from '@/composables/useProjectNewChat'
import { parsePositiveQueryId } from '@/composables/useScrollToMessage'
import { titlesReadAfterRun } from '@/services/chat/titleAfterRun'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { isSharedProject } from '@/utils/projectAccess'

/**
 * The chat side of a project page: the chat's title with the project's
 * other chats behind it, and the chat itself. The page mounts one of these
 * per project.
 */
const props = defineProps<{ projectId: string }>()

const emit = defineEmits<{
  /** A message was sent, its answer is written, or the chat was shared: what the project shows may have changed. */
  turn: []
}>()

const route = useRoute()
const router = useRouter()
const chats = useChatsStore()
const history = useHistoryStore()
const projectChats = useProjectChatsStore()
const projects = useProjectsStore()
const notify = useNotification()
const { t } = useI18n()
const { goToProviderSetup } = useFirstRunSetup()

const pane = ref<HTMLElement | null>(null)
const chatArea = ref<InstanceType<typeof ChatArea> | null>(null)
/** Asked for before the chat was ready. */
let asked: { chatId: number; messageId: number } | null = null
const loads = createChatHistoryLoads()
const pinned = usePinnedAssistantThread(loads.skip)

let unmounted = false
/** The chat that went away under the person: what stood unsent in it goes to the next one. */
let closedChat: number | null = null
/** Every chat that went away on this page. */
const closedChats = new Set<number>()
let booted: Promise<void> = Promise.resolve()
const boot = useProjectChatBoot({
  projectId: () => props.projectId,
  askedChat: () => route.query.chat,
  loads,
  markBootstrapped: pinned.markBootstrapped,
  isUnmounted: () => unmounted,
  beforeShown: (chatId) => {
    if (closedChat !== null) moveComposerDraft(closedChat, chatId)
    closedChat = null
  },
})

const windowEvents = useChatWindowEvents({
  onOpenMemory: (event) => chatArea.value?.onOpenMemory(event),
  onMessageReference: (event) => chatArea.value?.onMessageReference(event),
  openProviderSetup: () => void goToProviderSetup(),
  retryConversationAccess: () => void chatArea.value?.retryConversationAccess(),
})

/** The address names the chat on screen, so a reload opens it again. */
function nameInAddress(chatId: number): void {
  void router.replace({ query: { ...route.query, chat: String(chatId) } })
}

/** The chat area loads the history of the chat that becomes active. */
function show(chatId: number): void {
  chats.setActiveChat(chatId)
  nameInAddress(chatId)
}

/**
 * A chat that was closed is not tried again. While its unsent text looks for
 * a place, neither is one that holds unsent text of its own: with no other
 * chat left, a new one gets it.
 */
function passOver(chatId: number): boolean {
  if (closedChats.has(chatId)) return true
  return closedChat !== null && hasComposerDraft(closedChat) && hasComposerDraft(chatId)
}

/**
 * A link to a chat the person cannot open shows another one. In a shared
 * project that has to be said: what they write there, the others may read.
 */
function sayWhenAnother(): void {
  const wished = parsePositiveQueryId(route.query.chat)
  const shown = chats.activeChatId
  if (wished === null || shown === null || wished === shown) return
  // The one that went away on this page was announced when it did.
  const project = projects.projectById(props.projectId)
  if (closedChats.has(wished) || !project || !isSharedProject(project)) return
  notify.info(t('projects.chats.linkElsewhere'))
  nameInAddress(shown)
}

/** The chat with its history, then the place in it the person asked for. */
async function startPage(): Promise<void> {
  await boot.start(passOver)
  if (unmounted || !boot.ready.value) return
  sayWhenAnother()
  await nextTick()
  chatArea.value?.resumeRun()
  if (asked) void openMessage(asked.chatId, asked.messageId)
  else chatArea.value?.scrollToBottom(true)
}

/**
 * What New chat waits for: the page start, tried again when it failed. Asked
 * for before the page showed a chat, the first chat a project gets from the
 * page start is the new chat.
 */
async function pageStartForNewChat(): Promise<number | null> {
  const early = !boot.ready.value
  if (boot.failed.value) booted = startPage()
  await booted
  if (!boot.ready.value) throw new Error('The project chat did not start')
  return early ? boot.firstChat() : null
}

const newChat = useProjectNewChat({
  projectId: () => props.projectId,
  pageStart: pageStartForNewChat,
  show,
})

function open(chatId: number): void {
  show(chatId)
  newChat.giveWay()
}

function startNew(): void {
  asked = null
  newChat.start()
}

/** One message of a chat: its older pages are read until it is there. */
async function openMessage(chatId: number, messageId: number): Promise<void> {
  if (!chatArea.value) {
    asked = { chatId, messageId }
    newChat.giveWay()
    return
  }
  nameInAddress(chatId)
  pane.value?.focus({ preventScroll: true })
  const onScreen = chatArea.value.focusMessage({ chatId, messageId })
  newChat.giveWay(onScreen)
  await onScreen
}

/** The project's chats are read again: a sent message moves its chat to the top. */
function readChats(): void {
  void projectChats.refresh(props.projectId).catch(() => undefined)
  emit('turn')
}

/** A first answer names the chat: once it is written, the title is read again. */
const answering = computed(() => history.messages.some((message) => message.isStreaming === true))
watch(answering, (now, before) => {
  if (before && !now) readChats()
})

/** A run that asked on a card first names the chat when it posts its answer. */
watch(titlesReadAfterRun, () => {
  void projectChats.refresh(props.projectId).catch(() => undefined)
})

async function startElsewhere(): Promise<void> {
  await startPage()
  if (!unmounted && boot.ready.value && chats.activeChatId) nameInAddress(chats.activeChatId)
}

// The chat on screen cannot be opened any more, so none is. The next one is
// another chat of this project, not the person's newest chat somewhere else.
watch(
  () => projectChats.dropped,
  (dropped) => {
    if (dropped?.projectId === props.projectId && chats.activeChatId === null) {
      closedChat = dropped.chatId
      closedChats.add(dropped.chatId)
      booted = startElsewhere()
    }
  }
)

defineExpose({ open, openMessage })

onMounted(() => {
  windowEvents.listen(true)
  booted = startPage()
})

onBeforeUnmount(() => {
  unmounted = true
  newChat.leave()
  windowEvents.stop()
})
</script>
