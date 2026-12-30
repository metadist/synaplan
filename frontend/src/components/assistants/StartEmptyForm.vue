<template>
  <form
    class="surface-card rounded-xl p-5 space-y-5"
    data-testid="form-start-empty"
    @submit.prevent="create"
  >
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
      :disabled="creating"
      data-testid="btn-start-back"
      @click="emit('back')"
    >
      {{ $t('templates.back') }}
    </button>
    <label class="block space-y-1">
      <span class="block txt-primary font-medium">{{ $t('assistants.start.task') }}</span>
      <span class="block txt-secondary text-sm">{{ $t('assistants.start.taskHint') }}</span>
      <textarea
        ref="taskField"
        v-model="task"
        rows="4"
        :maxlength="MAX_TASK_LENGTH"
        :readonly="creating"
        class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="input-start-task"
      />
    </label>
    <template v-if="tasksEnabled">
      <ChoiceCards
        v-model="place"
        name="place"
        :label="$t('assistants.start.place')"
        :options="places"
      />
      <div v-if="place === 'schedule'" class="@container space-y-4">
        <ScheduleTimeFields v-model="time" />
        <DeliveryChoice v-model="delivery" />
      </div>
    </template>
    <label class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.name') }}</span>
      <input
        :value="ownName ?? suggestedName"
        maxlength="128"
        :placeholder="$t('assistants.namePlaceholder')"
        :readonly="creating"
        class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="input-start-name"
        @input="ownName = ($event.target as HTMLInputElement).value"
        @blur="ownName = ownName?.trim() || null"
      />
    </label>
    <p
      v-if="failed"
      class="text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-start-failed"
    >
      {{ $t('assistants.start.failed') }}
    </p>
    <div class="flex flex-wrap items-center gap-3">
      <button
        type="submit"
        class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
        :disabled="creating || !complete"
        data-testid="btn-start-create"
      >
        {{ creating ? $t('assistants.describe.creating') : $t('assistants.create') }}
      </button>
      <p class="txt-secondary text-sm">{{ $t('assistants.describe.nothingRuns') }}</p>
    </div>
  </form>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ChoiceCards from '@/components/config/ChoiceCards.vue'
import DeliveryChoice from '@/components/config/DeliveryChoice.vue'
import { ensureAccountTimezone } from '@/composables/useAccountTimezone'
import { isSavedTasksEnabled } from '@/composables/useSavedTasksFeature'
import {
  agentsApi,
  emptyAgentDraft,
  type AgentDraft,
  type DescribedAgent,
} from '@/services/api/agentsApi'
import { inboundEmailHandlersApi } from '@/services/api/inboundEmailHandlersApi'
import type { SavedTaskDeliveryChoice } from '@/services/api/savedTasksApi'
import { derivedTexts } from '@/utils/agentDescribe'
import {
  newTriggerId,
  scheduleName,
  suggestAgentName,
  type ScheduleTime,
} from '@/utils/agentTriggerText'
import { browserTimezone } from '@/utils/zonedDay'
import ScheduleTimeFields from './ScheduleTimeFields.vue'

const MAX_TASK_LENGTH = 20_000

const emit = defineEmits<{
  back: []
  created: [agent: DescribedAgent]
}>()

const { t, tm } = useI18n()
const taskField = ref<HTMLTextAreaElement | null>(null)
const task = ref('')
const place = ref<'chat' | 'schedule' | 'mail'>('chat')
const time = ref<ScheduleTime>({ unit: 'day', on: '', at: '08:00' })
const delivery = ref<SavedTaskDeliveryChoice>('email')
/** What the person typed as the name. Null while the suggestion will do. */
const ownName = ref<string | null>(null)
const creating = ref(false)
const failed = ref(false)

const tasksEnabled = computed(() => isSavedTasksEnabled())
const suggestedName = computed(() => suggestAgentName(task.value))
const complete = computed(
  () => task.value.trim() !== '' && (place.value !== 'schedule' || time.value.at !== '')
)
const places = computed(() => [
  {
    key: 'chat' as const,
    icon: 'heroicons:chat-bubble-left-right',
    name: t('assistants.start.chat'),
    summary: t('assistants.start.chatHint'),
  },
  {
    key: 'schedule' as const,
    icon: 'heroicons:clock',
    name: t('assistants.start.schedule'),
    summary: t('assistants.start.scheduleHint'),
  },
  {
    key: 'mail' as const,
    icon: 'heroicons:envelope',
    name: t('assistants.start.mail'),
    summary: t('assistants.start.mailHint'),
  },
])

defineExpose({
  focus: () => taskField.value?.focus({ preventScroll: true }),
  hasOwnText: () => task.value.trim() !== '' || !!ownName.value?.trim(),
})

async function schedules(asked: string): Promise<AgentDraft['triggers']['schedules']> {
  if (place.value !== 'schedule') return []
  const zone = await ensureAccountTimezone()
  return [
    {
      id: newTriggerId('sch'),
      name: scheduleName(asked),
      every: { ...time.value },
      tz: zone?.tz ?? browserTimezone(),
      instruction: asked,
      delivery: delivery.value,
      allowUnattended: false,
      enabled: true,
    },
  ]
}

/** Which mailbox, and which mails, is asked where the rule is kept: on the page of the agent. */
async function openPoints(): Promise<DescribedAgent['openPoints']> {
  if (place.value !== 'mail') return []
  const mailboxes = await inboundEmailHandlersApi.list().catch(() => [])
  const connected = mailboxes.some((mailbox) => mailbox.status === 'active')
  return [connected ? 'choose_mailbox' : 'connect_mailbox']
}

async function create(): Promise<void> {
  const asked = task.value.trim()
  if (!complete.value || creating.value) return
  creating.value = true
  failed.value = false
  try {
    const name = ownName.value?.trim() || suggestedName.value || t('assistants.untitled')
    const greetingTemplate = tm('assistants.generatedGreeting')
    const { description, greeting } = derivedTexts({
      instructions: asked,
      description: '',
      greeting: '',
      name,
      greetingTemplate: typeof greetingTemplate === 'string' ? greetingTemplate : '',
    })
    const draft = emptyAgentDraft()
    draft.behaviour.greeting = greeting ?? ''
    draft.triggers.schedules = await schedules(asked)
    const agent = await agentsApi.create({ name, description, instructions: asked, draft })
    if (agent.id == null) throw new Error('The answer names no agent')
    emit('created', {
      success: true,
      agentId: agent.id,
      openPoints: await openPoints(),
      mail: place.value === 'mail' ? { instruction: asked, from: [], contains: [] } : null,
    })
  } catch {
    failed.value = true
  } finally {
    creating.value = false
  }
}
</script>
