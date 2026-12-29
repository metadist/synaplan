<template>
  <div class="space-y-6" data-testid="admin-moderation-panel">
    <div class="surface-card p-6">
      <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
        <div>
          <h3 class="text-lg font-semibold txt-primary">
            {{ $t('admin.moderation.title') }}
          </h3>
          <p class="text-sm txt-secondary mt-1">
            {{ $t('admin.moderation.description') }}
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-1" role="group">
          <button
            v-for="option in statusFilters"
            :key="option"
            type="button"
            class="pill"
            :class="{ 'pill--active': statusFilter === option }"
            :aria-pressed="statusFilter === option"
            :data-testid="`filter-${option || 'all'}`"
            @click="setFilter(option)"
          >
            {{ $t(`admin.moderation.filters.${option || 'all'}`) }}
          </button>
        </div>
      </div>

      <div v-if="loading" class="flex justify-center py-12" data-testid="loading">
        <div
          class="w-8 h-8 border-4 border-light-border/20 dark:border-dark-border/20 border-t-[var(--brand)] dark:border-t-[var(--brand)] rounded-full animate-spin"
        />
      </div>

      <div
        v-else-if="reports.length === 0"
        class="text-center py-12 txt-secondary"
        data-testid="empty-state"
      >
        {{ $t('admin.moderation.empty') }}
      </div>

      <div v-else class="space-y-3" data-testid="reports-list">
        <ModerationReportCard
          v-for="report in reports"
          :key="report.id"
          :report="report"
          :busy="busyId === report.id"
          @decide="decide"
          @restore="restore"
          @account-status="changeUserStatus"
        />
      </div>

      <div v-if="!loading && total > perPage" class="flex items-center justify-between mt-4">
        <p class="text-xs txt-secondary">
          {{ $t('admin.moderation.totalCount', { count: total }) }}
        </p>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            :disabled="page <= 1"
            data-testid="btn-page-prev"
            @click="goToPage(page - 1)"
          >
            {{ $t('common.back') }}
          </button>
          <span class="text-xs txt-secondary">{{ page }} / {{ totalPages }}</span>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            :disabled="page >= totalPages"
            data-testid="btn-page-next"
            @click="goToPage(page + 1)"
          >
            {{ $t('common.continue') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { useDialog } from '@/composables/useDialog'
import { useManagedAccountConfirm } from '@/composables/useManagedAccountConfirm'
import ModerationReportCard from './ModerationReportCard.vue'
import {
  adminModerationApi,
  type AccountStatus,
  type ModerationReport,
  type ReportDecision,
  type ReportStatus,
} from '@/services/api/moderationApi'

const { t } = useI18n()
const { success, error: notifyError } = useNotification()
const { confirm, prompt } = useDialog()
const managedAccount = useManagedAccountConfirm()

const statusFilters: (ReportStatus | '')[] = ['', 'open', 'reviewed', 'actioned', 'dismissed']

const reports = ref<ModerationReport[]>([])
const loading = ref(true)
const busyId = ref<number | null>(null)
const statusFilter = ref<ReportStatus | ''>('open')
const page = ref(1)
const perPage = 25
const total = ref(0)

const totalPages = computed(() => Math.max(1, Math.ceil(total.value / perPage)))

const loadReports = async () => {
  loading.value = true
  try {
    const response = await adminModerationApi.listReports(statusFilter.value, page.value, perPage)
    reports.value = response.reports ?? []
    total.value = response.total ?? 0
    // Deciding the last report of a later page leaves that page empty.
    if (reports.value.length === 0 && page.value > totalPages.value) {
      page.value = totalPages.value
      await loadReports()
    }
  } catch {
    notifyError(t('admin.moderation.loadError'))
  } finally {
    loading.value = false
  }
}

const setFilter = (status: ReportStatus | '') => {
  if (statusFilter.value === status) return
  statusFilter.value = status
  page.value = 1
  void loadReports()
}

const goToPage = (target: number) => {
  if (target < 1 || target > totalPages.value) return
  page.value = target
  void loadReports()
}

/** A note goes to the owner with a removal; the other decisions ask only to confirm. */
const askNote = async (decision: ReportDecision, report: ModerationReport) => {
  if (decision === 'review') return ''
  // Nobody is emailed when an AI answer report is dismissed; the note stays on the report.
  const internal = decision === 'dismiss' && report.kind === 'ai_output'
  const note = await prompt({
    title: t(`admin.moderation.confirm.${decision}.title`),
    message: t(`admin.moderation.confirm.${internal ? 'dismissAi' : decision}.message`),
    placeholder: t(`admin.moderation.${internal ? 'notePlaceholderInternal' : 'notePlaceholder'}`),
    confirmText: t(`admin.moderation.actions.${decision}`),
    danger: decision === 'remove',
    multiline: true,
  })
  return note === null ? null : note.trim()
}

const runBusy = async (report: ModerationReport, action: () => Promise<ModerationReport>) => {
  busyId.value = report.id
  try {
    Object.assign(report, await action())
    return true
  } catch (err) {
    notifyError(
      err instanceof Error && err.message ? err.message : t('admin.moderation.updateError')
    )
    return false
  } finally {
    busyId.value = null
  }
}

const decide = async (report: ModerationReport, decision: ReportDecision) => {
  const note = await askNote(decision, report)
  if (note === null) return
  const done = await runBusy(report, () =>
    adminModerationApi.decide(report.id, decision, note === '' ? null : note)
  )
  if (!done) return
  success(t(`admin.moderation.done.${decision}`))
  // Removal closes every open report on the same content.
  if (decision === 'remove' || statusFilter.value === 'open') void loadReports()
}

const restore = async (report: ModerationReport) => {
  const confirmed = await confirm({
    title: t('admin.moderation.confirm.restore.title'),
    message: t('admin.moderation.confirm.restore.message'),
    confirmText: t('admin.moderation.actions.restore'),
  })
  if (!confirmed) return
  if (await runBusy(report, () => adminModerationApi.restore(report.id))) {
    success(t('admin.moderation.done.restore'))
    void loadReports()
  }
}

const changeUserStatus = async (report: ModerationReport, status: AccountStatus) => {
  const userId = report.reportedUserId
  if (!userId) return
  const label = status === 'active' ? 'reactivate' : status === 'banned' ? 'ban' : 'suspend'
  const confirmed = await confirm({
    title: t(`admin.moderation.confirm.${status}.title`),
    message: t(`admin.moderation.confirm.${status}.message`, {
      user: report.reportedUserEmail || `#${userId}`,
    }),
    confirmText: t(`admin.moderation.${label}`),
    danger: status !== 'active',
  })
  if (!confirmed) return
  try {
    const updated = await managedAccount.run(userId, false, (confirmId) =>
      adminModerationApi.updateUserStatus(userId, status, confirmId)
    )
    if (!updated) return
    for (const r of reports.value) {
      if (r.reportedUserId === userId) r.reportedUserStatus = updated.accountStatus ?? null
    }
    success(t('admin.moderation.userStatusUpdated'))
  } catch {
    notifyError(t('admin.moderation.updateError'))
  }
}

onMounted(loadReports)
</script>
