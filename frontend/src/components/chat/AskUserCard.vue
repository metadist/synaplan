<template>
  <form ref="form" class="space-y-3" data-testid="ask-user-card" @submit.prevent="submit">
    <div class="flex items-start gap-3">
      <div class="flex-1 min-w-0 space-y-1">
        <p v-if="heading" class="text-xs txt-secondary" data-testid="text-ask-user-heading">
          {{ heading }}
        </p>
        <p :id="`${name}-question`" class="text-sm font-medium txt-primary">{{ question }}</p>
        <p v-if="readonly" class="text-sm txt-secondary">{{ $t('taskPlan.askReadOnly') }}</p>
        <p v-else-if="multiple" class="text-xs txt-secondary" data-testid="text-ask-user-several">
          {{ $t('taskPlan.askSeveral') }}
        </p>
      </div>
      <slot name="corner" />
    </div>
    <div
      v-if="options.length > 0"
      :role="multiple ? 'group' : 'radiogroup'"
      :aria-labelledby="`${name}-question`"
      class="flex flex-col gap-1.5"
    >
      <label
        v-for="(option, index) in options"
        :key="`${name}-${index}`"
        :class="[ROW, readonly ? 'opacity-60' : 'cursor-pointer hover-surface']"
      >
        <input
          :type="multiple ? 'checkbox' : 'radio'"
          class="sr-only"
          :name="name"
          :value="index"
          :checked="picked.includes(index)"
          :disabled="readonly"
          :data-testid="`input-ask-user-option-${index}`"
          @change="pick(index)"
        />
        <span :class="multiple ? BOX : LETTER" aria-hidden="true">
          <CheckIcon v-if="multiple" class="h-4 w-4 opacity-0 group-has-[:checked]:opacity-100" />
          <template v-else>{{ LETTERS[index] }}</template>
        </span>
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
          :type="multiple ? 'checkbox' : 'radio'"
          class="sr-only"
          :name="name"
          :value="OWN"
          :checked="picked.includes(OWN)"
          :disabled="readonly"
          data-testid="input-ask-user-option-own"
          @change="pick(OWN)"
        />
        <span :class="multiple ? BOX : LETTER" aria-hidden="true">
          <CheckIcon v-if="multiple" class="h-4 w-4 opacity-0 group-has-[:checked]:opacity-100" />
          <template v-else>{{ LETTERS[options.length] }}</template>
        </span>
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
import { CheckIcon } from '@heroicons/vue/24/outline'

/**
 * One question to the person. The options are rows to pick from, lettered
 * A to E; where an answer of their own is allowed, the last row is
 * "Something else", and only picking it opens the field to type in. A
 * question without options is the field alone. Enter sends.
 *
 * A question that takes several answers shows the rows as boxes to tick,
 * and what is typed under "Something else" stands beside the ticked ones.
 */
export interface AskUserAnswer {
  option: number | null
  text: string | null
  /** The ticked options of a question that takes several. */
  options?: number[]
}

const props = defineProps<{
  /** Names the radio group; unique on the page. */
  name: string
  question: string
  options: string[]
  /** Index of the option the AI would pick, if it named one. */
  recommended?: number | null
  allowText: boolean
  /** Several options may be ticked. */
  multiple?: boolean
  /** Shown to someone who may read the question but not answer it. */
  readonly?: boolean
  /** A line above the question, such as "Question 1 of 2". */
  heading?: string
  submitLabel?: string
  /** What was answered before, when the person comes back to the question. */
  initial?: AskUserAnswer | null
  /** Sending without an answer skips the question instead of asking for one. */
  optional?: boolean
  /** Offers "Skip" beside the answer. */
  skippable?: boolean
  busy?: boolean
}>()

const emit = defineEmits<{
  answer: [payload: AskUserAnswer]
  /** What the answer would be right now; null while there is none. */
  change: [payload: AskUserAnswer | null]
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

/** The tick box of a question that takes several answers. */
const BOX =
  'flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-md border border-light-border/30 ' +
  'dark:border-dark-border/20 group-has-[:checked]:border-transparent ' +
  'group-has-[:checked]:bg-[var(--brand)] group-has-[:checked]:text-[var(--on-brand)]'

const { t } = useI18n()
/** The picked rows: one at most, or any number where several are taken. */
const picked = ref<number[]>([])
const text = ref('')
const error = ref('')
const field = ref<HTMLTextAreaElement | null>(null)
const form = ref<HTMLFormElement | null>(null)

const typing = computed(
  () => props.allowText && (props.options.length === 0 || picked.value.includes(OWN))
)

/** A question starts with what was answered before, or empty. */
function restore(): void {
  const before = props.initial ?? null
  const rows = before?.options ?? (typeof before?.option === 'number' ? [before.option] : [])
  const typed = before?.text ?? ''
  picked.value = typed !== '' && props.options.length > 0 ? [...rows, OWN] : [...rows]
  text.value = typed
  error.value = ''
}
restore()

// Another question: the keyboard goes to its first answer, unless it rests on an arrow that led here.
watch(
  () => props.name,
  async () => {
    const onArrow = document.activeElement?.closest('[data-ask-user-keep-focus]') != null
    restore()
    await nextTick()
    if (onArrow) return
    form.value?.querySelector<HTMLElement>('input:not(:disabled), textarea:not(:disabled)')?.focus()
  }
)

/** The answer as it stands; null while nothing is picked or typed. */
function current(): AskUserAnswer | null {
  const typed = typing.value ? text.value.trim() : ''
  const ticked = picked.value.filter((row) => row !== OWN).sort((a, b) => a - b)
  // "Something else" without a word is no answer yet.
  if (typing.value && typed === '') return null
  if (props.multiple) {
    return ticked.length === 0 && !typing.value
      ? null
      : { option: null, text: typing.value ? typed : null, options: ticked }
  }
  if (typing.value) return { option: null, text: typed }
  return ticked.length === 0 ? null : { option: ticked[0], text: null }
}

watch([picked, text], () => emit('change', current()))

// Picking "Something else" puts the cursor into its field.
async function pick(index: number): Promise<void> {
  error.value = ''
  const had = picked.value.includes(index)
  if (!props.multiple) picked.value = [index]
  else picked.value = had ? picked.value.filter((row) => row !== index) : [...picked.value, index]
  if (index !== OWN || had) return
  await nextTick()
  field.value?.focus()
}

function submit(): void {
  if (props.readonly || props.busy) return
  const answer = current()
  if (answer !== null) {
    error.value = ''
    emit('answer', answer)
  } else if (props.optional) {
    emit('skip')
  } else {
    error.value = t('taskPlan.askNeedAnswer')
  }
}
</script>
