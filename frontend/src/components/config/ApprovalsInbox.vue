<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import { isSavedTasksEnabled } from '@/composables/useSavedTasksFeature'
import ApprovalCard from '@/components/chat/ApprovalCard.vue'
import { useApprovalsStore } from '@/stores/approvals'
import { useApprovalAction } from '@/composables/useApprovalAction'
import { useNotification } from '@/composables/useNotification'
import { approvalsApi, type Approval } from '@/services/api/approvalsApi'
import { ApiError } from '@/services/api/httpClient'
import { useDateFormat } from '@/composables/useDateFormat'
import { isApprovalsEnabled } from '@/composables/useApprovalsFeature'
import { useFocusedApproval } from '@/composables/useFocusedApproval'

const { t, te } = useI18n()
const { actionLine } = useApprovalAction()
const { formatDateTime } = useDateFormat()
const router = useRouter()
const store = useApprovalsStore()
const { success, error: showError } = useNotification()
const tab = ref<'pending' | 'decided'>('pending')
const {
  focusedApproval,
  linkedReadFailed,
  opening,
  openFocusedApproval,
  reloadAfterFailure,
  rows,
} = useFocusedApproval(tab)
const notifyMode = ref<'instant' | 'digest'>('instant')
const mailConfigured = ref(true)

onMounted(async () => {
  if (!isApprovalsEnabled()) {
    return
  }
  await openFocusedApproval()
  try {
    const setting = await approvalsApi.getNotifyMode()
    notifyMode.value = setting.mode
    mailConfigured.value = setting.mailConfigured
  } catch {
    // Setting is optional; inbox still works.
  }
})

const switchTab = async (next: 'pending' | 'decided') => {
  tab.value = next
  await store.load(next)
}

/**
 * A list that failed to load says so; an empty list after it would read as
 * "nothing waits". So does the approval of the link: the list may not hold it.
 */
const listFailed = computed(() => store.loadFailed[tab.value])
const loadFailed = computed(() => listFailed.value || linkedReadFailed.value)
const loadFailedKey = computed(() => {
  if (!listFailed.value) return 'approvals.loadFailedLinked'
  return tab.value === 'pending' ? 'approvals.loadFailedPending' : 'approvals.loadFailedDecided'
})

const statusLabel = (status: string): string => {
  const key = `approvals.status.${status}`
  return te(key) ? t(key) : status
}

const openContext = (approval: Approval) => {
  const ref = approval.requestedBy
  if (ref.kind === 'chat' && ref.chatId) {
    void router.push({ path: '/', query: { chat: String(ref.chatId) } })
    return
  }
  if (ref.kind === 'task_run' && ref.taskId) {
    void router.push({
      path: '/tasks',
      query: { task: String(ref.taskId), run: String(ref.runId ?? '') },
    })
    return
  }
  if (ref.kind === 'agent_publish' && ref.agentId) {
    void router.push({ path: `/ai/agents/${ref.agentId}` })
    return
  }
  if (ref.kind === 'hub') {
    void router.push({ path: '/apps/hub' })
  }
}

const onApprove = async (id: number, alwaysAllow = false) => {
  const row = rows.value.find((item) => item.id === id)
  try {
    await store.approve(id, alwaysAllow)
    if (focusedApproval.value?.id === id) focusedApproval.value = null
    // One answer can close or open other requests of the same run.
    void store.load('pending')
    success(
      row?.tool === 'agent.publish'
        ? t('approvals.sharedWithEveryone')
        : t('approvals.approvedToast')
    )
  } catch (err) {
    if (err instanceof ApiError && err.status === 404) void store.load('pending')
    showError(
      err instanceof ApiError && err.status === 409
        ? t('approvals.sharingOff')
        : err instanceof ApiError && err.status === 403
          ? t('approvals.waitingForAnotherAdmin')
          : t('approvals.decideFailed')
    )
  }
}

const onReject = async (id: number, reason?: string) => {
  const row = rows.value.find((item) => item.id === id)
  try {
    await store.reject(id, reason)
    if (focusedApproval.value?.id === id) focusedApproval.value = null
    // One answer can close or open other requests of the same run.
    void store.load('pending')
    success(
      row?.tool === 'agent.publish' ? t('approvals.sentBackToast') : t('approvals.rejectedToast')
    )
  } catch (err) {
    if (err instanceof ApiError && err.status === 404) void store.load('pending')
    showError(
      err instanceof ApiError && err.status === 403
        ? t('approvals.waitingForAnotherAdmin')
        : t('approvals.decideFailed')
    )
  }
}

const onNotifyChange = async () => {
  try {
    notifyMode.value = await approvalsApi.setNotifyMode(notifyMode.value)
    success(t('approvals.notifySaved'))
  } catch {
    showError(t('approvals.decideFailed'))
  }
}

const decidedLine = (row: Approval): string => {
  const when = row.decidedAt ? formatDateTime(new Date(row.decidedAt * 1000)) : ''
  if (!row.decidedByName) return when ? `${statusLabel(row.status)} · ${when}` : ''
  return t('approvals.decidedLine', {
    status: statusLabel(row.status),
    name: row.decidedByName,
    time: when,
  })
}
</script>

<template>
  <div v-if="isApprovalsEnabled()" class="space-y-6" data-testid="page-approvals">
    <PageHeader
      :title="$t('approvals.title')"
      :subtitle="$t('approvals.subtitle')"
      icon="heroicons:check-badge"
      tour-id="approvals"
    />

    <label class="block text-sm txt-primary max-w-md">
      {{ $t('approvals.notify') }}
      <select
        v-model="notifyMode"
        class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="approvals-notify-mode"
        @change="onNotifyChange"
      >
        <option value="instant">{{ $t('approvals.notifyInstant') }}</option>
        <option value="digest">{{ $t('approvals.notifyDigest') }}</option>
      </select>
    </label>
    <p
      v-if="!mailConfigured"
      class="text-sm txt-secondary"
      data-testid="approvals-mail-unconfigured"
    >
      {{ $t('approvals.mailNotConfigured') }}
    </p>

    <div class="flex gap-2">
      <button
        type="button"
        class="px-4 py-2.5 rounded-xl text-sm font-medium"
        :class="tab === 'pending' ? 'btn-primary' : 'btn-secondary'"
        data-testid="approvals-tab-pending"
        @click="switchTab('pending')"
      >
        {{ $t('approvals.pending') }}
      </button>
      <button
        type="button"
        class="px-4 py-2.5 rounded-xl text-sm font-medium"
        :class="tab === 'decided' ? 'btn-primary' : 'btn-secondary'"
        data-testid="approvals-tab-decided"
        @click="switchTab('decided')"
      >
        {{ $t('approvals.decided') }}
      </button>
    </div>

    <div
      v-if="loadFailed"
      class="surface-card rounded-2xl p-8 text-center space-y-4"
      role="alert"
      data-testid="approvals-load-error"
    >
      <p class="txt-primary font-medium">
        {{ $t(loadFailedKey) }}
      </p>
      <button
        type="button"
        class="btn-primary px-4 py-2.5 text-sm font-medium"
        :disabled="store.loading"
        data-testid="btn-approvals-retry"
        @click="reloadAfterFailure"
      >
        {{ $t('approvals.loadRetry') }}
      </button>
    </div>
    <EmptyState
      v-else-if="tab === 'pending' && rows.length === 0 && !store.loading && !opening"
      :title="$t('approvals.emptyPending')"
      :action-label="isSavedTasksEnabled() ? $t('approvals.openTasks') : undefined"
      to="/tasks"
      test-id="approvals-empty"
      action-test-id="btn-approvals-open-tasks"
    />
    <p
      v-else-if="tab === 'decided' && rows.length === 0 && !store.loading && !opening"
      class="txt-secondary text-sm"
    >
      {{ $t('approvals.emptyDecided') }}
    </p>

    <ul class="space-y-3">
      <li v-for="row in rows" :key="row.id" :data-testid="`approval-row-${row.id}`">
        <ApprovalCard
          v-if="tab === 'pending' && row.canDecide !== false"
          :approval="row"
          :can-always-allow="row.canAlwaysAllow"
          show-open-context
          @approved="onApprove(row.id)"
          @rejected="onReject"
          @always-allow="onApprove(row.id, true)"
          @open-context="openContext(row)"
        />
        <div v-else class="surface-card p-4 space-y-2">
          <p class="txt-primary font-medium break-words" data-testid="approval-decided-action">
            {{ actionLine(row) }}
          </p>
          <p class="text-xs txt-secondary" data-testid="approval-decided-line">
            {{ decidedLine(row) || statusLabel(row.status) }}
          </p>
          <button
            v-if="row.canDecide !== false"
            type="button"
            class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
            data-testid="approval-open-context"
            @click="openContext(row)"
          >
            {{ $t('approvals.openContext') }}
          </button>
        </div>
      </li>
    </ul>
  </div>
</template>
