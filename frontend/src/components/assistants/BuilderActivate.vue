<template>
  <section class="surface-card rounded-xl p-5 space-y-3" data-testid="section-builder-activate">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <span
        class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
        :class="
          status === 'published'
            ? 'bg-[var(--brand)]/10 text-[var(--brand)]'
            : 'bg-[var(--bg-chip)] txt-secondary'
        "
        data-testid="badge-assistant-status"
      >
        {{ $t(`assistants.activate.status.${status}`) }}
      </span>
      <span class="txt-secondary text-sm" data-testid="text-save-state">{{ saveState }}</span>
    </div>

    <ul class="space-y-1" data-testid="list-activate-does">
      <li v-for="line in lines" :key="line.id" class="txt-primary text-sm">
        {{ line.text }}
        <span
          v-if="line.next"
          class="block txt-secondary"
          :data-testid="`text-next-run-${line.id}`"
          >{{ line.next }}</span
        >
        <span v-if="line.stopped" class="block" :data-testid="`text-stopped-${line.id}`">
          {{ line.stopped }}
          <router-link to="/tasks" class="txt-brand hover:underline">{{
            $t('templates.openTasks')
          }}</router-link>
        </span>
      </li>
    </ul>
    <p v-if="hint" class="txt-secondary text-sm" data-testid="text-activate-hint">{{ hint }}</p>

    <div class="flex flex-wrap gap-2">
      <button
        v-if="canActivate"
        type="button"
        class="btn-primary px-4 py-2.5 text-sm font-medium"
        v-bind="waiting"
        data-testid="btn-activate-assistant"
        @click="onActivate"
      >
        {{
          status === 'draft' ? $t('assistants.activate.action') : $t('assistants.activate.apply')
        }}
      </button>
      <button
        v-if="status === 'paused'"
        type="button"
        class="btn-primary px-4 py-2.5 text-sm font-medium"
        :disabled="publishing"
        data-testid="btn-resume-assistant"
        @click="onResume"
      >
        {{ $t('assistants.resume') }}
      </button>
      <button
        v-if="status === 'archived'"
        type="button"
        class="btn-primary px-4 py-2.5 text-sm font-medium"
        v-bind="waiting"
        data-testid="btn-unarchive-assistant"
        @click="onRestoreAgent"
      >
        {{ $t('assistants.unarchive') }}
      </button>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-try-assistant"
        @click="tryNow(messages[0] ?? null)"
      >
        {{ $t('assistants.activate.try') }}
      </button>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        :disabled="!unsaved || store.saving"
        data-testid="btn-save-assistant"
        @click="onSave"
      >
        {{ $t('assistants.save') }}
      </button>
      <button
        v-if="status === 'published'"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        :disabled="publishing"
        data-testid="btn-pause-assistant"
        @click="onPause"
      >
        {{ $t('assistants.pause') }}
      </button>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import {
  instructionsUnsaved,
  onRestore,
  useAgentPublishing,
} from '@/composables/useAgentPublishing'
import { TASK_STATUS_KEYS, useAgentTriggerState } from '@/composables/useAgentTriggerState'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { agentsApi } from '@/services/api/agentsApi'
import { useAgentsStore, withEdits } from '@/stores/agents'
import { eventSentence, scheduleSentence, testMessages } from '@/utils/agentTriggerText'

type Line = { id: string; text: string; next?: string; stopped?: string }

const store = useAgentsStore()
const { t, locale } = useI18n()
const { confirm } = useDialog()
const { success, error } = useNotification()
const { publishing, waiting, flushEdits, confirmTaskStarts, publishAgent } = useAgentPublishing()
const { savedTasksEnabled, changed, taskStatus, nextRun, placeName, reload } =
  useAgentTriggerState()
const { tryNow } = useAgentBuilder()

const status = computed(() => store.current?.status ?? 'draft')
const messages = computed(() => testMessages(store.current?.draft))
const canActivate = computed(
  () => status.value === 'draft' || (status.value === 'published' && changed.value)
)
const unsaved = computed(() => store.dirty || instructionsUnsaved.value)
const saveState = computed(() => {
  if (store.saving) return t('assistants.saving')
  return unsaved.value ? t('assistants.unsaved') : t('assistants.saved')
})

/** An agent in use whose task does not run keeps no promise. An archived one has all of them off. */
function stoppedLine(id: string | undefined): string | undefined {
  const task = status.value === 'published' ? taskStatus(id) : null
  return task && task !== 'on' ? t(TASK_STATUS_KEYS[task]) : undefined
}

const lines = computed((): Line[] => {
  const triggers = store.current?.draft?.triggers
  const schedules = (savedTasksEnabled.value ? (triggers?.schedules ?? []) : [])
    .filter((item) => item.enabled !== false)
    .map((item): Line => {
      const next = nextRun(item.id)
      const result = item.delivery === 'email' ? 'resultEmail' : 'resultChat'
      return {
        id: String(item.id),
        text: `${scheduleSentence(item, t)}. ${t(`assistants.activate.${result}`)}`,
        next: next
          ? t('assistants.activate.nextRun', { when: formatWhen(next, item.tz) })
          : undefined,
        stopped: stoppedLine(item.id),
      }
    })
  const events = (triggers?.events ?? [])
    .filter((event) => event.enabled !== false && (savedTasksEnabled.value || !event.rule))
    .map((event) => ({
      id: String(event.id),
      text: `${eventSentence(event, store.current?.slug ?? '', placeName(event.id), t)}.`,
      stopped: stoppedLine(event.id),
    }))
  const chat = { id: 'chat', text: t('assistants.activate.chat') }
  return [...schedules, ...events, chat]
})

const hint = computed(() => {
  if (status.value === 'draft' && lines.value.length > 1) return t('assistants.activate.draftHint')
  if (status.value === 'published' && changed.value) return t('assistants.activate.changedHint')
  if (status.value === 'paused') return t('assistants.activate.pausedHint')
  return ''
})

/** In the time zone of the schedule, so that it is the hour the line above names. */
function formatWhen(iso: string, zone: unknown): string {
  const options: Intl.DateTimeFormatOptions = {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    hour: '2-digit',
    minute: '2-digit',
  }
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  try {
    return date.toLocaleString(locale.value, {
      ...options,
      timeZone: String(zone ?? '') || undefined,
    })
  } catch {
    return date.toLocaleString(locale.value, options)
  }
}

async function onSave(): Promise<void> {
  try {
    await flushEdits()
  } catch {
    // The store and the field of the instructions said what went wrong.
  }
}

async function onActivate(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  const first = status.value === 'draft'
  const result = await publishAgent(id, {
    question: { title: t(first ? 'assistants.activate.action' : 'assistants.activate.apply') },
    texts: {
      done: t(first ? 'assistants.activate.done' : 'assistants.activate.applied'),
      failed: t('assistants.activate.failed'),
    },
  })
  if (result !== 'stopped') await reload()
}

async function change(next: 'paused' | 'published', done: string): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  try {
    const saved = await agentsApi.update(id, { status: next })
    // What was typed and is not saved yet stays, and is saved in its turn.
    if (store.current?.id === id) {
      store.current = store.hasUnsavedWork ? withEdits(saved, store.current) : saved
    }
    success(done)
  } catch {
    error(t('assistants.archiveFailed'))
  }
}

async function onPause(): Promise<void> {
  const ok = await confirm({
    title: t('assistants.pause'),
    message: t('assistants.pauseConfirm'),
    confirmText: t('assistants.pause'),
  })
  if (ok) await change('paused', t('assistants.pauseSuccess'))
}

async function onResume(): Promise<void> {
  await change('published', t('assistants.resumeSuccess'))
}

async function onRestoreAgent(): Promise<void> {
  const id = store.current?.id
  if (id == null || publishing.value) return
  publishing.value = true
  try {
    if (!(await confirmTaskStarts(id, onRestore, { title: t('assistants.unarchive') }))) return
    await change('published', t('assistants.activate.done'))
  } finally {
    publishing.value = false
  }
}
</script>
