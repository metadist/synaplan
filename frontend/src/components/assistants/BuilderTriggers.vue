<template>
  <section class="surface-card rounded-xl p-5 space-y-4" data-testid="section-builder-triggers">
    <h2 class="txt-primary font-medium">{{ $t('assistants.triggers.title') }}</h2>
    <p class="txt-secondary text-sm">
      {{
        $t('assistants.triggers.question', {
          name: store.current?.name || $t('assistants.untitled'),
        })
      }}
    </p>
    <p class="txt-secondary text-sm" data-testid="text-runs-as-line">
      {{ $t('assistants.triggers.runsAsLine') }}
    </p>

    <div
      class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-light-border/30 dark:border-dark-border/20 px-3 py-2"
      data-testid="row-trigger-chat"
    >
      <p class="txt-primary text-sm">{{ $t('assistants.triggers.alwaysOn') }}</p>
      <span class="txt-secondary text-sm">{{ $t('assistants.triggers.alwaysOnBadge') }}</span>
    </div>

    <div v-if="isEmpty" class="space-y-3" data-testid="state-triggers-empty">
      <p class="txt-secondary text-sm">{{ $t('assistants.triggers.empty') }}</p>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
          data-testid="btn-add-event-empty"
          @click="openPicker('event')"
        >
          {{ $t('assistants.triggers.addEvent') }}
        </button>
        <button
          v-if="savedTasksEnabled"
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
          data-testid="btn-add-schedule-empty"
          @click="openPicker('schedule')"
        >
          {{ $t('assistants.triggers.addSchedule') }}
        </button>
      </div>
    </div>

    <div v-else class="space-y-4">
      <div class="flex items-center justify-between gap-2">
        <h3 class="txt-primary text-sm font-medium">{{ $t('assistants.triggers.events') }}</h3>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
          data-testid="btn-add-event"
          @click="openPicker('event')"
        >
          {{ $t('assistants.triggers.addEvent') }}
        </button>
      </div>
      <ul class="space-y-2">
        <TriggerRow
          v-for="event in events"
          :key="event.id"
          kind="event"
          :trigger="event"
          :sentence="eventSentence(event, store.current?.slug ?? '', placeName(event.id), t)"
          :filter="event.department ? '' : mailFilter(event, t)"
          :detail="eventDetail(event)"
          :status="taskStatus(event.id)"
          :live="isLive(event.id)"
          :editable="event.kind === 'mail'"
          :editing="editing === event.id"
          @toggle="(enabled) => toggleEvent(event.id, enabled)"
          @edit="openForm(event.id)"
          @remove="removeEvent(event.id)"
        >
          <AddEventMailForm :event="event" @cancel="editing = ''" @save="changeEvent" />
        </TriggerRow>
      </ul>

      <div v-if="savedTasksEnabled" class="space-y-2">
        <div class="flex items-center justify-between gap-2">
          <h3 class="txt-primary text-sm font-medium">{{ $t('assistants.triggers.schedule') }}</h3>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
            data-testid="btn-add-schedule"
            @click="openPicker('schedule')"
          >
            {{ $t('assistants.triggers.addSchedule') }}
          </button>
        </div>
        <ul class="space-y-2">
          <TriggerRow
            v-for="item in schedules"
            :key="item.id"
            kind="schedule"
            :trigger="item"
            :sentence="scheduleLine(item, t)"
            :detail="String(item.instruction ?? item.name ?? '')"
            :next="nextRunLine(nextRun(item.id), item.tz, locale, t)"
            :status="taskStatus(item.id)"
            :live="isLive(item.id)"
            editable
            :editing="editing === item.id"
            @toggle="(enabled) => toggleSchedule(item.id, enabled)"
            @edit="openForm(item.id)"
            @remove="removeSchedule(item.id)"
          >
            <AddScheduleForm :schedule="item" @cancel="editing = ''" @save="changeSchedule" />
          </TriggerRow>
        </ul>
      </div>
    </div>

    <div
      v-if="picker === 'event'"
      class="rounded-lg border border-light-border/30 dark:border-dark-border/20 p-4 space-y-3"
      data-testid="picker-add-event"
    >
      <p class="txt-primary text-sm font-medium">{{ $t('assistants.triggers.whatReacts') }}</p>
      <template v-if="eventKind !== 'mail'">
        <button
          v-for="kind in offeredKinds"
          :key="kind.id"
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium w-full text-left"
          :data-testid="`btn-kind-${kind.id}`"
          @click="chooseKind(kind.id)"
        >
          {{ $t(kind.label) }}
        </button>
      </template>
      <AddEventMailForm
        v-if="eventKind === 'mail'"
        ref="mailForm"
        :event="wanted"
        @cancel="closePicker"
        @save="addEvent"
      />
      <button
        v-if="eventKind !== 'mail'"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        @click="closePicker"
      >
        {{ $t('common.cancel') }}
      </button>
    </div>

    <AddScheduleForm v-if="picker === 'schedule'" @cancel="closePicker" @save="addSchedule" />
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAgentBuilder, type OpenPoint } from '@/composables/useAgentBuilder'
import { useAgentTriggerState } from '@/composables/useAgentTriggerState'
import { emptyAgentDraft, type AgentDraft } from '@/services/api/agentsApi'
import { listWidgets } from '@/services/api/widgetsApi'
import { useAgentsStore } from '@/stores/agents'
import { useAuthStore } from '@/stores/auth'
import {
  eventSentence,
  mailFilter,
  newTriggerId,
  nextRunLine,
  scheduleLine,
  type TriggerEvent,
  type TriggerSchedule,
} from '@/utils/agentTriggerText'
import AddEventMailForm from './AddEventMailForm.vue'
import AddScheduleForm from './AddScheduleForm.vue'
import TriggerRow from './TriggerRow.vue'

type EventKind = NonNullable<TriggerEvent['kind']>

const store = useAgentsStore()
const auth = useAuthStore()
const { t, locale } = useI18n()
const { described, settle, mailFormRequests } = useAgentBuilder()
const picker = ref('')
const eventKind = ref('')
/** The trigger whose form is open. */
const editing = ref('')
const mailForm = ref<InstanceType<typeof AddEventMailForm> | null>(null)
const { savedTasksEnabled, availableKinds, taskStatus, isLive, nextRun, placeName } =
  useAgentTriggerState()

const KINDS = [
  { id: 'mail', label: 'assistants.triggers.kindMail' },
  { id: 'widget', label: 'assistants.triggers.kindWidget' },
  { id: 'whatsapp', label: 'assistants.triggers.kindWhatsapp' },
  { id: 'api', label: 'assistants.triggers.kindApi' },
  { id: 'mcp', label: 'assistants.triggers.kindMcp' },
  { id: 'desktop', label: 'assistants.triggers.kindDesktop' },
] as const satisfies readonly { id: EventKind; label: string }[]
const offeredKinds = computed(() => KINDS.filter(({ id }) => availableKinds.value.includes(id)))

const events = computed((): TriggerEvent[] => store.current?.draft?.triggers.events ?? [])
const schedules = computed((): TriggerSchedule[] => store.current?.draft?.triggers.schedules ?? [])
const isEmpty = computed(() => events.value.length === 0 && schedules.value.length === 0)

function patchTriggers(next: AgentDraft['triggers']): void {
  if (!store.current) {
    return
  }
  const draft = store.current.draft ?? emptyAgentDraft()
  store.current.draft = { ...draft, triggers: next }
  store.markDirty()
}

/** What a description said about the mails, while nobody has chosen the mailbox yet. */
const wanted = computed((): TriggerEvent | undefined => {
  const mail = described.value?.mail
  if (!mail) return undefined

  return {
    kind: 'mail',
    instruction: mail.instruction,
    rule: { from: mail.from, contains: mail.contains, match: 'any' },
  }
})

function openPicker(kind: 'event' | 'schedule'): void {
  editing.value = ''
  eventKind.value = ''
  picker.value = kind
}

function closePicker(): void {
  picker.value = ''
  eventKind.value = ''
}

function openForm(id: string | undefined): void {
  closePicker()
  editing.value = id ?? ''
}

// The notice above the builder asks for the mailbox, and this is where it is chosen.
watch(mailFormRequests, async () => {
  openPicker('event')
  eventKind.value = 'mail'
  await nextTick()
  mailForm.value?.$el.scrollIntoView?.({ block: 'center', behavior: 'smooth' })
})

/** Named by its address, a sender is no open point any more. A department has senders of its own. */
function senderPoint(event: TriggerEvent): OpenPoint[] {
  return event.department || (event.rule?.from ?? []).length > 0 ? ['add_sender'] : []
}

function addEvent(payload: Record<string, unknown>): void {
  patchTriggers({
    events: [...events.value, payload as TriggerEvent],
    schedules: schedules.value,
  })
  closePicker()
  if (payload.kind === 'mail')
    settle(['connect_mailbox', 'choose_mailbox', ...senderPoint(payload as TriggerEvent)])
}

function changeEvent(payload: Record<string, unknown>): void {
  patchTriggers({
    events: events.value.map((event) =>
      event.id === payload.id ? (payload as TriggerEvent) : event
    ),
    schedules: schedules.value,
  })
  editing.value = ''
  settle(senderPoint(payload as TriggerEvent))
}

function addSchedule(payload: Record<string, unknown>): void {
  patchTriggers({
    events: events.value,
    schedules: [...schedules.value, payload as TriggerSchedule],
  })
  closePicker()
}

function changeSchedule(payload: Record<string, unknown>): void {
  patchTriggers({
    events: events.value,
    schedules: schedules.value.map((item) =>
      item.id === payload.id ? (payload as TriggerSchedule) : item
    ),
  })
  editing.value = ''
  settle(['closest_times'])
}

function toggleEvent(id: string | undefined, enabled: boolean): void {
  if (!id) {
    return
  }
  patchTriggers({
    events: events.value.map((event) => (event.id === id ? { ...event, enabled } : event)),
    schedules: schedules.value,
  })
}

function toggleSchedule(id: string | undefined, enabled: boolean): void {
  if (!id) {
    return
  }
  patchTriggers({
    events: events.value,
    schedules: schedules.value.map((item) => (item.id === id ? { ...item, enabled } : item)),
  })
}

function removeEvent(id: string | undefined): void {
  if (!id) {
    return
  }
  patchTriggers({
    events: events.value.filter((event) => event.id !== id),
    schedules: schedules.value,
  })
}

function removeSchedule(id: string | undefined): void {
  if (!id) {
    return
  }
  patchTriggers({
    events: events.value,
    schedules: schedules.value.filter((item) => item.id !== id),
  })
}

async function addWidgetEvent(): Promise<void> {
  const ownerId = auth.user?.id
  try {
    const widgets = await listWidgets()
    const first = widgets[0]
    if (!first || !ownerId) {
      closePicker()
      return
    }
    addEvent({
      id: newTriggerId('wdg'),
      kind: 'widget',
      widget: `${ownerId}:${first.widgetId}`,
      enabled: true,
    })
  } catch {
    closePicker()
  }
}

function chooseKind(kind: EventKind): void {
  if (kind === 'mail') {
    eventKind.value = 'mail'
  } else if (kind === 'widget') {
    void addWidgetEvent()
  } else {
    addSimpleEvent(kind)
  }
}

function addSimpleEvent(kind: EventKind): void {
  const prefix = kind === 'whatsapp' ? 'wa' : kind
  addEvent({
    id: newTriggerId(prefix),
    kind,
    enabled: true,
  })
}

/** What it does with a mail, or that it answers the mails of its department. */
function eventDetail(event: TriggerEvent): string {
  if (event.kind !== 'mail') return ''
  if (event.department) return t('assistants.triggers.runsAsDepartmentMail')

  return String(event.instruction ?? '')
}
</script>
