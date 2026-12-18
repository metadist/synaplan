<template>
  <MainLayout>
    <div
      class="flex flex-col h-full min-h-0 overflow-hidden relative"
      data-testid="page-chat"
      @dragenter.prevent="fileDrop.onDragEnter"
      @dragover.prevent="fileDrop.onDragOver"
      @dragleave="fileDrop.onDragLeave"
      @drop.prevent="fileDrop.onDrop"
    >
      <!-- Incognito toggle + collapsed speed config (desktop): there is no
           chat header, so the buttons float over the top-right of the message
           area. The mobile instances live in MainLayout (fixed top-right,
           mirroring the menu button). The mix button hides itself while the
           expanded card is showing in the empty state below. -->
      <div
        v-if="authStore.isAuthenticated && !needsProviderSetup"
        class="v2-desktop-chrome items-center gap-2 absolute top-3 right-3 z-30"
        data-testid="section-incognito-toggle-desktop"
      >
        <ServiceReadinessPill />
        <ModelMixControl />
        <IncognitoToggle />
      </div>

      <!-- Soft top edge so messages fade instead of being cut off. Sits under
           the floating chrome (z-30) and never takes taps. -->
      <div class="chat-top-edge" aria-hidden="true" />

      <ChatDropOverlay :visible="fileDrop.dragging.value" />

      <LiveVoiceStage
        v-if="liveStage && !needsProviderSetup"
        v-bind="liveStage"
        :media="liveStageMedia"
        :chat="liveStageChat"
      />

      <!-- First-run: no usable AI provider — replace the chat, do not let
           the user send messages that can only fail with HTTP 500. -->
      <div
        v-if="needsProviderSetup"
        class="flex-1 min-h-0 flex flex-col"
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
        }"
        data-testid="section-messages"
        @scroll="handleScroll"
      >
        <div class="max-w-[70rem] mx-auto py-6 px-4" :class="{ 'my-auto w-full': isEmptyLanding }">
          <!-- Loading indicator for infinite scroll -->
          <div
            v-if="historyStore.isLoadingMessages"
            class="flex items-center justify-center py-4"
            data-testid="state-loading"
          >
            <svg class="w-4 h-4 animate-spin txt-brand" fill="none" viewBox="0 0 24 24">
              <circle
                class="opacity-25"
                cx="12"
                cy="12"
                r="10"
                stroke="currentColor"
                stroke-width="4"
              />
              <path
                class="opacity-75"
                fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
              />
            </svg>
            <span class="ml-2 txt-secondary text-sm">{{ $t('common.loadingMessages') }}</span>
          </div>

          <ChatGuestError v-if="guestStore.initFailed && !authStore.isAuthenticated" />

          <ChatEmptyState
            v-else-if="
              historyStore.messages.length === 0 && !historyStore.isLoadingMessages && !liveStage
            "
            :title="emptyLanding.title.value"
            :hint="emptyLanding.hint.value"
            :starter-prompts="pinnedAgentId ? pinnedStarterPrompts : []"
            :show-checklist="authStore.isAuthenticated && !incognitoStore.active && !pinnedAgentId"
            :show-self-aware-hint="showSelfAwareEmptyHint"
            :show-marketing-news="!authStore.isAuthenticated && configStore.marketingNews.enabled"
            @pick="handleExamplePick"
          />

          <ChatMessageList
            :groups="groupedMessages"
            :live-rows="liveStageRows"
            :approvals="chatApprovals.byMessage"
            :run-chat-id="runChatId"
            :processing-status="processingStatus"
            :processing-metadata="processingMetadata"
            :processing-timeline="processingTimeline"
            :is-guest-mode="isGuestMode"
            :can-rewrite="canRewriteConversation"
            :call-active="liveStage !== null"
            :foreign-memory="sharedConversationLocked"
            :busy="isStreaming || runWorking"
            @regenerate="rewrites.regenerate"
            @again="rewrites.again"
            @select-version="rewrites.selectVersion"
            @edit-message="rewrites.editQuestion"
            @reattach-file="reattachMessageFile"
            @retry="rewrites.retry"
            @retry-task="rewrites.retryStep"
            @followup-task="rewrites.followUpStep"
            @ask-user="rewrites.answerAskUser"
            @cancel-task="handleTaskCancel"
            @false-positive="answerFeedback.openFor"
            @report="messageReport.openFor"
            @click-memory="memories.openOnMemoriesPage"
            @continue="handleContinueResponse"
            @look-deeper="handleLookDeeper"
            @media-job-update="mediaJobs.onUpdate"
            @media-job-completed="mediaJobs.onCompleted"
            @approval-approved="chatApprovals.approve"
            @approval-rejected="chatApprovals.reject"
            @approval-always-allow="chatApprovals.alwaysAllow"
          />
        </div>
      </div>

      <!-- Usage taximeter: desktop rail + mobile ring. Gated by the admin
           master switch and authenticated (non-guest/widget) web usage; the
           two share one store and differ only by CSS breakpoint. -->
      <!-- A shared conversation must not show the viewer's own day spend as if
           it were the cost of this chat (#2062). -->
      <template
        v-if="
          usageTaximeterStore.active &&
          !needsProviderSetup &&
          chatsStore.conversationAccess === 'owner'
        "
      >
        <ConsumptionBar />
        <ConsumptionRing />
      </template>

      <!-- Contextual Promo Tips -->
      <PromoTipBanner
        v-if="!needsProviderSetup"
        :tip="promoTips.currentTip.value"
        :expanded="promoTips.isExpanded.value"
        @toggle="promoTips.toggleExpand()"
        @dismiss="promoTips.dismissTip(false)"
        @dismiss-permanent="promoTips.dismissTip(true)"
        @action="handlePromoAction"
      />

      <QuoteSelectionButton
        :visible="quoting.floatingVisible.value"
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
        :pinned="pinnedAssistant"
        :gates="gates"
        :is-guest="isGuestMode"
        :streaming="isStreaming"
        :run-working="runWorking"
        :run-stopping="runStopping"
        :jump-visible="showJumpToBottom && !liveStage"
        @send="chatSend.send"
        @jump="jumpToBottom"
        @stop="runWorking ? stopRun() : handleUserStop()"
      />

      <ChatMemoryPill :visible="memories.pillVisible" :message="memories.pillMessage" />
    </div>

    <ChatDialogs
      :gates="gates"
      :memories="memories"
      :feedback="answerFeedback"
      :report="messageReport"
      :report-kind="sharedConversationAccess ? 'shared_content' : 'ai_output'"
    />
  </MainLayout>
</template>

<script setup lang="ts">
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import MainLayout from '@/components/MainLayout.vue'
import LiveVoiceStage from '@/components/chat/LiveVoiceStage.vue'
import ConsumptionBar from '@/components/usage/ConsumptionBar.vue'
import ConsumptionRing from '@/components/usage/ConsumptionRing.vue'
import QuoteSelectionButton from '@/components/QuoteSelectionButton.vue'
import ProviderSetupBanner from '@/components/setup/ProviderSetupBanner.vue'
import LocalAiDownloadCard from '@/components/setup/LocalAiDownloadCard.vue'
import { useChatScroll } from '@/composables/useChatScroll'
import { useMessageQuoting } from '@/composables/useMessageQuoting'
import { useMessageFocus } from '@/composables/useMessageFocus'
import { useActiveRunAttachment } from '@/composables/useActiveRunAttachment'
import { useMessageMediaJobs } from '@/composables/useMessageMediaJobs'
import { useTurnRewrites, useVersionLinks } from '@/composables/useTurnRewrites'
import { useFirstRunSetup } from '@/composables/useFirstRunSetup'
import { useLiveStageChat } from '@/composables/useLiveStageChat'
import { useLiveStageMedia } from '@/composables/useLiveStageMedia'
import { useHistoryStore, type Message } from '@/stores/history'
import { useChatsStore } from '@/stores/chats'
import { useAuthStore } from '@/stores/auth'
import { useMediaJobsStore } from '@/stores/mediaJobs'
import ChatMessageList from '@/components/chat/ChatMessageList.vue'
import { useChatRunView } from '@/composables/useChatRunView'
import { useChatFiles } from '@/composables/useChatFiles'
import { useChatApprovals } from '@/composables/useChatApprovals'
import { useMessageReport } from '@/composables/useMessageReport'
import { useGuestStore } from '@/stores/guest'
import { useConfigStore } from '@/stores/config'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { useIncognitoStore } from '@/stores/incognito'
import { useResearchStore } from '@/stores/research'
import { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import IncognitoToggle from '@/components/IncognitoToggle.vue'
import { useIncognitoTab } from '@/composables/useIncognitoTab'
import ModelMixControl from '@/components/chat/ModelMixControl.vue'
import ServiceReadinessPill from '@/components/chat/ServiceReadinessPill.vue'
import { useProcessingTimeline } from '@/composables/useProcessingTimeline'
import { useNotification } from '@/composables/useNotification'
import { useChatMemories } from '@/composables/useChatMemories'
import { groupMessagesByDay, lookDeeperInput } from '@/utils/chatTurns'
import { useChatSend } from '@/composables/useChatSend'
import { useChatBoot } from '@/composables/useChatBoot'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import { useChatSwitch } from '@/composables/useChatSwitch'
import { useSharedConversation } from '@/composables/useSharedConversation'
import { useChatWindowEvents } from '@/composables/useChatWindowEvents'
import { paintStreamedAnswer } from '@/services/chat/stream/streamedAnswer'
import { useAnswerFeedback } from '@/composables/useAnswerFeedback'
import { stopSessionAudio, useStreamSession } from '@/composables/useStreamSession'
import { useChatStreamTurn } from '@/composables/useChatStreamTurn'
import { useChatTurnControls } from '@/composables/useChatTurnControls'
import PromoTipBanner from '@/components/PromoTipBanner.vue'
import ChatMemoryPill from '@/components/chat/ChatMemoryPill.vue'
import ChatDropOverlay from '@/components/chat/ChatDropOverlay.vue'
import ChatEmptyState from '@/components/chat/ChatEmptyState.vue'
import ChatGuestError from '@/components/chat/ChatGuestError.vue'
import { useEmptyLanding } from '@/composables/useEmptyLanding'
import ChatDialogs from '@/components/chat/ChatDialogs.vue'
import ChatComposerDock from '@/components/chat/ChatComposerDock.vue'
import { useChatGates } from '@/composables/useChatGates'
import { useNativeShortcuts } from '@/composables/useNativeShortcuts'
import { useComposerQueryHandoff, useSearchAskHandoff } from '@/composables/useComposerHandoff'
import { useSearchAskThread } from '@/composables/useSearchAskThread'
import { useChatLanding } from '@/composables/useChatLanding'
import { usePromoTips } from '@/composables/usePromoTips'
import { useDateFormat } from '@/composables/useDateFormat'

const { t, locale } = useI18n()
const router = useRouter()
const { error: showErrorToast } = useNotification()
const { goToProviderSetup } = useFirstRunSetup()

const chatContainer = ref<HTMLElement | null>(null)
const composerDock = ref<InstanceType<typeof ChatComposerDock> | null>(null)
const chatInputRef = computed(() => composerDock.value?.input ?? null)
const chatFiles = useChatFiles(() => chatInputRef.value)
const { drop: fileDrop, reattachMessageFile } = chatFiles
const quoting = useMessageQuoting(chatContainer)
const {
  showJumpToBottom,
  jumpToBottom,
  scrollToBottom,
  handleScroll,
  startTurn: followNewTurn,
  beforeFocusScroll,
  afterFocusScroll,
} = useChatScroll(chatContainer)
const historyStore = useHistoryStore()
const chatsStore = useChatsStore()
const runView = useChatRunView()
const { working: runWorking, stopping: runStopping, stop: stopRun } = runView
const sharedConversation = useSharedConversation(() => isGuestMode.value)
const {
  locked: sharedConversationLocked,
  access: sharedConversationAccess,
  canCompose: canComposeSharedChat,
  retry: retryConversationAccess,
} = sharedConversation

// Owner-only writes follow the composer's rule (see useSharedConversation).
const canRewriteConversation = canComposeSharedChat

const authStore = useAuthStore()
const mediaJobsStore = useMediaJobsStore()
const guestStore = useGuestStore()

const chatApprovals = reactive(useChatApprovals())
const configStore = useConfigStore()
const usageTaximeterStore = useUsageTaximeterStore()
const incognitoStore = useIncognitoStore()
const incognitoTab = useIncognitoTab()
const researchStore = useResearchStore()
const historyLoads = createChatHistoryLoads()
const pinnedAssistant = usePinnedAssistantThread(historyLoads.skip)
const {
  agentId: pinnedAgentId,
  name: pinnedAssistantName,
  starterPrompts: pinnedStarterPrompts,
  isBootstrapped: assistantChatBootstrapped,
  markBootstrapped: markAssistantChatBootstrapped,
  openFreshThreadIfNeeded: openFreshAssistantChatIfNeeded,
  captureOutgoingAgentId,
  outgoingAgentId,
} = pinnedAssistant

const loadedChat = historyLoads.loadedChat

const messageFocus = useMessageFocus({
  container: chatContainer,
  historyLoad: historyLoads.skip,
  loadedChat,
  onHistoryLoaded: () => {
    void activeRun.resumeIfAny()
    if (usageTaximeterStore.active) {
      usageTaximeterStore.seedFromHistory(historyStore.messages)
    }
  },
  beforeScroll: beforeFocusScroll,
  afterScroll: afterFocusScroll,
  isUnmounted: () => isViewUnmounted,
})

const promoTips = usePromoTips()
const { getDateLabel } = useDateFormat()

const isGuestMode = computed(() => !authStore.isAuthenticated && guestStore.isGuestMode)
/** The chat whose runs this view shows: a guest has the one chat of its session. */
const runChatId = computed(() => (isGuestMode.value ? guestStore.chatId : chatsStore.activeChatId))

const emptyLanding = useEmptyLanding(pinnedAgentId, pinnedAssistantName)
const gates = useChatGates(() =>
  authStore.isAuthenticated ? historyStore.messages.length > 0 : guestStore.messageCount > 0
)

// A running live conversation puts its orb above the messages, and the
// welcome cards step aside until the first words arrive.
const liveStage = computed(() => chatInputRef.value?.liveStage ?? null)
const liveStageMedia = useLiveStageMedia(() => liveStage.value !== null)
const { shown: liveStageChat, rows: liveStageRows } = useLiveStageChat(
  () => liveStage.value !== null,
  liveStageMedia,
  () => scrollToBottom(true)
)

const landing = useChatLanding({
  hasPinnedAssistant: () => Boolean(pinnedAgentId.value),
  starterPromptCount: () => pinnedStarterPrompts.value.length,
  canCompose: () => canComposeSharedChat.value,
  setInputText: (text) => chatInputRef.value?.setInputText(text),
})
const { isEmptyLanding, needsProviderSetup, showSelfAwareEmptyHint } = landing

// MOBILE-APP SEAM: iOS App Shortcuts land here after the native bootstrap
// pulls (cold start) or pushes (warm start) the pending action. `open` is a
// no-op — the app is already visible. Photos are attached, never auto-sent.
useNativeShortcuts(chatInputRef, {
  active: () => isGuestMode.value,
  gate: gates.openFeatureGate,
})

useComposerQueryHandoff(chatInputRef)

useSearchAskHandoff(chatInputRef, useSearchAskThread(historyLoads.skip))

function handleExamplePick(prompt: string) {
  chatInputRef.value?.submitText(prompt)
}

const handlePromoAction = (route: string) => {
  promoTips.dismissTip(false)
  if (route) router.push(route)
}

// The turn this view streams: what Stop cancels, the spoken reply, the status line.
const streamSession = useStreamSession()
const { isAudioStreaming, processingStatus, processingMetadata } = streamSession
// The server-side run this view follows: re-attach after a reload, the
// sidebar's "still answering" mark, detach on leaving.
const activeRun = useActiveRunAttachment({
  isGuest: () => isGuestMode.value,
  isStreaming: () => isStreaming.value,
  streamChatId: () => streamSession.chatId,
  runChatId: () => runChatId.value,
  finishLocally: () => finishStreamingTurnLocally(),
  attach: (run) => streamAIResponse('', { attach: run }),
})
const mediaJobs = useMessageMediaJobs()
// Asking a turn again, editing its question, picking a version.
const versionLinks = useVersionLinks()
const rewrites = useTurnRewrites({
  canRewrite: () => canRewriteConversation.value,
  isGuest: () => isGuestMode.value,
  stream: (text, options) => streamAIResponse(text, options),
  stopAudio: () => stopSessionAudio(streamSession),
})

// The running turn's pipeline steps, for the bubble's timeline.
const { timeline: processingTimeline, ingest: ingestTimeline } = useProcessingTimeline()

const memories = reactive(useChatMemories())

// Report an answer: feedback on the AI in your own chat, a report against
// the content in a chat someone shared with you. The server decides which.
const messageReport = reactive(useMessageReport())

const answerFeedback = reactive(useAnswerFeedback(() => historyStore.messages))

// Use mock data in development or when API is not available
const useMockData = import.meta.env.VITE_USE_MOCK_DATA === 'true' || false

const isStreaming = computed(() => {
  return historyStore.messages.some((m) => m.isStreaming === true) || isAudioStreaming.value
})

const windowEvents = useChatWindowEvents({
  onOpenMemory: memories.onOpenDialogEvent,
  onMessageReference: messageFocus.onReferenceEvent,
  openProviderSetup: () => void goToProviderSetup(),
  retryConversationAccess: () => void retryConversationAccess(),
})

const chatBoot = useChatBoot({
  isUnmounted: () => isViewUnmounted,
  resumeRun: () => void activeRun.resumeIfAny(),
  scrollToBottom,
  openFeatureGate: gates.openFeatureGate,
  remindAboutUpgrade: gates.maybeRemindAboutUpgrade,
  restoreIncognitoTab: incognitoTab.restore,
  focusMessage: messageFocus.enqueue,
  watcherLoad: historyLoads.watcherLoad,
  loadedChat,
  pinnedAssistant: {
    openFreshThreadIfNeeded: openFreshAssistantChatIfNeeded,
    markBootstrapped: markAssistantChatBootstrapped,
  },
  onSettled: historyLoads.settleBoot,
})

onMounted(() => {
  // Not behind the boot: a failed chat list must not leave the badges dead.
  windowEvents.listen(authStore.isAuthenticated)
  return chatBoot.start()
})

// Cleanup: detach the running stream when the component unmounts (user leaves chat)
onBeforeUnmount(() => {
  isViewUnmounted = true
  mediaJobsStore.unsubscribe()
  activeRun.detach()
  // Leaving the chat surface ends an incognito session: the transcript is
  // discarded and the session's ephemeral files are deleted (best effort —
  // the backend reaper covers the rest).
  if (incognitoStore.active) {
    void incognitoStore.endSession()
  }
  stopSessionAudio(streamSession)
  windowEvents.stop()
  messageFocus.dispose()
})

useChatSwitch({
  loads: historyLoads,
  isStreaming: () => isStreaming.value,
  run: {
    detach: () => activeRun.detach(),
    forget: () => activeRun.forget(),
    resume: () => void activeRun.resumeIfAny(),
  },
  clearQuote: () => quoting.clearPendingQuote(),
  focus: messageFocus,
  scrollToBottom,
  isBootstrapped: assistantChatBootstrapped,
})

const groupedMessages = computed(() => groupMessagesByDay(historyStore.messages, getDateLabel))

let isViewUnmounted = false

/** Called from the smoother's frame and from the flush on 'complete'. */
function renderStreamingContent(content: string, msgId: string): void {
  const message = historyStore.messages.find((m) => m.id === msgId)
  if (message) paintStreamedAnswer(message, content, streamSession.indicator, translate)
}

/** Look deeper under a direct answer: start the research the chat skipped. */
const handleLookDeeper = (message: Message): void => {
  const input = lookDeeperInput(historyStore.messages, message.id)
  if (input) void researchStore.lookDeeper(input)
}

const translate = (key: string, params?: Record<string, unknown>): string =>
  params ? t(key, params) : t(key)

const { streamAIResponse } = useChatStreamTurn(
  streamSession,
  {
    ingestTimeline,
    noteRunStarted: activeRun.noteStarted,
    noteRunTerminal: activeRun.noteTerminal,
    renderContent: renderStreamingContent,
    ingestApprovalRequired: chatApprovals.ingestRequired,
    scrollToBottom,
    offerGuestSignup: gates.offerGuestSignup,
    suggestMemory: memories.suggest,
    offerMemoryDelete: memories.askDelete,
    recordVersion: versionLinks.recordVersionLink,
    reloadEditedTranscript: versionLinks.reloadEditedTranscript,
    chatInput: () => chatInputRef.value,
    startDictation: () => void chatInputRef.value?.startDictation(),
    scheduleMemoryPoll: memories.schedulePoll,
    showError: (message, durationMs) => showErrorToast(message, durationMs),
    showLimit: gates.showLimitOrPaywall,
    outgoingAgentId,
  },
  {
    processingTimeline,
    isGuest: () => isGuestMode.value,
    runChatId: () => runChatId.value,
    useMockData,
  }
)

const chatSend = useChatSend({
  blocked: () => needsProviderSetup.value,
  isGuest: () => isGuestMode.value,
  captureAgentId: captureOutgoingAgentId,
  holdHistoryLoad: (held) => (held ? historyLoads.skip.skipNext() : historyLoads.skip.release()),
  noteHistoryLoaded: loadedChat.set,
  followNewTurn,
  noteSent: () => promoTips.onMessageSent(),
  stream: (text, options) => streamAIResponse(text, options),
})

const turnControls = useChatTurnControls({
  session: streamSession,
  canRewrite: () => canRewriteConversation.value,
  isGuest: () => isGuestMode.value,
  noteStopped: () => activeRun.noteStopped(),
  render: renderStreamingContent,
  showError: (text) => showErrorToast(text),
  translate,
  language: () => locale.value,
  agentId: () => outgoingAgentId(),
})
const handleUserStop = turnControls.stop
const handleTaskCancel = turnControls.cancelTask
const handleContinueResponse = turnControls.continueResponse
const finishStreamingTurnLocally = turnControls.finishLocally
</script>
