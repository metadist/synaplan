<template>
  <section class="surface-card rounded-xl p-5 space-y-4" data-testid="section-assistant-publish">
    <h2 class="txt-primary font-medium text-lg">{{ $t('assistants.publish') }}</h2>

    <div class="flex flex-wrap gap-2">
      <span
        class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
        :class="statusBadgeClass"
        data-testid="badge-assistant-status"
      >
        {{ statusLabel }}
      </span>
    </div>

    <label class="flex items-start gap-2">
      <input
        type="checkbox"
        class="mt-1"
        :checked="store.current?.routable ?? false"
        :disabled="store.current?.status !== 'published'"
        data-testid="chk-routable"
        @change="onRoutable(($event.target as HTMLInputElement).checked)"
      />
      <span>
        <span class="txt-primary text-sm">{{ $t('assistants.routable') }}</span>
        <span class="block txt-secondary text-sm">{{ $t('assistants.routableHint') }}</span>
        <span
          v-if="iamSharingEnabled && store.current?.status === 'draft'"
          class="block txt-secondary text-sm"
          data-testid="hint-share-draft"
          >{{ $t('assistants.shareDraftHint') }}</span
        >
      </span>
    </label>

    <label class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.changelog') }}</span>
      <textarea
        v-model="changelog"
        rows="3"
        class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        :placeholder="$t('assistants.changelogPlaceholder')"
        data-testid="input-publish-changelog"
      />
    </label>

    <div class="flex flex-wrap gap-2">
      <button
        type="button"
        class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy || store.current?.status === 'archived'"
        data-testid="btn-publish-assistant"
        @click="onPublish"
      >
        {{ $t('assistants.publish') }}
      </button>
      <button
        v-if="iamSharingEnabled"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy || !store.current || store.current.status === 'archived'"
        data-testid="btn-share-assistant"
        @click="onShare"
      >
        {{ $t('assistants.share') }}
      </button>
      <button
        v-if="store.current?.status === 'published'"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy"
        data-testid="btn-pause-assistant"
        @click="onPause"
      >
        {{ $t('assistants.pause') }}
      </button>
      <button
        v-if="store.current?.status === 'paused'"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy"
        data-testid="btn-resume-assistant"
        @click="onResume"
      >
        {{ $t('assistants.resume') }}
      </button>
      <button
        v-if="store.current?.status === 'published' || store.current?.status === 'paused'"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy"
        data-testid="btn-archive-assistant"
        @click="onArchive"
      >
        {{ $t('assistants.archive') }}
      </button>
      <button
        v-else-if="store.current?.status === 'archived'"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy"
        data-testid="btn-unarchive-assistant"
        @click="onUnarchive"
      >
        {{ $t('assistants.unarchive') }}
      </button>
      <button
        type="button"
        class="btn-danger px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="busy"
        data-testid="btn-delete-assistant"
        @click="emit('delete')"
      >
        {{ $t('assistants.delete') }}
      </button>
    </div>

    <div v-if="descriptionAskOpen" class="space-y-3" data-testid="section-share-description">
      <p class="txt-primary text-sm font-medium">{{ $t('assistants.shareDescriptionTitle') }}</p>
      <p class="txt-secondary text-sm" data-testid="hint-description-ask">
        {{
          afterDescription === 'publish'
            ? $t('assistants.publishDescriptionHint')
            : $t('assistants.shareDescriptionHint')
        }}
      </p>
      <textarea
        v-model="descriptionDraft"
        rows="3"
        class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="input-share-description"
      />
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium"
          :disabled="!descriptionDraft.trim() || descriptionSaving"
          data-testid="btn-share-description-save"
          @click="onConfirmDescription"
        >
          {{
            afterDescription === 'publish'
              ? $t('assistants.publishDescriptionSave')
              : $t('assistants.shareDescriptionSave')
          }}
        </button>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
          @click="descriptionAskOpen = false"
        >
          {{ $t('common.cancel') }}
        </button>
      </div>
    </div>

    <ul v-if="versions.length > 0" class="space-y-2" data-testid="list-assistant-versions">
      <li v-for="row in versions" :key="row.id ?? row.version" class="txt-secondary text-sm">
        v{{ row.version }}
        <span v-if="row.publishedByName"> · {{ row.publishedByName }}</span>
        <span v-if="row.changelog"> — {{ row.changelog }}</span>
      </li>
    </ul>
    <p v-else class="txt-secondary text-sm">{{ $t('assistants.noVersions') }}</p>

    <AssistantUsagePanel :rows="usage.byVersion" />

    <ShareDialog
      :is-open="shareOpen"
      kind="agent"
      :resource-id="resourceId"
      :resource-name="store.current?.name ?? ''"
      @close="shareOpen = false"
    />
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { isIamSharingEnabled } from '@/composables/useIamFeature'
import { useNotification } from '@/composables/useNotification'
import { useTaskStartNotice } from '@/composables/useTaskStartNotice'
import {
  agentFieldPath,
  agentsApi,
  type AgentUsage,
  type AgentVersionCard,
} from '@/services/api/agentsApi'
import { ApiError } from '@/services/api/httpClient'
import { promptsApi } from '@/services/api/promptsApi'
import { deriveAgentDescription } from '@/utils/agentDescribe'
import { useAgentsStore } from '@/stores/agents'
import ShareDialog from '@/components/iam/ShareDialog.vue'
import AssistantUsagePanel from './AssistantUsagePanel.vue'

const emit = defineEmits<{
  delete: []
}>()

const store = useAgentsStore()
const { t } = useI18n()
const { confirm } = useDialog()
const { success, error, warning } = useNotification()

const iamSharingEnabled = computed(() => isIamSharingEnabled())
const changelog = ref('')
/** Publishing or restoring: another button would put its question over this one's. */
const busy = ref(false)
const taskStarts = useTaskStartNotice()
const shareOpen = ref(false)
const descriptionAskOpen = ref(false)
const descriptionDraft = ref('')
const descriptionSaving = ref(false)
let offeredDescription = ''
const afterDescription = ref<'share' | 'publish' | null>(null)
const versions = ref<AgentVersionCard[]>([])
const usage = ref<AgentUsage>({ byVersion: [], byDay: [] })

function triggerNames(): string[] {
  const draft = store.current?.draft
  if (!draft) {
    return []
  }
  const events = draft.triggers.events.map((event) => {
    if (event.kind === 'mail') return t('assistants.triggers.kindMail')
    if (event.kind === 'widget') return t('assistants.triggers.kindWidget')
    if (event.kind === 'whatsapp') return t('assistants.triggers.kindWhatsapp')
    return String(event.kind)
  })
  const schedules = draft.triggers.schedules.map(
    (item) => item.name || t('assistants.triggers.schedule')
  )
  return [...events, ...schedules]
}

function onRoutable(value: boolean): void {
  if (!store.current) {
    return
  }
  store.current.routable = value
  store.markDirty()
}

const resourceId = computed(() => String(store.current?.id ?? ''))
const statusLabel = computed(() => {
  const status = store.current?.status
  if (status === 'published') return t('assistants.statusPublished')
  if (status === 'paused') return t('assistants.statusPaused')
  if (status === 'archived') return t('assistants.statusArchived')
  return t('assistants.statusDraft')
})
const statusBadgeClass = computed(() =>
  store.current?.status === 'published'
    ? 'bg-[var(--brand)]/10 text-[var(--brand)]'
    : 'bg-[var(--bg-chip)] txt-secondary'
)

async function reload(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  try {
    versions.value = await agentsApi.versions(id)
    usage.value = await agentsApi.usage(id)
  } catch {
    versions.value = []
    usage.value = { byVersion: [], byDay: [] }
  }
}

function hasDescription(): boolean {
  return Boolean((store.current?.description ?? '').trim())
}

/**
 * Sharing and publishing put the description in front of a reader. If there is
 * none yet, offer the sentence derived from the instructions — once,
 * prefilled — instead of sending the user back to a form field.
 * Returns false when the ask is open and the caller must wait for it.
 */
async function ensureDescription(next: 'share' | 'publish'): Promise<boolean> {
  const agent = store.current
  if (!agent || agent.id == null) {
    return false
  }
  if (descriptionAskOpen.value) {
    // The sentence in the open ask may already be the user's own.
    afterDescription.value = next
    return false
  }
  if (hasDescription()) {
    return true
  }
  let derived = ''
  if (agent.promptId) {
    try {
      const prompt = await promptsApi.getPrompt(agent.promptId)
      derived = deriveAgentDescription(prompt.prompt)
    } catch {
      derived = ''
    }
    if (store.current?.id !== agent.id) return false
  }
  // Instructions saved meanwhile may have filled the description.
  if (!derived || hasDescription()) {
    return true
  }
  offeredDescription = derived
  descriptionDraft.value = derived
  afterDescription.value = next
  descriptionAskOpen.value = true
  return false
}

async function onConfirmDescription(): Promise<void> {
  const agent = store.current
  const value = descriptionDraft.value.trim()
  if (!agent || agent.id == null || !value) {
    return
  }
  descriptionSaving.value = true
  try {
    await agentsApi.update(agent.id, { description: value })
    agent.description = value
    descriptionAskOpen.value = false
    const next = afterDescription.value
    afterDescription.value = null
    if (next === 'share') {
      shareOpen.value = true
    } else if (next === 'publish') {
      await onPublish()
    }
  } catch {
    error(t('assistants.shareDescriptionFailed'))
  } finally {
    descriptionSaving.value = false
  }
}

async function onShare(): Promise<void> {
  if (await ensureDescription('share')) {
    shareOpen.value = true
  }
}

async function onPublish(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  if (!(await ensureDescription('publish'))) return
  busy.value = true
  try {
    // The server says what the publish of the saved draft turns on.
    if (!(await saved(store.flushSave))) return
    const starts = await taskStarts.beforePublish(id)
    if (store.current?.id !== id) return
    const names = triggerNames()
    const uses =
      names.length > 0
        ? t('assistants.publishConfirmWithTriggers', { names: names.join('\n · ') })
        : t('assistants.publishConfirm')
    const ok = await confirm({
      title: t('assistants.publish'),
      message: [uses, starts].filter(Boolean).join('\n\n'),
    })
    if (!ok || !(await saved(store.saveDraft))) return
    await agentsApi.publish(id, changelog.value)
    await store.load(id)
    changelog.value = ''
    await reload()
    success(t('assistants.publishSuccess'))
  } catch (err) {
    const message = err instanceof Error ? err.message : ''
    const code = err instanceof ApiError ? (err.code ?? '') : ''
    const unchanged = code === 'nothing_changed' || message.includes('nothing_changed')
    if (unchanged) {
      warning(t('assistants.nothingChanged'))
      try {
        await store.load(id)
        await reload()
      } catch {
        // The toast already explains; status refresh is best-effort.
      }
      return
    }
    const path = agentFieldPath(err)
    if (path) {
      store.setFieldError(path, message)
    }
    error(t('assistants.publishFailed'))
  } finally {
    busy.value = false
  }
}

/** False when the draft could not be saved. The store said so already: no second "publish failed". */
async function saved(save: () => Promise<void>): Promise<boolean> {
  try {
    await save()
    return true
  } catch {
    return false
  }
}

async function onPause(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  const ok = await confirm({
    title: t('assistants.pause'),
    message: t('assistants.pauseConfirm'),
  })
  if (!ok) return
  try {
    await agentsApi.update(id, { status: 'paused' })
    await store.load(id)
    success(t('assistants.pauseSuccess'))
  } catch {
    error(t('assistants.archiveFailed'))
  }
}

async function onResume(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  try {
    await agentsApi.update(id, { status: 'published' })
    await store.load(id)
    success(t('assistants.resumeSuccess'))
  } catch {
    error(t('assistants.archiveFailed'))
  }
}

async function onArchive(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  const ok = await confirm({
    title: t('assistants.archive'),
    message: t('assistants.archiveConfirm'),
    danger: true,
  })
  if (!ok) return
  try {
    await agentsApi.update(id, { status: 'archived' })
    await store.load(id)
    success(t('assistants.archiveSuccess'))
  } catch {
    error(t('assistants.archiveFailed'))
  }
}

async function onUnarchive(): Promise<void> {
  const id = store.current?.id
  if (id == null) return
  busy.value = true
  try {
    const starts = await taskStarts.beforeRestore(id)
    if (store.current?.id !== id) return
    if (starts && !(await confirm({ title: t('assistants.unarchive'), message: starts }))) return
    await agentsApi.update(id, { status: 'published' })
    await store.load(id)
  } catch {
    error(t('assistants.archiveFailed'))
  } finally {
    busy.value = false
  }
}

onMounted(() => {
  void reload()
})

function closeDescriptionAsk(): void {
  descriptionAskOpen.value = false
  afterDescription.value = null
}

// The question belongs to the agent it was asked for, not to the one opened next.
watch(() => store.current?.id, closeDescriptionAsk)

// Instructions written while the question is open fill the description. The
// sentence on offer is out of date then; one the user typed is still theirs.
watch(hasDescription, (filled) => {
  if (filled && descriptionDraft.value === offeredDescription) closeDescriptionAsk()
})
</script>
