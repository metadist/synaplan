<template>
  <div
    v-if="card"
    class="flex flex-col gap-1 min-w-0 max-w-full text-sm txt-secondary"
    data-testid="run-steps"
    :data-status="card.status"
  >
    <component
      :is="rows.length > 0 ? 'button' : 'div'"
      :type="rows.length > 0 ? 'button' : undefined"
      class="group inline-flex items-center gap-1.5 self-start max-w-full rounded-lg px-1.5 py-0.5 -mx-1.5 text-left"
      :class="rows.length > 0 ? TOGGLE : ''"
      :aria-expanded="rows.length > 0 ? open : undefined"
      :role="rows.length > 0 ? undefined : 'status'"
      data-testid="btn-run-steps"
      @click="rows.length > 0 && (folded = open)"
    >
      <BellAlertIcon
        v-if="waiting"
        class="w-4 h-4 flex-shrink-0 text-[var(--status-warning-text)] dark:text-[var(--status-warning)]"
        aria-hidden="true"
      />
      <span class="truncate" data-testid="text-run-summary">{{ headline }}</span>
      <ChevronDownIcon
        v-if="rows.length > 0"
        class="w-3.5 h-3.5 flex-shrink-0 transition-all"
        :class="[CHEVRON, { 'rotate-180': open }]"
        aria-hidden="true"
      />
    </component>

    <ol
      v-if="open && rows.length > 0"
      class="flex flex-col gap-1 min-w-0"
      data-testid="run-step-list"
    >
      <li v-for="row in rows" :key="row.key" class="min-w-0">
        <RunToolGroup v-if="row.kind === 'group'" :tools="row.tools" />
        <RunStepRow v-else :step="row.step" />
      </li>
    </ol>

    <Transition name="run-working">
      <RunWorking v-if="live && !waiting" :card="card" class="mt-1" />
    </Transition>

    <RunQuestions v-if="card.questions" :run="card" />
  </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { BellAlertIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'
import { isLive, makesMedia, needsPerson } from '@/services/chat/run/runCard'
import { runRows, toolActivity } from '@/services/chat/run/runSteps'
import { useChatRunsStore } from '@/stores/chatRuns'
import RunQuestions from './RunQuestions.vue'
import RunStepRow from './RunStepRow.vue'
import RunToolGroup from './RunToolGroup.vue'
import RunWorking from './RunWorking.vue'
import { CHEVRON, TOGGLE, useTook } from './runStepText'

/**
 * The steps of the run behind an answer, above the answer and without a
 * bubble: what the run thought, said and called. While the run works the
 * list is open and grows. Once it has ended one grey line stays ("Worked
 * 1 min 6 s"); opening it shows the steps again, for as long as the chat
 * exists.
 *
 * While the run works, the bird at work sits below the list (RunWorking).
 *
 * The chat stream feeds the list for the first minutes. After that, and
 * after a reload, the run is read by its id until it ends.
 */
const props = defineProps<{
  /** The message's id on this page. */
  messageId: string
  /** The message's id on the server, once it is known. */
  storedMessageId?: number | null
  chatId: number | null
  /** The chat stream still writes this message and feeds the list itself. */
  streaming: boolean
}>()

const { t } = useI18n()
const runs = useChatRunsStore()
const took = useTook()

/** What the person chose; null until they fold or open the list themselves. */
const folded = ref<boolean | null>(null)
let followed: string | null = null

const card = computed(() => runs.forMessage(props.messageId, props.storedMessageId))
const live = computed(() => card.value !== null && isLive(card.value.status))
const waiting = computed(() => card.value !== null && needsPerson(card.value))
const rows = computed(() => (card.value === null ? [] : runRows(card.value.trail)))
const open = computed(() => (folded.value === null ? live.value : !folded.value))

const headline = computed(() => {
  const run = card.value
  if (run === null) return ''
  if (live.value && run.stopping) return t('chat.run.stopping')
  if (waiting.value) return t('chat.run.needsYou')
  if (makesMedia(run)) return t('chat.run.makingMedia')
  if (live.value) {
    const now = run.calling?.[0]
    if (now === undefined) return t('chat.run.working')
    return now === 'wait_for_media'
      ? t('chat.run.makingMedia')
      : t(`chat.run.now.${toolActivity(now)}`)
  }
  const duration = took((run.finishedAt ?? run.startedAt) - run.startedAt)
  const end =
    run.status === 'completed' || run.status === 'stopped' || run.status === 'budget_used'
      ? run.status
      : 'failed'
  return t(`chat.run.end.${end}`, { duration })
})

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

// A stream that joined the run after a reload has not seen its first steps.
watch(
  () => (live.value && props.streaming ? (card.value?.id ?? null) : null),
  (id) => {
    if (id !== null) {
      runs.catchUp(id).catch(() => {
        // The steps the stream brings from here on are still shown.
      })
    }
  },
  { immediate: true }
)

// A run that took one step called nothing: there are no steps to read.
watch(
  () => {
    const run = card.value
    return run !== null && !isLive(run.status) && !run.trailComplete && run.steps > 1
      ? run.id
      : null
  },
  (id) => {
    if (id !== null) {
      runs.loadSteps(id).catch(() => {
        // The line above already says how the run ended; its steps are extra.
      })
    }
  },
  { immediate: true }
)

onUnmounted(unfollow)
</script>
