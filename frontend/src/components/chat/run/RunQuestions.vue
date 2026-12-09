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
      :heading="
        questions.length > 1
          ? $t('chat.run.question.position', { current: index + 1, total: questions.length })
          : undefined
      "
      :submit-label="last ? undefined : $t('chat.run.question.next')"
      :skip-label="$t('chat.run.question.youDecide')"
      :busy="sending"
      @answer="take({ id: current.id, option: $event.option, text: $event.text, skipped: false })"
      @skip="take({ id: current.id, option: null, text: null, skipped: true })"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AskUserCard from '@/components/chat/AskUserCard.vue'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import type { ChatRunAnswer } from '@/services/api/chatRunApi'
import type { RunCardState } from '@/services/chat/run/runCard'
import { useChatRunsStore } from '@/stores/chatRuns'

/**
 * What a chat run asks its person before it goes on: one question at a
 * time, sent together after the last one. The run waits until then, with
 * no deadline. What was answered so far survives a reload of the tab.
 */
const props = defineProps<{
  run: RunCardState
}>()

const { t } = useI18n()
const runs = useChatRunsStore()
const { error: showError } = useNotification()

const key = computed(() => `synaplan.runAnswers.${props.run.id}`)
const answers = ref<ChatRunAnswer[]>([])
const sending = ref(false)

const questions = computed(() => props.run.questions ?? [])
const index = computed(() => Math.min(answers.value.length, questions.value.length - 1))
const current = computed(() => questions.value[index.value] ?? null)
const last = computed(() => index.value === questions.value.length - 1)

function remembered(): ChatRunAnswer[] {
  try {
    const stored: unknown = JSON.parse(sessionStorage.getItem(key.value) ?? '[]')
    if (!Array.isArray(stored)) return []
    // Answers kept for other questions than the ones asked now are dropped.
    const kept = stored as ChatRunAnswer[]
    return kept.every((answer, at) => answer?.id === questions.value[at]?.id) &&
      kept.length < questions.value.length
      ? kept
      : []
  } catch {
    return []
  }
}

function remember(): void {
  try {
    if (answers.value.length === 0) sessionStorage.removeItem(key.value)
    else sessionStorage.setItem(key.value, JSON.stringify(answers.value))
  } catch {
    // Without the store a reload starts at the first question again.
  }
}

watch(
  key,
  () => {
    answers.value = remembered()
  },
  { immediate: true }
)

async function take(answer: ChatRunAnswer): Promise<void> {
  if (sending.value) return
  if (!last.value) {
    answers.value = [...answers.value, answer]
    remember()
    return
  }
  sending.value = true
  try {
    await runs.answer(props.run.id, [...answers.value, answer])
    answers.value = []
    remember()
  } catch (error) {
    const gone = error instanceof ApiError && error.status === 409
    if (gone) {
      answers.value = []
      remember()
    }
    showError(t(gone ? 'chat.run.question.gone' : 'chat.run.question.failed'))
  } finally {
    sending.value = false
  }
}
</script>
