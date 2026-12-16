<template>
  <article
    class="rounded-xl border border-light-border/30 dark:border-dark-border/20 p-4 space-y-3"
    :data-testid="`report-card-${report.id}`"
  >
    <header class="flex flex-wrap items-center gap-2">
      <span
        class="status-pill"
        :class="isShared ? 'status-pill--warning' : 'status-pill--info'"
        :data-testid="`report-kind-${report.id}`"
      >
        {{ $t(`admin.moderation.kind.${report.kind}`) }}
      </span>
      <span
        class="status-pill"
        :class="reason === 'csae' ? 'status-pill--error' : 'status-pill--neutral'"
      >
        {{ $t(`moderation.reasons.${reason}.label`, reason) }}
      </span>
      <span class="status-pill" :class="statusPill">
        {{ $t(`admin.moderation.reportStatus.${report.status}`) }}
      </span>
      <span
        v-if="report.blocked"
        class="status-pill status-pill--error"
        :data-testid="`report-blocked-${report.id}`"
      >
        {{ $t('admin.moderation.blocked') }}
      </span>
      <span class="ml-auto text-xs txt-secondary">#{{ report.id }} · {{ report.created }}</span>
    </header>

    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 text-sm">
      <div class="flex gap-2 min-w-0">
        <dt class="txt-secondary shrink-0">{{ $t('admin.moderation.reporter') }}</dt>
        <dd class="txt-primary truncate">
          {{ report.reporterEmail || $t('admin.moderation.visitor') }}
        </dd>
      </div>
      <div class="flex gap-2 min-w-0">
        <dt class="txt-secondary shrink-0">{{ $t('admin.moderation.col.content') }}</dt>
        <dd class="txt-primary truncate">{{ contentLabel }}</dd>
      </div>
      <div v-if="isShared" class="flex gap-2 min-w-0 sm:col-span-2">
        <dt class="txt-secondary shrink-0">{{ $t('admin.moderation.owner') }}</dt>
        <dd class="txt-primary truncate">
          {{ report.reportedUserEmail || $t('admin.moderation.unresolvedUser') }}
          <span v-if="report.reportedUserStatus" class="txt-secondary">
            · {{ $t(`admin.moderation.accountStatus.${report.reportedUserStatus}`) }}
          </span>
        </dd>
      </div>
    </dl>

    <p v-if="report.details" class="text-sm txt-primary whitespace-pre-wrap break-words">
      {{ report.details }}
    </p>

    <details
      v-if="report.snapshot"
      class="rounded-lg surface-chip"
      :open="report.status === 'open'"
    >
      <summary class="cursor-pointer select-none px-3 py-2 text-sm font-medium txt-primary">
        {{ $t('admin.moderation.snapshot') }}
      </summary>
      <pre
        class="px-3 pb-3 text-xs txt-primary whitespace-pre-wrap break-words max-h-72 overflow-y-auto scroll-thin font-sans"
        :data-testid="`report-snapshot-${report.id}`"
        >{{ report.snapshot }}</pre>
    </details>

    <p v-if="report.decisionNote" class="text-sm txt-secondary">
      <span class="font-medium txt-primary">{{ $t('admin.moderation.note') }}:</span>
      {{ report.decisionNote }}
    </p>
    <p v-if="report.notifiedAt" class="text-xs txt-secondary">
      {{ $t('admin.moderation.notified', { at: report.notifiedAt }) }}
    </p>

    <footer class="flex flex-wrap items-center gap-2 pt-1">
      <template v-if="report.status === 'open'">
        <button
          v-if="isShared"
          type="button"
          class="btn-danger px-4 py-2.5 rounded-xl text-sm font-medium"
          :disabled="busy"
          :data-testid="`btn-remove-${report.id}`"
          @click="emit('decide', report, 'remove')"
        >
          {{ $t('admin.moderation.actions.remove') }}
        </button>
        <button
          v-else
          type="button"
          class="btn-primary px-4 py-2.5 text-sm font-medium"
          :disabled="busy"
          :data-testid="`btn-review-${report.id}`"
          @click="emit('decide', report, 'review')"
        >
          {{ $t('admin.moderation.actions.review') }}
        </button>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          :disabled="busy"
          :data-testid="`btn-dismiss-${report.id}`"
          @click="emit('decide', report, 'dismiss')"
        >
          {{ $t('admin.moderation.actions.dismiss') }}
        </button>
      </template>
      <button
        v-if="report.blocked"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        :disabled="busy"
        :data-testid="`btn-restore-${report.id}`"
        @click="emit('restore', report)"
      >
        {{ $t('admin.moderation.actions.restore') }}
      </button>

      <div v-if="isShared && report.reportedUserId" class="ml-auto flex flex-wrap gap-2">
        <button
          v-for="status in accountActions"
          :key="status"
          type="button"
          :class="
            status === 'banned'
              ? 'btn-danger px-4 py-2.5 rounded-xl text-sm font-medium'
              : 'btn-secondary px-4 py-2.5 text-sm font-medium'
          "
          :disabled="busy"
          :data-testid="`btn-account-${status}-${report.id}`"
          @click="emit('accountStatus', report, status)"
        >
          {{ $t(`admin.moderation.${ACCOUNT_LABEL[status]}`) }}
        </button>
      </div>
    </footer>
  </article>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AccountStatus, ModerationReport, ReportDecision } from '@/services/api/moderationApi'

const props = defineProps<{ report: ModerationReport; busy: boolean }>()

const emit = defineEmits<{
  decide: [report: ModerationReport, decision: ReportDecision]
  restore: [report: ModerationReport]
  accountStatus: [report: ModerationReport, status: AccountStatus]
}>()

const { t } = useI18n()

const ACCOUNT_LABEL: Record<AccountStatus, string> = {
  active: 'reactivate',
  suspended: 'suspend',
  banned: 'ban',
}

const isShared = computed(() => props.report.kind === 'shared_content')
const reason = computed(() => props.report.reason ?? 'other')

const statusPill = computed(
  () =>
    ({
      open: 'status-pill--warning',
      actioned: 'status-pill--error',
      reviewed: 'status-pill--success',
      dismissed: 'status-pill--neutral',
    })[props.report.status] ?? 'status-pill--neutral'
)

const contentLabel = computed(() => {
  const r = props.report
  if (r.contentType === 'file') return t('admin.moderation.content.file', { id: r.contentId })
  if (r.contentType === 'chat') return t('admin.moderation.content.chat', { id: r.contentId })
  return t('admin.moderation.content.message', { id: r.contentId, chat: r.chatId ?? '?' })
})

const accountActions = computed<AccountStatus[]>(() =>
  (['suspended', 'banned', 'active'] as AccountStatus[]).filter(
    (s) => s !== (props.report.reportedUserStatus ?? 'active')
  )
)
</script>
