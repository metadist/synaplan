<script setup lang="ts">
import { computed, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { useI18n } from 'vue-i18n'
import type { TaskCard } from '@/stores/history'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useNotification } from '@/composables/useNotification'
import type { AIModel, Capability } from '@/types/ai-models'
import AdminErrorDetails from '@/components/AdminErrorDetails.vue'
import AskUserCard from '@/components/chat/AskUserCard.vue'
import RefusalLink from '@/components/chat/run/RefusalLink.vue'
import MessageText from '@/components/MessageText.vue'
import TaskCardMedia from '@/components/multitask/TaskCardMedia.vue'
import ComputeRunCard from '@/components/multitask/ComputeRunCard.vue'
import FolderFetchCard from '@/components/multitask/FolderFetchCard.vue'
import { refusalText } from '@/services/chat/run/runSteps'
import { withoutMediaTokens } from '@/utils/placeholderReply'

const props = defineProps<{
  card: TaskCard
  /** Shared/guest views only — logged-in chat must keep memory hover popups. */
  isReadonly?: boolean
}>()

const emit = defineEmits<{
  /** Retry a failed media step with another model (new turn via the Again path). */
  retry: [payload: { prompt: string; modelId: number }]
  /** Stop a running media step (per-card Stop button). */
  cancel: [nodeId: string]
  followup: [prompt: string]
  askUser: [payload: { nodeId: string; answer: string; skip: boolean }]
}>()

const recommendedIndex = computed(() => {
  const at = props.card.askUser?.options.indexOf(props.card.askUser.recommended) ?? -1
  return at >= 0 ? at : null
})

function submitAsk(given: { option: number | null; text: string | null }): void {
  const answer = given.text ?? props.card.askUser?.options[given.option ?? -1] ?? ''
  if (answer !== '') emit('askUser', { nodeId: props.card.nodeId, answer, skip: false })
}

const aiConfigStore = useAiConfigStore()

// A search of the person's own mailbox shares the search card but must not
// read as a web search: it gets its own icon and its own summary.
const isMailSearch = computed(() => props.card.capability === 'email_search')
const searchSummaryKey = computed(() =>
  isMailSearch.value ? 'taskPlan.mailSearchSummary' : 'taskPlan.searchSummary'
)

const iconForKind = computed(() => {
  if (props.card.capability === 'research') return 'heroicons:document-magnifying-glass'
  if (props.card.capability === 'folder_fetch') return 'heroicons:folder'
  if (isMailSearch.value) return 'heroicons:envelope'
  switch (props.card.kind) {
    case 'image':
      return 'mdi:image-outline'
    case 'video':
      return 'mdi:video-outline'
    case 'audio':
      return 'mdi:waveform'
    case 'document':
      return 'mdi:file-document-outline'
    case 'search':
      return 'mdi:web'
    case 'extract':
      return 'mdi:text-box-search-outline'
    case 'email':
      return 'mdi:email-outline'
    case 'folder':
      return 'mdi:folder-outline'
    case 'compute':
      return 'mdi:file-chart-outline'
    default:
      return 'mdi:text-box-outline'
  }
})

// Title prefers a capability-specific label, falling back to the kind.
const title = computed(() => `taskPlan.capability.${props.card.capability}`)

const isMediaKind = computed(() => ['image', 'video', 'audio'].includes(props.card.kind))

// A fetch step can return a picture without itself being an image step.
// The file event records that on mediaType; the card kind stays the step.
const renderedMediaKind = computed(() => {
  const media = (props.card.mediaType ?? '').toLowerCase()
  if (media === 'image' || media === 'video' || media === 'audio') {
    return media
  }
  return props.card.kind
})

const showSkeleton = computed(
  () =>
    isMediaKind.value &&
    !props.card.url &&
    props.card.state !== 'failed' &&
    props.card.state !== 'cancelled'
)

// Stop is wired only for media (MediaCancellationStore). Compute cancellation
// goes through ComputeClient::cancel() on the PHP wait timeout, not this button.
const isComputeKind = computed(() => props.card.kind === 'compute')
// A folder read with its summary renders its own body; an older card without
// one keeps the generic body. A live "reading" summary only belongs to a
// running step: a step that failed without a final summary shows its error.
const folderRead = computed(() => {
  const read = props.card.capability === 'folder_fetch' ? props.card.folderRead : undefined
  return read?.outcome === 'reading' && props.card.state !== 'running' ? undefined : read
})

const canCancel = computed(
  () => !props.isReadonly && isMediaKind.value && props.card.state === 'running'
)

// Live render progress (e.g. Higgsfield video) — a moving bar instead of a
// static spinner. Only meaningful once the backend has reported a percentage.
const showProgress = computed(
  () =>
    isMediaKind.value && props.card.state === 'running' && props.card.progressPercent !== undefined
)

const progressPercent = computed(() =>
  Math.max(0, Math.min(100, Math.round(props.card.progressPercent ?? 0)))
)

const handleCancel = () => {
  emit('cancel', props.card.nodeId)
}

// Render the body as full markdown for text-bearing nodes (chat / summarize /
// translate / rag_query / file_analysis = kind 'text', plus 'extract'). Without
// this the DAG-emitted body shows as raw "**bold**" / "---" / numbered prose
// because the previous template did `{{ card.text }}` inside a plain <p>. The
// other kinds (audio/image/video/document/search) hold short status strings
// where markdown is unnecessary, so we keep the plain text path for them.
const isProseKind = computed(() => ['text', 'extract'].includes(props.card.kind))

// Search cards show a compact summary (query + source count) instead of the
// raw full-text dump produced by BraveSearchService.formatResultsForAI().
// The full results are available via the Sources dropdown on the message body.
const isSearchKind = computed(() => props.card.kind === 'search')

/** What the card prints. A media step's text is an internal token (#2281). */
const bodyText = computed(() => withoutMediaTokens(props.card.text ?? ''))

// Done prose that is already in the chat answer stays in Details only.
// Unique card content, media and streaming cards still show their body.
const hideDuplicateBody = computed(
  () => isProseKind.value && props.card.state === 'done' && props.card.redundant === true
)

// Copy-to-clipboard for completed prose and search cards (#1229). Search cards
// copy their query plus the visible source summary; media cards expose download
// and lightbox actions through TaskCardMedia.
const { t } = useI18n()

const recoveryLine = computed(() => {
  const recovery = props.card.recovery
  if (!recovery || recovery.attempts.length === 0) return ''
  const original = recovery.attempts[0]?.query ?? ''
  if (recovery.matchedQuery && original && recovery.matchedQuery !== original) {
    return t('taskPlan.searchedInstead', { original, matched: recovery.matchedQuery })
  }
  if (recovery.empty) {
    return t('taskPlan.searchedNothing', {
      queries: recovery.attempts.map((attempt) => attempt.query).join(', '),
    })
  }
  return ''
})

/** A research step pauses the run like an approval, but nobody has to decide anything. */
const researchRunning = computed(
  () => props.card.capability === 'research' && props.card.state === 'waiting_approval'
)

const stateLabel = computed(() =>
  researchRunning.value
    ? t('taskPlan.state.researchRunning')
    : t(`taskPlan.state.${props.card.state}`)
)
const { success: notifySuccess, error: notifyError } = useNotification()
const copyContent = computed(() => {
  if (props.card.state !== 'done') return ''
  if (isProseKind.value) return props.card.text?.trim() ?? ''
  if (!isSearchKind.value) return ''

  const content: string[] = []
  if (props.card.query) content.push(props.card.query)
  const resultsCount = props.card.resultsCount ?? 0
  if (resultsCount > 0) {
    content.push(t(searchSummaryKey.value, { count: resultsCount }, resultsCount))
  }
  return content.join('\n')
})
const canCopy = computed(() => copyContent.value.length > 0)
const copyText = async () => {
  try {
    await navigator.clipboard.writeText(copyContent.value)
    notifySuccess(t('taskPlan.copied'))
  } catch {
    notifyError(t('taskPlan.copyFailed'))
  }
}

// Model tag matching this card's media kind — the pool the retry button picks from.
const retryTag = computed((): Capability | null => {
  switch (props.card.kind) {
    case 'image':
      return 'TEXT2PIC'
    case 'video':
      return 'TEXT2VID'
    case 'audio':
      return 'TEXT2SOUND'
    default:
      return null
  }
})

// Next model in the BRANKING-sorted list after the user's default for this
// capability (round-robin, mirroring useModelSelection.predictedModel). The
// failed step ran the default model, so "next" is the most useful retry pick.
// A single-model pool offers nothing: "retry" there would re-run the very
// model that just failed, which is misleading on non-transient failures.
const retryModel = computed((): AIModel | null => {
  const tag = retryTag.value
  if (!tag) return null

  const options = [...(aiConfigStore.models[tag] ?? [])].sort((a, b) => b.rating - a.rating)
  if (options.length <= 1) return null

  const defaultId = aiConfigStore.defaults[tag]
  const idx = options.findIndex((m) => m.id === defaultId)
  return options[(idx + 1) % options.length]
})

const canRetry = computed(
  () =>
    !props.isReadonly &&
    props.card.state === 'failed' &&
    !!props.card.prompt &&
    retryModel.value !== null
)

const handleRetry = () => {
  if (!props.card.prompt || !retryModel.value) return
  emit('retry', { prompt: props.card.prompt, modelId: retryModel.value.id })
}

const detailsOpen = ref(false)
const showFullOutput = ref(false)
const durationLabel = computed(() => {
  if (typeof props.card.durationMs !== 'number') return ''
  const seconds = Math.max(1, Math.round(props.card.durationMs / 1000))
  return t('taskPlan.duration', { seconds }, seconds)
})
// A step that did not run repeats its refusal as the output, link included.
// The output of any other step is text the step produced, and stays as it is.
const refusal = computed(() => refusalText(props.card.error ?? ''))
const output = computed(() => {
  const text = withoutMediaTokens(props.card.stepOutput ?? '')
  return props.card.state === 'failed' || props.card.state === 'skipped'
    ? refusalText(text)
    : { text, link: null }
})
const outputText = computed(() => output.value.text)
// A step after a media step gets that step's token as its input.
const inputText = computed(() => withoutMediaTokens(props.card.stepInput ?? ''))
const outputShown = computed(() =>
  showFullOutput.value || outputText.value.length <= 800
    ? outputText.value
    : outputText.value.slice(0, 800)
)
</script>

<template>
  <div
    class="task-card rounded-xl border p-3 transition-colors overflow-visible"
    :class="{
      'task-card--pending': card.state === 'pending',
      'task-card--running': card.state === 'running',
      'task-card--done': card.state === 'done',
      'task-card--failed': card.state === 'failed',
      'task-card--skipped': card.state === 'skipped',
      'task-card--cancelled': card.state === 'cancelled',
    }"
    :data-testid="`task-card-${card.nodeId}`"
    :data-state="card.state"
  >
    <!-- Header: icon + title + state -->
    <div class="flex items-center gap-2 mb-1">
      <Icon :icon="iconForKind" class="w-4 h-4 flex-shrink-0 txt-secondary" />
      <span class="text-sm font-medium txt-primary flex-1 truncate">
        {{ card.query || $t(title, $t(`taskPlan.kind.${card.kind}`)) }}
      </span>

      <button
        v-if="canCancel"
        type="button"
        class="pill text-xs whitespace-nowrap"
        data-testid="task-card-stop"
        @click="handleCancel"
      >
        <Icon icon="mdi:stop" class="w-4 h-4" />
        <span class="font-medium">{{ $t('taskPlan.stop') }}</span>
      </button>

      <button
        v-if="canCopy"
        type="button"
        class="p-1 rounded-xl txt-muted hover:txt-primary transition-colors"
        :aria-label="$t('taskPlan.copyText')"
        :title="$t('taskPlan.copyText')"
        data-testid="task-card-copy"
        @click="copyText"
      >
        <Icon icon="mdi:content-copy" class="w-4 h-4" />
      </button>

      <button
        type="button"
        class="pill text-xs whitespace-nowrap shrink-0"
        :aria-expanded="detailsOpen"
        data-testid="task-card-details-toggle"
        @click="detailsOpen = !detailsOpen"
      >
        <Icon :icon="detailsOpen ? 'mdi:chevron-up' : 'mdi:chevron-down'" class="w-4 h-4" />
        <span class="font-medium">{{ $t('taskPlan.details') }}</span>
      </button>

      <span class="flex items-center gap-1 text-xs">
        <Icon
          v-if="card.state === 'running'"
          icon="mdi:loading"
          class="w-4 h-4 animate-spin"
          style="color: var(--brand)"
        />
        <Icon
          v-else-if="card.state === 'done'"
          icon="mdi:check-circle"
          class="w-4 h-4"
          style="color: var(--success, #16a34a)"
        />
        <Icon
          v-else-if="card.state === 'failed'"
          icon="mdi:alert-circle-outline"
          class="w-4 h-4"
          style="color: var(--danger, #dc2626)"
        />
        <Icon
          v-else-if="card.state === 'skipped'"
          icon="mdi:minus-circle-outline"
          class="w-4 h-4 txt-muted"
        />
        <Icon
          v-else-if="researchRunning"
          icon="mdi:loading"
          class="w-4 h-4 animate-spin"
          style="color: var(--brand)"
        />
        <Icon
          v-else-if="card.state === 'waiting_approval'"
          icon="mdi:hand-back-right-outline"
          class="w-4 h-4 text-[var(--brand)]"
        />
        <Icon
          v-else-if="card.state === 'cancelled'"
          icon="mdi:stop-circle-outline"
          class="w-4 h-4 txt-muted"
        />
        <Icon v-else icon="mdi:clock-outline" class="w-4 h-4 txt-muted" />
        <span class="txt-muted">{{ stateLabel }}</span>
      </span>
    </div>

    <p
      v-if="card.retryingModel && card.state === 'running'"
      class="text-sm txt-secondary break-words mb-2"
      data-testid="task-card-trying-another-model"
    >
      {{ $t('taskPlan.tryingAnotherModel') }}
    </p>
    <p
      v-else-if="card.retrying && card.state === 'running'"
      class="text-sm txt-secondary break-words mb-2"
      data-testid="task-card-searching-again"
    >
      {{ $t('taskPlan.searchingAgain') }}
    </p>
    <p
      v-else-if="recoveryLine"
      class="text-sm txt-secondary break-words mb-2"
      data-testid="task-card-recovery"
    >
      {{ recoveryLine }}
    </p>

    <!-- Live render progress (video/image) -->
    <div v-if="showProgress" class="task-card__progress mb-2" data-testid="task-card-progress">
      <div class="task-card__progress-track">
        <div class="task-card__progress-fill" :style="{ width: `${progressPercent}%` }" />
      </div>
      <div class="flex items-center justify-between text-xs txt-muted mt-1">
        <span>{{ $t('taskPlan.rendering') }}</span>
        <span>{{ progressPercent }}%</span>
      </div>
    </div>

    <!-- Body -->
    <ComputeRunCard
      v-if="isComputeKind"
      :card="card"
      :is-readonly="isReadonly"
      @followup="emit('followup', $event)"
    />

    <FolderFetchCard v-else-if="folderRead" :read="folderRead" />

    <div v-else-if="card.state === 'failed'" class="space-y-2">
      <!-- Specific backend error when available, generic copy otherwise -->
      <p class="text-sm txt-muted break-words whitespace-pre-wrap" data-testid="task-card-error">
        {{ refusal.text || $t('taskPlan.failedBody') }}
      </p>
      <RefusalLink
        v-if="refusal.link"
        :link="refusal.link"
        class="inline-block"
        data-testid="link-task-card-refusal"
      />
      <AdminErrorDetails
        :debug="card.errorDebug"
        details-test-id="btn-task-card-error-details"
        debug-test-id="task-card-error-debug"
      />
      <button
        v-if="canRetry"
        type="button"
        class="pill text-xs whitespace-nowrap"
        data-testid="task-card-retry"
        @click="handleRetry"
      >
        <Icon icon="mdi:refresh" class="w-4 h-4" />
        <span class="font-medium">
          {{ $t('taskPlan.retryWith', { model: retryModel?.name ?? '' }) }}
        </span>
      </button>
    </div>

    <!-- Skipped: show the dependency reason when the backend provided one -->
    <div v-else-if="card.state === 'skipped' && card.error" class="space-y-2">
      <p class="text-sm txt-muted break-words" data-testid="task-card-skipped">
        {{ refusal.text }}
      </p>
      <RefusalLink
        v-if="refusal.link"
        :link="refusal.link"
        class="inline-block"
        data-testid="link-task-card-refusal"
      />
    </div>

    <p v-else-if="researchRunning" class="text-sm txt-secondary" data-testid="task-card-research">
      {{ $t('taskPlan.researchContinues') }}
    </p>

    <AskUserCard
      v-if="card.askUser && card.state === 'waiting_approval'"
      :name="`ask-user-${card.nodeId}`"
      :question="card.askUser.question"
      :options="card.askUser.options"
      :recommended="recommendedIndex"
      :allow-text="card.askUser.allowText"
      :readonly="isReadonly"
      skippable
      @answer="submitAsk"
      @skip="emit('askUser', { nodeId: card.nodeId, answer: '', skip: true })"
    />

    <!-- Cancelled by the user: neutral note, no error styling -->
    <div
      v-else-if="card.state === 'cancelled'"
      class="text-sm txt-muted break-words"
      data-testid="task-card-cancelled"
    >
      {{ $t('taskPlan.cancelledBody') }}
    </div>

    <template v-else-if="!folderRead">
      <!-- Search card: compact summary (query + source count). The full results
           are shown in the Sources dropdown on the message body, so the card only
           needs a one-liner — QA feedback PR #1076 points 2 & 4. -->
      <div v-if="isSearchKind && card.state === 'done'" class="task-card__body text-sm txt-muted">
        <span v-if="card.query && card.resultsCount" data-testid="task-card-search-summary">
          {{ $t(searchSummaryKey, { count: card.resultsCount }, card.resultsCount) }}
        </span>
        <span v-else-if="card.query">{{ card.query }}</span>
      </div>

      <!-- Streaming / unique text. Duplicate answer text lives under Details. -->
      <div
        v-if="!isSearchKind && bodyText && !hideDuplicateBody"
        class="task-card__body text-sm txt-primary break-words"
      >
        <MessageText
          v-if="isProseKind"
          :content="bodyText"
          :is-streaming="card.state === 'running'"
          :readonly="isReadonly"
        />
        <p v-else class="whitespace-pre-wrap">{{ bodyText }}</p>
        <span v-if="card.state === 'running'" class="task-card__cursor" aria-hidden="true">▍</span>
      </div>

      <!-- Resolved media: never collapsed; download + image lightbox (#1229) -->
      <TaskCardMedia v-if="card.url" :kind="renderedMediaKind" :url="card.url" />

      <!-- Media skeleton while waiting -->
      <div
        v-else-if="showSkeleton"
        class="task-card__skeleton mt-2 rounded-lg"
        :class="card.kind === 'audio' ? 'h-10' : 'h-40'"
      />

      <p
        v-if="card.state === 'running' && isMediaKind && !card.url"
        class="text-sm txt-muted mt-2 leading-relaxed"
        data-testid="task-card-background-hint"
      >
        {{ $t('message.mediaJob.backgroundHint') }}
      </p>
    </template>

    <div v-if="detailsOpen" class="mt-2 space-y-2" data-testid="task-card-details">
      <p class="text-xs txt-secondary">
        {{ $t(`taskPlan.state.${card.state}`) }}
        <span v-if="durationLabel"> · {{ durationLabel }}</span>
      </p>
      <p v-if="!inputText && !outputText" class="text-sm txt-secondary">
        {{ $t('taskPlan.noDetails') }}
      </p>
      <div v-if="inputText">
        <p class="text-xs font-medium txt-secondary mb-1">{{ $t('taskPlan.input') }}</p>
        <pre
          class="text-xs txt-primary whitespace-pre-wrap break-words surface-chip p-2 rounded-xl"
          >{{ inputText }}</pre>
      </div>
      <div v-if="outputText">
        <p class="text-xs font-medium txt-secondary mb-1">{{ $t('taskPlan.output') }}</p>
        <pre
          class="text-xs txt-primary whitespace-pre-wrap break-words surface-chip p-2 rounded-xl"
          >{{ outputShown }}</pre>
        <RefusalLink
          v-if="output.link"
          :link="output.link"
          class="inline-block mt-1"
          data-testid="link-task-card-output"
        />
        <button
          v-if="outputText.length > 800"
          type="button"
          class="btn-secondary mt-1 px-3 py-2 rounded-xl text-xs font-medium"
          data-testid="task-card-output-more"
          @click="showFullOutput = !showFullOutput"
        >
          {{ showFullOutput ? $t('taskPlan.showLess') : $t('taskPlan.showMore') }}
        </button>
        <p v-if="card.stepOutputTruncated" class="text-xs txt-secondary mt-1">
          {{ $t('taskPlan.outputTruncated') }}
        </p>
      </div>
    </div>
  </div>
</template>

<style scoped>
.task-card {
  position: relative;
  z-index: 0;
  overflow: visible;
  background: var(--surface-card, rgba(127, 127, 127, 0.04));
  border-color: var(--border-color, rgba(127, 127, 127, 0.2));
}
.task-card:hover,
.task-card:focus-within {
  z-index: 20;
}
.task-card--running {
  border-color: var(--brand);
}
.task-card--failed {
  border-color: var(--danger, #dc2626);
}
.task-card--pending,
.task-card--skipped,
.task-card--cancelled {
  opacity: 0.7;
}

.task-card__progress-track {
  width: 100%;
  height: 6px;
  border-radius: 9999px;
  overflow: hidden;
  background: var(--surface-card, rgba(127, 127, 127, 0.18));
}
.task-card__progress-fill {
  height: 100%;
  border-radius: 9999px;
  background: var(--brand);
  transition: width 0.4s ease;
}

.task-card__cursor {
  animation: task-blink 1s steps(2, start) infinite;
}
@keyframes task-blink {
  to {
    visibility: hidden;
  }
}

.task-card__skeleton {
  background: linear-gradient(
    90deg,
    rgba(127, 127, 127, 0.08) 25%,
    rgba(127, 127, 127, 0.18) 37%,
    rgba(127, 127, 127, 0.08) 63%
  );
  background-size: 400% 100%;
  animation: task-shimmer 1.4s ease infinite;
}
@keyframes task-shimmer {
  0% {
    background-position: 100% 50%;
  }
  100% {
    background-position: 0 50%;
  }
}
</style>
