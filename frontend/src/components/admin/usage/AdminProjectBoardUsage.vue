<template>
  <section class="surface-card rounded-xl p-4 sm:p-6" data-testid="section-admin-project-board">
    <h2 class="type-section txt-primary">{{ $t('admin.usage.projectBoard.title') }}</h2>
    <p class="mt-1 max-w-3xl text-sm txt-secondary">{{ $t('admin.usage.projectBoard.intro') }}</p>

    <p v-if="loading && !numbers" class="mt-4 text-sm txt-secondary">{{ $t('common.loading') }}</p>

    <div v-else-if="failed" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
      <p role="alert" class="flex-1 text-sm text-red-600 dark:text-red-400">
        {{ $t('admin.usage.projectBoard.loadFailed') }}
      </p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-admin-project-board-retry"
        @click="load"
      >
        {{ $t('common.retry') }}
      </button>
    </div>

    <template v-else-if="numbers">
      <p
        v-if="!numbers.enabled"
        class="mt-4 text-sm txt-primary"
        data-testid="state-admin-project-board-off"
      >
        {{ $t('admin.usage.projectBoard.off') }}
      </p>

      <dl class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-3" :aria-busy="loading">
        <div
          v-for="rate in rates"
          :key="rate.id"
          class="rounded-lg bg-chat p-4"
          :data-testid="`item-admin-project-board-${rate.id}`"
        >
          <dt class="text-sm txt-secondary">
            {{ $t(`admin.usage.projectBoard.${rate.id}`) }}
          </dt>
          <dd class="mt-1 text-3xl font-bold txt-primary">{{ rate.value }}</dd>
          <dd v-if="rate.total" class="mt-1 text-sm txt-secondary">
            {{
              $t(`admin.usage.projectBoard.${rate.id}Count`, {
                part: number(rate.part),
                total: number(rate.total),
              })
            }}
          </dd>
          <dd class="mt-2 text-sm txt-primary">
            {{ $t(`admin.usage.projectBoard.${rate.id}Goal`, { percent: percent(rate.goal) }) }}
            ·
            <span class="font-medium" data-testid="text-verdict">
              {{ $t(`admin.usage.projectBoard.${rate.verdict}`) }}
            </span>
          </dd>
          <dd v-if="rate.extra" class="mt-1 text-sm txt-secondary">{{ rate.extra }}</dd>
        </div>

        <div class="rounded-lg bg-chat p-4" data-testid="item-admin-project-board-opens">
          <dt class="text-sm txt-secondary">{{ $t('admin.usage.projectBoard.opens') }}</dt>
          <dd class="mt-1 text-3xl font-bold txt-primary">{{ number(numbers.opens.times) }}</dd>
          <dd v-if="numbers.opens.projects" class="mt-1 text-sm txt-secondary">
            {{
              $t(
                'admin.usage.projectBoard.opensProjects',
                { count: number(numbers.opens.projects) },
                numbers.opens.projects
              )
            }}
          </dd>
        </div>
      </dl>

      <h3 class="mt-6 text-sm font-semibold txt-primary">
        {{ $t('admin.usage.projectBoard.thirdWeek') }}
      </h3>
      <p class="mt-1 max-w-3xl text-sm txt-secondary">
        {{ $t('admin.usage.projectBoard.thirdWeekHint') }}
      </p>
      <dl class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2">
        <div
          v-for="week in weeks"
          :key="week.id"
          class="rounded-lg bg-chat p-4"
          :data-testid="`item-admin-project-board-${week.id}`"
        >
          <dt class="text-sm txt-secondary">{{ $t(`admin.usage.projectBoard.${week.id}`) }}</dt>
          <dd class="mt-1 text-xl font-bold txt-primary">{{ week.value }}</dd>
          <dd v-if="week.total" class="mt-1 text-sm txt-secondary">
            {{
              $t('admin.usage.projectBoard.projects', {
                part: number(week.part),
                total: number(week.total),
              })
            }}
          </dd>
        </div>
      </dl>
      <p
        v-if="weeks.some((week) => week.total < ENOUGH)"
        class="mt-3 text-sm txt-secondary"
        data-testid="text-admin-project-board-few"
      >
        {{ $t('admin.usage.projectBoard.thirdWeekFew', { count: ENOUGH }) }}
      </p>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  adminUsageApi,
  type ProjectBoardUsage,
  type UsagePeriod,
} from '@/services/api/adminUsageApi'

/**
 * The numbers the project board is judged by, each with its goal. A share
 * of a handful is no verdict, so below a minimum the panel says that
 * instead of "met" or "missed".
 */
const props = defineProps<{ period: UsagePeriod }>()

/** From this many on a share is judged. */
const ENOUGH = 20

const { t, locale } = useI18n()
const numbers = ref<ProjectBoardUsage | null>(null)
const loading = ref(false)
const failed = ref(false)
let reads = 0

async function load(): Promise<void> {
  const read = ++reads
  loading.value = true
  failed.value = false
  try {
    const answer = await adminUsageApi.projectBoard(props.period)
    if (read === reads) numbers.value = answer
  } catch {
    if (read === reads) failed.value = true
  } finally {
    if (read === reads) loading.value = false
  }
}

function number(value: number): string {
  return value.toLocaleString(locale.value)
}

function percent(value: number): string {
  return (value / 100).toLocaleString(locale.value, { style: 'percent', maximumFractionDigits: 1 })
}

function share(part: number, total: number): string {
  return total === 0 ? t('admin.usage.projectBoard.none') : percent((part / total) * 100)
}

function verdict(total: number, met: boolean): 'few' | 'met' | 'missed' {
  if (total < ENOUGH) return 'few'
  return met ? 'met' : 'missed'
}

const rates = computed(() => {
  if (!numbers.value) return []
  const { changes, proposals, goals } = numbers.value
  const answered = proposals.accepted + proposals.rejected
  return [
    {
      id: 'undone',
      part: changes.undone,
      total: changes.written,
      value: share(changes.undone, changes.written),
      goal: goals.undoneBelow,
      verdict: verdict(changes.written, changes.undone * 100 < goals.undoneBelow * changes.written),
      extra: changes.removed
        ? t('admin.usage.projectBoard.removed', { count: number(changes.removed) })
        : '',
    },
    {
      id: 'accepted',
      part: proposals.accepted,
      total: answered,
      value: share(proposals.accepted, answered),
      goal: goals.acceptedAbove,
      verdict: verdict(answered, proposals.accepted * 100 > goals.acceptedAbove * answered),
      extra: proposals.waiting
        ? t('admin.usage.projectBoard.waiting', { count: number(proposals.waiting) })
        : '',
    },
  ]
})

const weeks = computed(() => {
  if (!numbers.value) return []
  const { withBoard, withoutBoard } = numbers.value.thirdWeek
  return [
    { id: 'withBoard', ...withBoard },
    { id: 'withoutBoard', ...withoutBoard },
  ].map(({ id, used, projects }) => ({
    id,
    part: used,
    total: projects,
    value: share(used, projects),
  }))
})

watch(() => props.period, load, { immediate: true })
</script>
