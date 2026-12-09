<template>
  <form class="space-y-2" data-testid="ask-user-card" @submit.prevent="submit">
    <p v-if="heading" class="text-xs txt-secondary" data-testid="text-ask-user-heading">
      {{ heading }}
    </p>
    <p :id="`${name}-question`" class="text-sm txt-primary">{{ question }}</p>
    <p v-if="readonly" class="text-sm txt-secondary">{{ $t('taskPlan.askReadOnly') }}</p>
    <div
      v-if="options.length > 0"
      role="radiogroup"
      :aria-labelledby="`${name}-question`"
      class="space-y-2"
    >
      <label
        v-for="(option, index) in options"
        :key="`${name}-${index}`"
        class="flex items-center gap-2 text-sm txt-primary"
      >
        <input
          v-model="choice"
          type="radio"
          :name="name"
          :value="index"
          :disabled="readonly"
          :data-testid="`input-ask-user-option-${index}`"
        />
        <span class="font-medium txt-secondary" aria-hidden="true">{{ LETTERS[index] }}</span>
        <span>{{ option }}</span>
        <span v-if="index === recommended" class="text-xs txt-secondary">{{
          $t('taskPlan.recommended')
        }}</span>
      </label>
    </div>
    <textarea
      v-if="allowText"
      v-model="text"
      :disabled="readonly"
      :aria-label="$t('taskPlan.askOwnAnswer')"
      :placeholder="options.length > 0 ? $t('taskPlan.askOwnAnswer') : undefined"
      class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50"
      rows="2"
      data-testid="input-ask-user"
      @keydown.enter.exact.prevent="submit"
    />
    <p v-if="error" class="text-sm text-red-600 dark:text-red-400" role="alert">{{ error }}</p>
    <div v-if="!readonly" class="flex flex-wrap gap-2">
      <button
        type="submit"
        class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
        :disabled="busy"
        data-testid="btn-ask-user-submit"
      >
        {{ submitLabel ?? $t('taskPlan.askSubmit') }}
      </button>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
        :disabled="busy"
        data-testid="btn-ask-user-skip"
        @click="emit('skip')"
      >
        {{ skipLabel ?? $t('taskPlan.askSkip') }}
      </button>
    </div>
  </form>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * One question to the person: options A to E as radio buttons, a field for
 * an answer of their own, and a way to leave the choice to the AI. A typed
 * answer wins over a ticked option. Enter sends.
 */
const props = defineProps<{
  /** Names the radio group; unique on the page. */
  name: string
  question: string
  options: string[]
  /** Index of the option the AI would pick, if it named one. */
  recommended?: number | null
  allowText: boolean
  /** Shown to someone who may read the question but not answer it. */
  readonly?: boolean
  /** A line above the question, such as "Question 1 of 2". */
  heading?: string
  submitLabel?: string
  skipLabel?: string
  busy?: boolean
}>()

const emit = defineEmits<{
  answer: [payload: { option: number | null; text: string | null }]
  skip: []
}>()

const LETTERS = ['A', 'B', 'C', 'D', 'E']

const { t } = useI18n()
const choice = ref<number | null>(null)
const text = ref('')
const error = ref('')

// The next question starts empty.
watch(
  () => props.name,
  () => {
    choice.value = null
    text.value = ''
    error.value = ''
  }
)

function submit(): void {
  if (props.readonly || props.busy) return
  const typed = props.allowText ? text.value.trim() : ''
  if (typed === '' && choice.value === null) {
    error.value = t('taskPlan.askNeedAnswer')
    return
  }
  error.value = ''
  emit(
    'answer',
    typed !== '' ? { option: null, text: typed } : { option: choice.value, text: null }
  )
}
</script>
