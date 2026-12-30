<template>
  <template v-for="(group, groupIndex) in groups" :key="groupIndex">
    <div
      class="flex items-center justify-center my-4 print:break-after-avoid"
      :class="{ 'max-md:hidden': liveRows }"
      data-testid="item-message-group"
    >
      <div class="px-4 py-1.5 surface-chip text-xs font-medium txt-secondary">
        {{ group.label }}
      </div>
    </div>
    <div v-for="message in group.messages" :key="message.id" :class="rowClass(message)">
      <RunStoppedRow
        v-if="stepsOnly(message) && !approvals.has(message.id)"
        :message-id="message.id"
        :stored-message-id="message.backendMessageId"
        :chat-id="runChatId"
        :streaming="message.isStreaming === true"
        :provider="message.provider"
      />
      <ChatMessage
        v-else
        :role="message.role"
        :parts="answerParts(message)"
        :timestamp="message.timestamp"
        :is-superseded="message.isSuperseded"
        :is-streaming="message.isStreaming"
        :provider="message.provider"
        :model-label="message.modelLabel"
        :topic="message.topic"
        :original-topic="message.originalTopic"
        :original-media-type="message.originalMediaType"
        :error-reason="message.errorReason"
        :error-message="message.errorMessage"
        :can-retry-model="message.canRetryModel"
        :error-debug="message.errorDebug"
        :again-data="message.againData"
        :backend-message-id="message.backendMessageId"
        :quoted-text="message.quotedText"
        :quoted-message-id="message.quotedMessageId"
        :processing-status="
          streamsHere(message) && !runOwns(message) ? processingStatus : undefined
        "
        :processing-metadata="streamsHere(message) ? processingMetadata : undefined"
        :processing-steps="
          runOwns(message)
            ? NO_STEPS
            : streamsHere(message)
              ? processingTimeline.steps
              : message.processingSteps
        "
        :processing-model="
          streamsHere(message) ? processingTimeline.model : message.processingModel
        "
        :files="message.files"
        :document-changes="message.documentChanges"
        :document-fidelity-lossy="message.documentFidelityLossy"
        :voice-reply-failed="message.voiceReplyFailed"
        :effort="message.effort"
        :effort-notice="message.effortNotice"
        :research-run-id="message.researchRunId"
        :read-aloud-failed="message.readAloudFailed"
        :search-results="message.searchResults"
        :rag-sources="message.ragSources"
        :provider-messages="message.providerMessages"
        :provider-messages-truncated="message.providerMessagesTruncated"
        :ai-models="message.aiModels"
        :web-search="message.webSearch"
        :memory-ids="message.memoryIds"
        :feedback-ids="message.feedbackIds"
        :docs="message.docs"
        :status="message.status"
        :error-type="message.errorType"
        :error-data="message.errorData"
        :truncated="canContinue(message)"
        :task-plan="message.taskPlan"
        :schedule-source="userTextBefore(historyStore.messages, message.id)"
        :media-job="message.mediaJob"
        :was-multitask="message.wasMultitask"
        :usage="message.usage"
        :usage-extra="message.usageExtra"
        :versions="message.versions"
        :edits="message.edits"
        :usage-taximeter-active="usageTaximeterStore.active"
        :is-guest-mode="isGuestMode"
        :can-rewrite="canRewrite && !callActive && isOwn(message) && !message.people?.waiting"
        :call-paused="canRewrite && callActive && isOwn(message)"
        :foreign-memory="foreignMemory || !isOwn(message)"
        :from-other="message.role === 'user' && !isOwn(message)"
        @regenerate="emit('regenerate', message, $event)"
        @again="(id, modelId) => emit('again', id, modelId)"
        @select-version="(id, kind) => emit('select-version', id, kind)"
        @edit-message="emit('edit-message', message, $event)"
        @reattach-file="emit('reattach-file', $event)"
        @retry="emit('retry', message, $event)"
        @retry-task="emit('retry-task', $event)"
        @followup-task="emit('followup-task', $event)"
        @ask-user="emit('ask-user', message, $event)"
        @cancel-task="emit('cancel-task', $event)"
        @false-positive="(text, id) => emit('false-positive', text, id)"
        @report="emit('report', $event)"
        @click-memory="emit('click-memory', $event)"
        @continue="emit('continue', message)"
        @look-deeper="emit('look-deeper', message)"
        @media-job-update="emit('media-job-update', message, $event)"
        @media-job-completed="emit('media-job-completed', message, $event)"
        @media-job-cancel="mediaJobsStore.cancel($event)"
      >
        <template v-if="message.people" #head>
          <MessagePeopleHead :message="message" />
        </template>
        <template v-if="message.people && !isOwn(message)" #avatar>
          <span class="hidden md:block print:hidden">
            <UserAvatar :person="shared.member(personOf(message.people))" />
          </span>
        </template>
        <template v-if="message.people" #foot>
          <MessagePeopleFoot :message="message" />
          <ReplyToAnswer
            :message="message"
            :can-write="canRewrite && !callActive"
            @reply="emit('reply-to', $event)"
          />
        </template>
        <template v-if="isApprovalsEnabled() && approvals.has(message.id)" #approvals>
          <ApprovalCard
            v-for="row in approvals.get(message.id)"
            :key="row.id"
            :approval="row"
            :can-always-allow="row.canAlwaysAllow"
            @approved="emit('approval-approved', $event)"
            @rejected="(id, reason) => emit('approval-rejected', id, reason)"
            @always-allow="emit('approval-always-allow', $event)"
          />
        </template>
        <template v-if="message.role === 'assistant'" #run>
          <RunSteps
            :message-id="message.id"
            :stored-message-id="message.backendMessageId"
            :chat-id="runChatId"
            :streaming="message.isStreaming === true"
          />
        </template>
      </ChatMessage>
      <RunKeepGoing
        v-if="message.role === 'assistant'"
        :message-id="message.id"
        :stored-message-id="message.backendMessageId"
        :busy="busy"
      />
      <ProjectBoardLine
        v-if="message.role === 'assistant' || mayBeTalk(message)"
        :message-id="message.backendMessageId"
        :streaming="message.isStreaming === true"
      />
      <ProjectFullNotice v-if="message.projectFull" />
    </div>
  </template>
</template>

<script setup lang="ts">
import ChatMessage from '@/components/ChatMessage.vue'
import ApprovalCard from '@/components/chat/ApprovalCard.vue'
import MessagePeopleFoot from '@/components/chat/together/MessagePeopleFoot.vue'
import MessagePeopleHead from '@/components/chat/together/MessagePeopleHead.vue'
import UserAvatar from '@/components/common/UserAvatar.vue'
import ReplyToAnswer from '@/components/chat/together/ReplyToAnswer.vue'
import RunKeepGoing from '@/components/chat/run/RunKeepGoing.vue'
import RunSteps from '@/components/chat/run/RunSteps.vue'
import RunStoppedRow from '@/components/chat/run/RunStoppedRow.vue'
import ProjectBoardLine from '@/components/projects/ProjectBoardLine.vue'
import ProjectFullNotice from '@/components/projects/ProjectFullNotice.vue'
import { isApprovalsEnabled } from '@/composables/useApprovalsFeature'
import { useChatRunView } from '@/composables/useChatRunView'
import type { ModelOption } from '@/composables/useModelSelection'
import type { Approval } from '@/services/api/approvalsApi'
import type { UserMemory } from '@/services/api/userMemoriesApi'
import type { StreamingProcessingMetadata } from '@/services/chat/stream/streamTurn'
import {
  useHistoryStore,
  type MediaJobInfo,
  type Message,
  type MessageFile,
} from '@/stores/history'
import { useMediaJobsStore } from '@/stores/mediaJobs'
import { useSharedChatStore } from '@/stores/sharedChat'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { userTextBefore, type MessageGroup } from '@/utils/chatTurns'
import { isOwnTurn, personOf } from '@/utils/messagePeople'
import type { TimelineState, TimelineStep } from '@/utils/processingTimeline'

/**
 * The messages of a chat, grouped by day: each answer with its run steps, its
 * approvals and "Keep going". The page that shows the list handles what the
 * messages ask for.
 */
const props = defineProps<{
  groups: MessageGroup[]
  /** The rows a phone shows during a live call; null when no call runs. */
  liveRows: ReadonlySet<string> | null
  /** Each pending approval of this chat, keyed by the answer it sits in. */
  approvals: Map<string | number, Approval[]>
  runChatId: number | null
  processingStatus: string
  processingMetadata: StreamingProcessingMetadata
  processingTimeline: TimelineState
  isGuestMode: boolean
  /** The viewer may change this conversation. */
  canRewrite: boolean
  /** A live call runs: the messages pause their rewrite actions. */
  callActive: boolean
  /** The chat's memories belong to someone else. */
  foreignMemory: boolean
  /** A turn or run is underway: "Keep going" waits. */
  busy: boolean
}>()

const emit = defineEmits<{
  regenerate: [message: Message, model: ModelOption]
  again: [backendMessageId: number, modelId?: number]
  'select-version': [messageId: number, kind: 'answer' | 'edit']
  'edit-message': [message: Message, text: string]
  'reattach-file': [file: MessageFile]
  retry: [message: Message, content: string]
  'retry-task': [payload: { prompt: string; modelId: number }]
  'followup-task': [prompt: string]
  'ask-user': [message: Message, payload: { nodeId: string; answer: string; skip: boolean }]
  'cancel-task': [nodeId: string]
  'false-positive': [text: string, messageId?: number]
  report: [messageId: number]
  'click-memory': [memory: UserMemory]
  continue: [message: Message]
  'reply-to': [message: Message]
  'look-deeper': [message: Message]
  'media-job-update': [message: Message, job: MediaJobInfo]
  'media-job-completed': [message: Message, payload: { url: string; type: string }]
  'approval-approved': [id: number]
  'approval-rejected': [id: number, reason: string]
  'approval-always-allow': [id: number]
}>()

/** A message whose run card shows the steps brings none of its own. */
const NO_STEPS: TimelineStep[] = []

const historyStore = useHistoryStore()
const mediaJobsStore = useMediaJobsStore()
const usageTaximeterStore = useUsageTaximeterStore()
const shared = useSharedChatStore()
const { answerParts, stepsOnly, owns: runOwns } = useChatRunView()

/** Somebody else's turn in a chat several people write in: only that person can change it. */
const isOwn = (message: Message): boolean => isOwnTurn(message, shared.readerId)
/**
 * What the reader says to the others gets no answer, so what the board took
 * from it stands under the message itself. Until the message is stored nobody
 * knows which it is, and the line is there to see it happen.
 */
const mayBeTalk = (message: Message): boolean =>
  message.role === 'user' &&
  message.people !== undefined &&
  isOwn(message) &&
  (message.people.amongPeople === true || message.backendMessageId === undefined)
/** An answer nobody asked for is not announced: it shows once the server says that it writes one. */
const isUnasked = (message: Message): boolean =>
  message.people?.unasked === true &&
  message.isStreaming === true &&
  message.parts.every((part) => !part.content) &&
  ['', 'started'].includes(props.processingStatus)
const rowClass = (message: Message): string => {
  if (isUnasked(message)) return 'hidden'
  return props.liveRows && !props.liveRows.has(message.id) ? 'max-md:hidden' : 'contents'
}
/** The status line of the page belongs to the reader's own turn. */
const streamsHere = (message: Message): boolean => message.isStreaming === true && isOwn(message)

/**
 * Only the last answer can be continued: the model picks up the end of the
 * conversation, so an older answer would get text that belongs elsewhere.
 * A guest has no continuation. An answer without a stored row (an incognito
 * chat) keeps the notice and loses the button, in `ChatMessage`.
 */
function canContinue(message: Message): boolean {
  return (
    message.truncated === true &&
    isOwn(message) &&
    !props.busy &&
    !props.isGuestMode &&
    historyStore.messages.at(-1)?.id === message.id
  )
}
</script>
