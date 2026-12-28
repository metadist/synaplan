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
        <p
          v-if="newChat.starting.value"
          class="absolute inset-x-0 top-0 z-30 px-4 py-8 text-center text-sm txt-secondary"
          role="status"
          data-testid="text-project-chat-creating"
        >
          {{ $t('projects.chats.creating') }}
        </p>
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
import { useRoute, useRouter } from 'vue-router'
import ChatArea from '@/components/chat/ChatArea.vue'
import ProjectChatSwitcher from './ProjectChatSwitcher.vue'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import { useChatWindowEvents } from '@/composables/useChatWindowEvents'
import { useFirstRunSetup } from '@/composables/useFirstRunSetup'
import { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import { useProjectChatBoot } from '@/composables/useProjectChatBoot'
import { useProjectNewChat } from '@/composables/useProjectNewChat'
import { titlesReadAfterRun } from '@/services/chat/titleAfterRun'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'

/**
 * The chat side of a project page: the chat's title with the project's
 * other chats behind it, and the chat itself. The page mounts one of these
 * per project.
 */
const props = defineProps<{ projectId: string }>()

const emit = defineEmits<{
  /** A message was sent or its answer is written: what the project shows may have changed. */
  turn: []
}>()

const route = useRoute()
const router = useRouter()
const chats = useChatsStore()
const history = useHistoryStore()
const projectChats = useProjectChatsStore()
const { goToProviderSetup } = useFirstRunSetup()

const pane = ref<HTMLElement | null>(null)
const chatArea = ref<InstanceType<typeof ChatArea> | null>(null)
/** Asked for before the chat was ready. */
let asked: { chatId: number; messageId: number } | null = null
const loads = createChatHistoryLoads()
const pinned = usePinnedAssistantThread(loads.skip)

let unmounted = false
let booted: Promise<void> = Promise.resolve()
const boot = useProjectChatBoot({
  projectId: () => props.projectId,
  askedChat: () => route.query.chat,
  loads,
  markBootstrapped: pinned.markBootstrapped,
  isUnmounted: () => unmounted,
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

const newChat = useProjectNewChat({
  projectId: () => props.projectId,
  booted: () => booted,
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

defineExpose({ open, openMessage })

onMounted(async () => {
  windowEvents.listen(true)
  booted = boot.start()
  await booted
  if (unmounted || !boot.ready.value) return
  await nextTick()
  chatArea.value?.resumeRun()
  if (asked) void openMessage(asked.chatId, asked.messageId)
  else chatArea.value?.scrollToBottom(true)
})

onBeforeUnmount(() => {
  unmounted = true
  newChat.giveWay()
  windowEvents.stop()
})
</script>
