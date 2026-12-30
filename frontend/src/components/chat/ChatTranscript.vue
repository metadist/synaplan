<template>
  <div class="max-w-[70rem] mx-auto py-6 px-4" :class="{ 'my-auto w-full': landing }">
    <ChatPrintHeader v-if="historyStore.messages.length > 0" />

    <!-- Loading indicator for infinite scroll -->
    <div
      v-if="historyStore.isLoadingMessages"
      class="flex items-center justify-center py-4 print:hidden"
      data-testid="state-loading"
    >
      <svg class="w-4 h-4 animate-spin txt-brand" fill="none" viewBox="0 0 24 24">
        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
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
        historyStore.messages.length === 0 && !historyStore.isLoadingMessages && !callActive
      "
      :title="emptyLanding.title.value"
      :hint="emptyLanding.hint.value"
      :starter-prompts="pinnedAgentId ? pinnedStarterPrompts : []"
      :show-checklist="authStore.isAuthenticated && !incognitoStore.active && !pinnedAgentId"
      :show-self-aware-hint="showSelfAwareHint"
      :show-marketing-news="!authStore.isAuthenticated && configStore.marketingNews.enabled"
      @pick="emit('pick', $event)"
    />

    <ChatMessageList
      :groups="groupedMessages"
      :live-rows="liveRows"
      :approvals="answers.approvals.byMessage"
      :run-chat-id="runChatId"
      :processing-status="processingStatus"
      :processing-metadata="processingMetadata"
      :processing-timeline="timeline"
      :is-guest-mode="isGuest"
      :can-rewrite="canRewrite"
      :call-active="callActive"
      :foreign-memory="foreignMemory"
      :busy="busy"
      @regenerate="rewrites.regenerate"
      @again="rewrites.again"
      @select-version="rewrites.selectVersion"
      @edit-message="rewrites.editQuestion"
      @reattach-file="emit('reattach-file', $event)"
      @retry="rewrites.retry"
      @retry-task="rewrites.retryStep"
      @followup-task="rewrites.followUpStep"
      @ask-user="rewrites.answerAskUser"
      @cancel-task="controls.cancelTask"
      @false-positive="answers.feedback.openFor"
      @report="answers.report.openFor"
      @click-memory="answers.memories.openOnMemoriesPage"
      @continue="controls.continueResponse"
      @reply-to="emit('reply-to', $event)"
      @look-deeper="lookDeeper"
      @media-job-update="answers.mediaJobs.onUpdate"
      @media-job-completed="answers.mediaJobs.onCompleted"
      @approval-approved="answers.approvals.approve"
      @approval-rejected="answers.approvals.reject"
      @approval-always-allow="answers.approvals.alwaysAllow"
    />
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import ChatEmptyState from '@/components/chat/ChatEmptyState.vue'
import ChatGuestError from '@/components/chat/ChatGuestError.vue'
import ChatMessageList from '@/components/chat/ChatMessageList.vue'
import ChatPrintHeader from '@/components/chat/ChatPrintHeader.vue'
import type { ChatAnswerActions } from '@/composables/useChatAnswerActions'
import type { useChatTurnEngine } from '@/composables/useChatTurnEngine'
import type { useEmptyLanding } from '@/composables/useEmptyLanding'
import type { useLiveStageChat } from '@/composables/useLiveStageChat'
import type { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import { useDateFormat } from '@/composables/useDateFormat'
import { useSharedChatLive } from '@/composables/useSharedChatLive'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore, type Message, type MessageFile } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useResearchStore } from '@/stores/research'
import { useSharedChatStore } from '@/stores/sharedChat'
import { groupMessagesByDay, lookDeeperInput } from '@/utils/chatTurns'
import { withAnswerInTheMaking, withoutRepeatedQuestions } from '@/utils/readAlong'

/** The messages of the active chat, or its empty state, inside the scroll area. */
const props = defineProps<{
  turns: ReturnType<typeof useChatTurnEngine>
  answers: ChatAnswerActions
  pinned: ReturnType<typeof usePinnedAssistantThread>
  emptyLanding: ReturnType<typeof useEmptyLanding>
  liveRows: ReturnType<typeof useLiveStageChat>['rows']['value']
  landing: boolean
  showSelfAwareHint: boolean
  runChatId: number | null
  isGuest: boolean
  canRewrite: boolean
  callActive: boolean
  foreignMemory: boolean
  busy: boolean
}>()
const emit = defineEmits<{
  pick: [prompt: string]
  'reattach-file': [file: MessageFile]
  'reply-to': [message: Message]
}>()

const historyStore = useHistoryStore()
const authStore = useAuthStore()
const guestStore = useGuestStore()
const configStore = useConfigStore()
const incognitoStore = useIncognitoStore()
const researchStore = useResearchStore()
const shared = useSharedChatStore()
const { getDateLabel } = useDateFormat()

const { rewrites, controls, timeline } = props.turns
const { processingStatus, processingMetadata } = props.turns.session
const { agentId: pinnedAgentId, starterPrompts: pinnedStarterPrompts } = props.pinned

const shownMessages = computed(() =>
  shared.active
    ? withAnswerInTheMaking(
        withoutRepeatedQuestions(historyStore.messages, shared.askedAgain, shared.readerId),
        shared.answer
      )
    : historyStore.messages
)
const groupedMessages = computed(() => groupMessagesByDay(shownMessages.value, getDateLabel))

useSharedChatLive({
  isStreaming: () => props.turns.isStreaming.value,
  resume: props.turns.run.resumeIfAny,
})

/** Look deeper under a direct answer: start the research the chat skipped. */
function lookDeeper(message: Message): void {
  const input = lookDeeperInput(historyStore.messages, message.id)
  if (input) void researchStore.lookDeeper(input)
}
</script>
