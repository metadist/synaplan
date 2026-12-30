<template>
  <form
    class="surface-card rounded-xl p-5 space-y-3 mb-6"
    data-testid="form-describe-agent"
    @submit.prevent="create"
  >
    <label class="block space-y-1">
      <span class="block txt-primary font-medium">{{ $t('assistants.describe.title') }}</span>
      <span class="block txt-secondary text-sm">{{ $t('assistants.describe.hint') }}</span>
      <textarea
        ref="field"
        v-model="text"
        rows="3"
        :maxlength="MAX_LENGTH"
        :readonly="creating"
        class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="input-describe-agent"
        @keydown.enter="onEnter"
      />
    </label>
    <div class="flex flex-wrap items-center gap-2" data-testid="list-describe-examples">
      <span class="txt-secondary text-sm">{{ $t('assistants.describe.examples') }}</span>
      <button
        v-for="example in EXAMPLES"
        :key="example"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium text-left"
        :disabled="creating"
        :data-testid="`btn-describe-example-${example}`"
        @click="use(example)"
      >
        {{ $t(`assistants.describe.example.${example}`) }}
      </button>
    </div>
    <p
      v-if="failed"
      class="text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-describe-failed"
    >
      {{ $t(`assistants.describe.${failed}`) }}
    </p>
    <div class="flex flex-wrap items-center gap-3">
      <button
        type="submit"
        class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
        :disabled="creating || text.trim() === ''"
        data-testid="btn-describe-create"
      >
        {{ creating ? $t('assistants.describe.creating') : $t('assistants.create') }}
      </button>
      <p class="txt-secondary text-sm">{{ $t('assistants.describe.nothingRuns') }}</p>
    </div>
  </form>
</template>

<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ensureAccountTimezone } from '@/composables/useAccountTimezone'
import { agentsApi, type DescribedAgent } from '@/services/api/agentsApi'
import { ApiError } from '@/services/api/httpClient'
import { browserTimezone } from '@/utils/zonedDay'

const MAX_LENGTH = 2000
const EXAMPLES = ['news', 'contracts', 'invoices'] as const

const emit = defineEmits<{
  created: [agent: DescribedAgent]
}>()

const { t } = useI18n()
const field = ref<HTMLTextAreaElement | null>(null)
const text = ref('')
/** The page around it keeps the person here until the agent is there. */
const creating = defineModel<boolean>('creating', { default: false })
const failed = ref<'' | 'failed' | 'tooMany'>('')

/** Whether there is something to lose here. An example is one press away again. */
function hasOwnText(): boolean {
  const written = text.value.trim()
  return (
    written !== '' && !EXAMPLES.some((name) => t(`assistants.describe.example.${name}`) === written)
  )
}
defineExpose({ hasOwnText })

async function use(example: (typeof EXAMPLES)[number]): Promise<void> {
  text.value = t(`assistants.describe.example.${example}`)
  await nextTick()
  field.value?.focus()
}

/** As in the chat: Enter sends, Shift+Enter starts a new line. */
function onEnter(event: KeyboardEvent): void {
  if (event.shiftKey || event.isComposing || event.keyCode === 229) return
  event.preventDefault()
  void create()
}

async function create(): Promise<void> {
  const sentence = text.value.trim()
  if (sentence === '' || creating.value) return
  creating.value = true
  failed.value = ''
  try {
    const zone = await ensureAccountTimezone()
    emit('created', await agentsApi.describe(sentence, zone?.tz ?? browserTimezone()))
  } catch (error) {
    failed.value = error instanceof ApiError && error.status === 429 ? 'tooMany' : 'failed'
  } finally {
    creating.value = false
  }
}
</script>
