<template>
  <form ref="form" class="space-y-3" data-testid="ask-user-card" @submit.prevent="submit">
    <div class="space-y-1">
      <p v-if="heading" class="text-xs txt-secondary" data-testid="text-ask-user-heading">
        {{ heading }}
      </p>
      <p :id="`${name}-question`" class="text-sm font-medium txt-primary">{{ question }}</p>
      <p v-if="readonly" class="text-sm txt-secondary">{{ $t('taskPlan.askReadOnly') }}</p>
    </div>
    <div
      v-if="options.length > 0"
      role="radiogroup"
      :aria-labelledby="`${name}-question`"
      class="flex flex-col gap-1.5"
    >
      <label
        v-for="(option, index) in options"
        :key="`${name}-${index}`"
        :class="[ROW, readonly ? 'opacity-60' : 'cursor-pointer hover-surface']"
      >
        <input
          v-model="choice"
          type="radio"
          class="sr-only"
          :name="name"
          :value="index"
          :disabled="readonly"
          :data-testid="`input-ask-user-option-${index}`"
        />
        <span :class="LETTER" aria-hidden="true">{{ LETTERS[index] }}</span>
        <span class="flex-1 min-w-0 break-words">{{ option }}</span>
        <span
          v-if="index === recommended"
          class="flex-shrink-0 rounded-full px-2 py-0.5 text-xs bg-[var(--status-info-muted)] text-[var(--status-info-text)]"
        >
          {{ $t('taskPlan.recommended') }}
        </span>
      </label>
      <label
        v-if="allowText"
        :key="`${name}-own`"
        :class="[ROW, readonly ? 'opacity-60' : 'cursor-pointer hover-surface']"
      >
        <input
          v-model="choice"
          type="radio"
          class="sr-only"
          :name="name"
          :value="OWN"
          :disabled="readonly"
          data-testid="input-ask-user-option-own"
        />
        <span :class="LETTER" aria-hidden="true">{{ LETTERS[options.length] }}</span>
        <span class="flex-1 min-w-0">{{ $t('taskPlan.askOwnAnswer') }}</span>
      </label>
    </div>
    <textarea
      v-if="typing"
      ref="field"
      v-model="text"
      :disabled="readonly"
      :aria-label="$t('taskPlan.askOwnPlaceholder')"
      :placeholder="$t('taskPlan.askOwnPlaceholder')"
      class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50"
      rows="2"
      maxlength="1000"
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
        v-if="skippable"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
        :disabled="busy"
        data-testid="btn-ask-user-skip"
        @click="emit('skip')"
      >
        {{ $t('taskPlan.askSkip') }}
      </button>
    </div>
  </form>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * One question to the person. The options are rows to pick from, lettered
 * A to E; where an answer of their own is allowed, the last row is
 * "Something else", and only picking it opens the field to type in. A
 * question without options is the field alone. Enter sends.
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
  /** Offers "Skip" beside the answer. */
  skippable?: boolean
  busy?: boolean
}>()

const emit = defineEmits<{
  answer: [payload: { option: number | null; text: string | null }]
  skip: []
}>()

const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F']
/** The radio value of "Something else". */
const OWN = -1

const ROW =
  'group flex items-center gap-3 px-3 py-2 rounded-xl border border-light-border/30 dark:border-dark-border/20 ' +
  'text-sm txt-primary transition-colors has-[:checked]:border-[var(--brand)] ' +
  'has-[:checked]:bg-[var(--brand-alpha-light)] has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-[var(--brand)]'
const LETTER =
  'flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border border-light-border/30 ' +
  'dark:border-dark-border/20 text-xs font-medium txt-secondary group-has-[:checked]:border-transparent ' +
  'group-has-[:checked]:bg-[var(--brand)] group-has-[:checked]:text-[var(--on-brand)]'

const { t } = useI18n()
const choice = ref<number | null>(null)
const text = ref('')
const error = ref('')
const field = ref<HTMLTextAreaElement | null>(null)
const form = ref<HTMLFormElement | null>(null)

const typing = computed(
  () => props.allowText && (props.options.length === 0 || choice.value === OWN)
)

// The next question starts empty, with the keyboard on its first answer.
watch(
  () => props.name,
  async () => {
    choice.value = null
    text.value = ''
    error.value = ''
    await nextTick()
    form.value?.querySelector<HTMLElement>('input:not(:disabled), textarea:not(:disabled)')?.focus()
  }
)

// Picking "Something else" puts the cursor into its field.
watch(choice, async (picked) => {
  error.value = ''
  if (picked !== OWN) return
  await nextTick()
  field.value?.focus()
})

function submit(): void {
  if (props.readonly || props.busy) return
  const typed = typing.value ? text.value.trim() : ''
  if (typing.value ? typed === '' : choice.value === null) {
    error.value = t('taskPlan.askNeedAnswer')
    return
  }
  error.value = ''
  emit(
    'answer',
    typing.value ? { option: null, text: typed } : { option: choice.value, text: null }
  )
}
</script>
