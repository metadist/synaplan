<template>
  <!-- Two roots (the area and its dialogs): the host's attributes, such as a
       class or the page's test id, land on the area. -->
  <div
    class="flex flex-col h-full min-h-0 overflow-hidden relative"
    data-testid="section-chat-area"
    v-bind="$attrs"
    @dragenter.prevent="fileDrop.onDragEnter"
    @dragover.prevent="fileDrop.onDragOver"
    @dragleave="fileDrop.onDragLeave"
    @drop.prevent="fileDrop.onDrop"
  >
    <!-- The host's chrome floats over the top of the messages. -->
    <slot name="chrome" :blocked="needsProviderSetup" />

    <!-- Soft top edge so messages fade instead of being cut off. Sits under
         the floating chrome (z-30) and never takes taps. -->
    <div class="chat-top-edge" aria-hidden="true" />

    <ChatDropOverlay :visible="fileDrop.dragging.value" />

    <LiveVoiceStage
      v-if="liveStage && !needsProviderSetup"
      v-bind="liveStage"
      :class="{ 'invisible opacity-0': opening }"
      :media="liveStageMedia"
      :chat="liveStageChat"
    />

    <!-- First-run: no usable AI provider — replace the chat, do not let
         the user send messages that can only fail with HTTP 500. -->
    <div
      v-if="needsProviderSetup"
      class="flex-1 min-h-0 flex flex-col"
      :class="{ 'invisible opacity-0': opening }"
      data-testid="state-provider-setup"
    >
      <LocalAiDownloadCard class="mx-auto max-w-[70rem] w-full px-4 pt-4" />
      <ProviderSetupBanner />
    </div>

    <div
      v-else
      ref="chatContainer"
      class="flex-1 min-w-0 overflow-y-auto overflow-x-hidden bg-chat overscroll-contain"
      :class="{
        'flex flex-col items-center': isEmptyLanding,
        'max-md:hidden': liveStage && !liveStageChat,
        'invisible opacity-0': opening,
      }"
      data-testid="section-messages"
      data-print-root
      @scroll="handleScroll"
    >
      <ChatTranscript
        :turns="turns"
        :answers="answers"
        :pinned="pinned"
        :empty-landing="emptyLanding"
        :live-rows="liveStageRows"
        :landing="isEmptyLanding"
        :show-self-aware-hint="showSelfAwareEmptyHint"
        :run-chat-id="runChatId"
        :is-guest="isGuestMode"
        :can-rewrite="canRewriteConversation"
        :call-active="liveStage !== null"
        :foreign-memory="sharedConversationLocked"
        :busy="turns.isStreaming.value || runWorking"
        @pick="(prompt) => chatInputRef?.submitText(askingAi(prompt))"
        @reattach-file="reattachMessageFile"
        @reply-to="composerDock?.replyTo($event)"
      />
    </div>

    <!-- The host's notices between the messages and the composer. -->
    <slot name="above-composer" :blocked="needsProviderSetup" />

    <QuoteSelectionButton
      :visible="quoting.floatingVisible.value && !opening"
      :position="quoting.floatingPosition.value"
      @quote="quoting.confirmQuote"
    />

    <!-- Single composer, always docked at the bottom. On the empty landing
         the messages area shows the welcome hero (plus example prompts for
         anonymous users); keeping the input at the bottom (instead of a
         centered hero composer) means the "+" menu and its dropdowns always
         open upward with room and are never clipped by the chat container's
         overflow (issue #1285). -->
    <ChatComposerDock
      ref="composerDock"
      :files="chatFiles"
      :shared="sharedConversation"
      :landing="landing"
      :quoting="quoting"
      :pinned="pinned"
      :gates="gates"
      :is-guest="isGuestMode"
      :streaming="turns.isStreaming.value"
      :run-working="runWorking"
      :run-stopping="runStopping"
      :jump-visible="showJumpToBottom && !liveStage && !opening"
      @send="turns.send"
      @jump="jumpToBottom"
      @stop="runWorking ? stopRun() : turns.controls.stop()"
    />

    <ChatMemoryPill
      :visible="answers.memories.pillVisible"
      :message="answers.memories.pillMessage"
    />
  </div>

  <ChatDialogs
    :gates="gates"
    :memories="answers.memories"
    :feedback="answers.feedback"
    :report="answers.report"
    :report-kind="sharedConversation.foreign.value ? 'shared_content' : 'ai_output'"
  />
</template>

<script setup lang="ts">
import { ref, computed, onBeforeUnmount } from 'vue'
import LiveVoiceStage from '@/components/chat/LiveVoiceStage.vue'
import QuoteSelectionButton from '@/components/QuoteSelectionButton.vue'
import ProviderSetupBanner from '@/components/setup/ProviderSetupBanner.vue'
import LocalAiDownloadCard from '@/components/setup/LocalAiDownloadCard.vue'
import ChatTranscript from '@/components/chat/ChatTranscript.vue'
import ChatMemoryPill from '@/components/chat/ChatMemoryPill.vue'
import ChatDropOverlay from '@/components/chat/ChatDropOverlay.vue'
import ChatDialogs from '@/components/chat/ChatDialogs.vue'
import ChatComposerDock from '@/components/chat/ChatComposerDock.vue'
import { useChatScroll } from '@/composables/useChatScroll'
import { useMentionTargets } from '@/composables/useMentionTargets'
import { useMessageQuoting } from '@/composables/useMessageQuoting'
import { useMessageFocus } from '@/composables/useMessageFocus'
import { useLiveStageChat } from '@/composables/useLiveStageChat'
import { useLiveStageMedia } from '@/composables/useLiveStageMedia'
import { useChatRunView } from '@/composables/useChatRunView'
import { useChatFiles } from '@/composables/useChatFiles'
import { useChatAnswerActions } from '@/composables/useChatAnswerActions'
import { useChatSwitch } from '@/composables/useChatSwitch'
import { useChatPrint } from '@/composables/useChatPrint'
import { useSharedConversation } from '@/composables/useSharedConversation'
import { useEmptyLanding } from '@/composables/useEmptyLanding'
import { useChatGates } from '@/composables/useChatGates'
import { useChatLanding } from '@/composables/useChatLanding'
import { useChatTurnEngine } from '@/composables/useChatTurnEngine'
import { stopSessionAudio } from '@/composables/useStreamSession'
import type { ChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import type { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import { useHistoryStore } from '@/stores/history'
import { useChatsStore } from '@/stores/chats'
import { useAuthStore } from '@/stores/auth'
import { useMediaJobsStore } from '@/stores/mediaJobs'
import { useGuestStore } from '@/stores/guest'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { useIncognitoStore } from '@/stores/incognito'

/**
 * The chat a page embeds: the messages, the composer, the dialogs and the
 * turns of the active chat. The page decides which chat is active, owns the
 * history loads and the pinned assistant, and puts its own chrome and
 * notices into the slots.
 */
defineOptions({ inheritAttrs: false })

const props = defineProps<{
  loads: ChatHistoryLoads
  pinned: ReturnType<typeof usePinnedAssistantThread>
  /** A new chat is being made: the one before stays out of sight. */
  opening?: boolean
}>()
const emit = defineEmits<{ sent: [] }>()

const historyStore = useHistoryStore()
const chatsStore = useChatsStore()
const authStore = useAuthStore()
const guestStore = useGuestStore()
const mediaJobsStore = useMediaJobsStore()
const usageTaximeterStore = useUsageTaximeterStore()
const incognitoStore = useIncognitoStore()

const chatContainer = ref<HTMLElement | null>(null)
const composerDock = ref<InstanceType<typeof ChatComposerDock> | null>(null)
const chatInputRef = computed(() => composerDock.value?.input ?? null)
const chatFiles = useChatFiles(() => chatInputRef.value)
const { drop: fileDrop, reattachMessageFile } = chatFiles
const quoting = useMessageQuoting(chatContainer)
const { askingAi } = useMentionTargets()
const scroll = useChatScroll(chatContainer)
const { showJumpToBottom, jumpToBottom, scrollToBottom, handleScroll } = scroll
const { working: runWorking, stopping: runStopping, stop: stopRun } = useChatRunView()

const isGuestMode = computed(() => !authStore.isAuthenticated && guestStore.isGuestMode)
/** The chat whose runs this chat shows: a guest has the one chat of its session. */
const runChatId = computed(() => (isGuestMode.value ? guestStore.chatId : chatsStore.activeChatId))

const sharedConversation = useSharedConversation(() => isGuestMode.value)
const { locked: sharedConversationLocked } = sharedConversation
// Owner-only writes follow the composer's rule (see useSharedConversation).
const canRewriteConversation = sharedConversation.canCompose

const { agentId: pinnedAgentId, starterPrompts: pinnedStarterPrompts } = props.pinned
const emptyLanding = useEmptyLanding(pinnedAgentId, props.pinned.name)
const gates = useChatGates(() =>
  authStore.isAuthenticated ? historyStore.messages.length > 0 : guestStore.messageCount > 0
)
const landing = useChatLanding({
  hasPinnedAssistant: () => Boolean(pinnedAgentId.value),
  starterPromptCount: () => pinnedStarterPrompts.value.length,
  canCompose: () => canRewriteConversation.value,
  setInputText: (text) => chatInputRef.value?.setInputText(text),
})
const { isEmptyLanding, needsProviderSetup, showSelfAwareEmptyHint } = landing

// A running live conversation puts its orb above the messages, and the
// welcome cards step aside until the first words arrive.
const liveStage = computed(() => chatInputRef.value?.liveStage ?? null)
const liveStageMedia = useLiveStageMedia(() => liveStage.value !== null)
const { shown: liveStageChat, rows: liveStageRows } = useLiveStageChat(
  () => liveStage.value !== null,
  liveStageMedia,
  () => scrollToBottom(true)
)

const answers = useChatAnswerActions()
const turns = useChatTurnEngine({
  isGuest: () => isGuestMode.value,
  runChatId: () => runChatId.value,
  canRewrite: () => canRewriteConversation.value,
  blocked: () => needsProviderSetup.value,
  chatInput: () => chatInputRef.value,
  scrollToBottom,
  followNewTurn: scroll.startTurn,
  followContinuedAnswer: scroll.followContinuedAnswer,
  gates,
  memories: answers.memories,
  approvals: answers.approvals,
  pinned: props.pinned,
  loads: props.loads,
  onSent: () => emit('sent'),
})
const { run } = turns

let isUnmounted = false
const messageFocus = useMessageFocus({
  container: chatContainer,
  historyLoad: props.loads.skip,
  loadedChat: props.loads.loadedChat,
  onHistoryLoaded: () => {
    void run.resumeIfAny()
    if (usageTaximeterStore.active) usageTaximeterStore.seedFromHistory(historyStore.messages)
  },
  beforeScroll: scroll.beforeFocusScroll,
  afterScroll: scroll.afterFocusScroll,
  isUnmounted: () => isUnmounted,
})

useChatSwitch({
  loads: props.loads,
  isStreaming: () => turns.isStreaming.value,
  run: {
    detach: () => run.detach(),
    forget: () => run.forget(),
    resume: () => void run.resumeIfAny(),
  },
  clearQuote: () => quoting.clearPendingQuote(),
  focus: messageFocus,
  scrollToBottom,
})
useChatPrint({ loads: props.loads })

// Leaving the chat detaches the running stream; the backend finishes it.
onBeforeUnmount(() => {
  isUnmounted = true
  mediaJobsStore.unsubscribe()
  run.detach()
  // Leaving the chat surface ends an incognito session: the transcript is
  // discarded and the session's ephemeral files are deleted (best effort —
  // the backend reaper covers the rest).
  if (incognitoStore.active) void incognitoStore.endSession()
  stopSessionAudio(turns.session)
  messageFocus.dispose()
})

/** What the page around the chat reaches: its start, links and app events. */
defineExpose({
  input: chatInputRef,
  scrollToBottom,
  resumeRun: () => void run.resumeIfAny(),
  focusMessage: messageFocus.enqueue,
  onMessageReference: messageFocus.onReferenceEvent,
  openFeatureGate: gates.openFeatureGate,
  remindAboutUpgrade: gates.maybeRemindAboutUpgrade,
  onOpenMemory: answers.memories.onOpenDialogEvent,
  retryConversationAccess: sharedConversation.retry,
})
</script>
