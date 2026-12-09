<template>
  <div v-if="card" class="px-4 pt-3" data-testid="run-card" :data-status="card.status">
    <div v-if="live" class="flex flex-col gap-2 text-sm">
      <div class="flex items-center gap-3 min-w-0" role="status" data-testid="run-card-working">
        <BellAlertIcon
          v-if="waiting"
          class="w-5 h-5 flex-shrink-0 text-[var(--status-warning-text)] dark:text-[var(--status-warning)]"
          aria-hidden="true"
        />
        <ResearchSpinner v-else class="w-5 h-5" />
        <span class="font-medium txt-primary truncate" data-testid="text-run-headline">{{
          waiting ? t('chat.run.needsYou') : t('chat.run.working')
        }}</span>
        <span
          class="ml-auto text-xs tabular-nums txt-tertiary flex-shrink-0"
          data-testid="text-run-elapsed"
          aria-hidden="true"
          >{{ elapsed }}</span
        >
      </div>
      <RunPlan v-if="card.plan.length > 0" :items="card.plan" />
      <p
        v-if="activity && !waiting"
        class="text-xs txt-secondary truncate"
        data-testid="text-run-activity"
      >
        {{ activity }}
      </p>
      <p
        v-if="card.summarized"
        class="flex items-center gap-2 text-xs txt-tertiary"
        data-testid="text-run-summarized"
      >
        <span class="h-px flex-1 bg-current opacity-30" aria-hidden="true" />
        {{ t('chat.run.summarized') }}
        <span class="h-px flex-1 bg-current opacity-30" aria-hidden="true" />
      </p>
      <div class="flex justify-end">
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
          :disabled="card.stopping"
          :aria-busy="card.stopping"
          data-testid="btn-run-stop"
          @click="stop"
        >
          {{ card.stopping ? t('chat.run.stopping') : t('chat.run.stop') }}
        </button>
      </div>
    </div>

    <div v-else class="flex flex-col gap-2 text-sm">
      <button
        type="button"
        class="btn-secondary px-2 py-1 rounded-xl text-xs font-medium inline-flex items-center gap-2 self-start max-w-full"
        :aria-expanded="open"
        data-testid="btn-run-steps"
        @click="toggle"
      >
        <CheckCircleIcon
          v-if="card.status === 'completed'"
          class="w-3.5 h-3.5 txt-brand flex-shrink-0"
          aria-hidden="true"
        />
        <StopCircleIcon
          v-else-if="card.status === 'stopped'"
          class="w-3.5 h-3.5 txt-secondary flex-shrink-0"
          aria-hidden="true"
        />
        <ExclamationTriangleIcon
          v-else
          class="w-3.5 h-3.5 text-red-600 dark:text-red-400 flex-shrink-0"
          aria-hidden="true"
        />
        <span class="truncate" data-testid="text-run-summary">{{ summary }}</span>
        <ChevronDownIcon
          class="w-3 h-3 transition-transform flex-shrink-0"
          :class="{ 'rotate-180': open }"
          aria-hidden="true"
        />
      </button>
      <template v-if="open">
        <RunPlan v-if="card.plan.length > 0" :items="card.plan" class="processing-enter" />
        <p v-else-if="!loadingSteps" class="text-xs txt-tertiary" data-testid="text-run-no-plan">
          {{ t('chat.run.noPlan') }}
        </p>
      </template>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  BellAlertIcon,
  CheckCircleIcon,
  ChevronDownIcon,
  ExclamationTriangleIcon,
  StopCircleIcon,
} from '@heroicons/vue/24/outline'
import ResearchSpinner from '@/components/research/ResearchSpinner.vue'
import { formatElapsed } from '@/components/research/researchPhases'
import { useNotification } from '@/composables/useNotification'
import { activityKey, isLive, runDuration } from '@/services/chat/run/runCard'
import { useChatRunsStore } from '@/stores/chatRuns'
import RunPlan from './RunPlan.vue'

/**
 * The run behind an answer the chat worked on in steps. While it works the
 * card shows the plan, what it does right now, a clock and Stop. Once it has
 * ended one muted line stays; opening it shows the plan as it ended.
 *
 * The chat stream feeds the card for the first minutes. After that, and
 * after a reload, the card has the run read by its id until it ends.
 */
const props = defineProps<{
  /** The message's id on this page. */
  messageId: string
  /** The message's id on the server, once it is known. */
  storedMessageId?: number | null
  chatId: number | null
  /** The chat stream still writes this message and feeds the card itself. */
  streaming: boolean
}>()

const TICK_MS = 1000

const { t } = useI18n()
const runs = useChatRunsStore()
const { error: showError } = useNotification()

const open = ref(false)
const loadingSteps = ref(false)
const now = ref(Date.now())
let ticker: ReturnType<typeof setInterval> | null = null
let followed: string | null = null

const card = computed(() => runs.forMessage(props.messageId, props.storedMessageId))
const live = computed(() => card.value !== null && isLive(card.value.status))
const waiting = computed(() => card.value?.status === 'waiting_for_you')

const elapsed = computed(() =>
  card.value === null ? '' : formatElapsed(now.value - card.value.startedAt)
)

const activity = computed(() => {
  const key = card.value === null ? null : activityKey(card.value.activity)
  return key === null ? '' : t(`chat.run.activity.${key}`)
})

const summary = computed(() => {
  const run = card.value
  if (run === null) return ''
  const took = runDuration(run.startedAt, run.finishedAt ?? run.startedAt)
  const duration = t(`chat.run.duration.${took.unit}`, { count: took.value })
  const end =
    run.status === 'completed' || run.status === 'stopped' || run.status === 'budget_used'
      ? run.status
      : 'failed'
  const line = t(`chat.run.end.${end}`, { duration })
  return run.steps > 0 ? `${line} · ${t('chat.run.steps', { count: run.steps })}` : line
})

async function stop(): Promise<void> {
  if (card.value === null) return
  try {
    await runs.stop(card.value.id)
  } catch {
    showError(t('chat.run.stopFailed'))
  }
}

async function toggle(): Promise<void> {
  open.value = !open.value
  if (!open.value || card.value === null || card.value.plan.length > 0) return
  loadingSteps.value = true
  try {
    await runs.loadSteps(card.value.id)
  } catch {
    // The line above already says how the run ended; its plan is extra.
  } finally {
    loadingSteps.value = false
  }
}

function unfollow(): void {
  if (followed !== null) runs.unfollow(followed)
  followed = null
}

watch(
  () => props.chatId,
  (chatId) => {
    if (chatId !== null) void runs.openChat(chatId)
  },
  { immediate: true }
)

watch(
  () => (live.value && !props.streaming ? (card.value?.id ?? null) : null),
  (id) => {
    if (id === followed) return
    unfollow()
    if (id !== null) {
      runs.follow(id)
      followed = id
    }
  },
  { immediate: true }
)

watch(
  live,
  (isOn) => {
    if (isOn && ticker === null) {
      now.value = Date.now()
      ticker = setInterval(() => (now.value = Date.now()), TICK_MS)
    } else if (!isOn && ticker !== null) {
      clearInterval(ticker)
      ticker = null
    }
  },
  { immediate: true }
)

onUnmounted(() => {
  unfollow()
  if (ticker !== null) clearInterval(ticker)
})
</script>
