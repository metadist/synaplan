<template>
  <div
    v-if="current"
    class="surface-card rounded-xl border border-light-border/30 dark:border-dark-border/20 p-3 max-w-xl"
    data-testid="run-questions"
  >
    <AskUserCard
      :name="`run-question-${run.id}-${current.id}`"
      :question="current.text"
      :options="current.options"
      :recommended="current.recommended"
      :allow-text="current.allowText"
      :multiple="current.multiple"
      :initial="drafts[current.id] ?? null"
      :optional="!last || answered > (drafts[current.id] ? 1 : 0)"
      :submit-label="last ? undefined : $t('chat.run.question.next')"
      :busy="sending"
      @change="keep"
      @answer="forward"
      @skip="forward"
    >
      <template v-if="questions.length > 1" #corner>
        <div
          class="flex flex-shrink-0 items-center gap-1"
          data-ask-user-keep-focus
          data-testid="run-question-nav"
        >
          <button
            type="button"
            class="icon-ghost p-1 rounded-lg disabled:opacity-40"
            :disabled="at === 0 || sending"
            :aria-label="$t('chat.run.question.previous')"
            data-testid="btn-run-question-previous"
            @click="at -= 1"
          >
            <ChevronLeftIcon class="h-4 w-4" />
          </button>
          <span
            class="text-xs txt-secondary tabular-nums whitespace-nowrap"
            aria-live="polite"
            data-testid="text-run-question-position"
          >
            {{ $t('chat.run.question.position', { current: at + 1, total: questions.length }) }}
          </span>
          <button
            type="button"
            class="icon-ghost p-1 rounded-lg disabled:opacity-40"
            :disabled="last || sending"
            :aria-label="$t('chat.run.question.forward')"
            data-testid="btn-run-question-forward"
            @click="at += 1"
          >
            <ChevronRightIcon class="h-4 w-4" />
          </button>
        </div>
      </template>
    </AskUserCard>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import AskUserCard, { type AskUserAnswer } from '@/components/chat/AskUserCard.vue'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import type { RunCardState } from '@/services/chat/run/runCard'
import { useChatRunsStore } from '@/stores/chatRuns'
import { RUN_ANSWERS_PREFIX } from '@/services/draftStorage'

/**
 * What a chat run asks its person before it goes on: one question at a
 * time, with arrows to go back and forth, sent together from the last one.
 * A question passed without an answer is left to the run. The run waits
 * until then, with no deadline. What was answered so far, and the question
 * the person is at, survive a reload of the tab.
 */
const props = defineProps<{
  run: RunCardState
}>()

const { t } = useI18n()
const runs = useChatRunsStore()
const { error: showError } = useNotification()

const key = computed(() => `${RUN_ANSWERS_PREFIX}${props.run.id}`)
const drafts = ref<Record<string, AskUserAnswer>>({})
const at = ref(0)
const sending = ref(false)

const questions = computed(() => props.run.questions ?? [])
const current = computed(() => questions.value[at.value] ?? null)
const last = computed(() => at.value >= questions.value.length - 1)
const answered = computed(() => Object.keys(drafts.value).length)

/** Reads what the tab kept; answers for other questions than the ones asked now are dropped. */
function recall(): void {
  drafts.value = {}
  at.value = 0
  try {
    const stored: unknown = JSON.parse(sessionStorage.getItem(key.value) ?? 'null')
    if (typeof stored !== 'object' || stored === null || Array.isArray(stored)) return
    const { at: index, drafts: kept } = stored as { at?: unknown; drafts?: unknown }
    if (typeof kept !== 'object' || kept === null) return
    const known = kept as Record<string, AskUserAnswer>
    if (!Object.keys(known).every((id) => questions.value.some((question) => question.id === id)))
      return
    drafts.value = known
    if (typeof index === 'number' && questions.value[index] !== undefined) at.value = index
  } catch {
    // Without the store a reload starts at the first question again.
  }
}

function remember(): void {
  try {
    if (answered.value === 0 && at.value === 0) sessionStorage.removeItem(key.value)
    else sessionStorage.setItem(key.value, JSON.stringify({ at: at.value, drafts: drafts.value }))
  } catch {
    // Without the store a reload starts at the first question again.
  }
}

function forget(): void {
  drafts.value = {}
  at.value = 0
  remember()
}

watch(key, recall, { immediate: true })
watch(at, remember)

function keep(answer: AskUserAnswer | null): void {
  if (current.value === null) return
  const next = { ...drafts.value }
  if (answer === null) delete next[current.value.id]
  else next[current.value.id] = answer
  drafts.value = next
  remember()
}

async function forward(): Promise<void> {
  if (sending.value) return
  if (!last.value) {
    at.value += 1
    return
  }
  sending.value = true
  try {
    await runs.answer(
      props.run.id,
      questions.value.map((question) => {
        const draft = drafts.value[question.id]
        return draft
          ? { id: question.id, ...draft, skipped: false }
          : { id: question.id, option: null, text: null, skipped: true }
      })
    )
    forget()
  } catch (error) {
    const gone = error instanceof ApiError && error.status === 409
    if (gone) forget()
    showError(t(gone ? 'chat.run.question.gone' : 'chat.run.question.failed'))
  } finally {
    sending.value = false
  }
}
</script>
