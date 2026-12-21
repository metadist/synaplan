<template>
  <section :data-testid="`section-project-${kind}s`">
    <p v-if="board.loading.value" class="text-sm txt-secondary" role="status">
      {{ $t('projects.items.loading') }}
    </p>

    <div v-else-if="board.failed.value" class="flex flex-col items-start gap-3">
      <p class="text-sm text-red-600 dark:text-red-400" role="alert">
        {{ $t('projects.items.loadFailed') }}
      </p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-project-items-retry"
        @click="board.load()"
      >
        {{ $t('projects.items.retry') }}
      </button>
    </div>

    <EmptyState
      v-else-if="mine.length === 0"
      :title="$t(`projects.items.empty.${kind}`)"
      :hint="$t(`projects.items.emptyHint.${kind}`)"
      :icon="kind === 'task' ? ClipboardDocumentCheckIcon : CalendarDaysIcon"
      :test-id="`text-project-${kind}s-empty`"
    />

    <template v-else>
      <div
        class="mb-4 flex flex-wrap gap-2"
        role="group"
        :aria-label="$t('projects.items.filterLabel')"
      >
        <button
          v-for="option in filters"
          :key="option"
          type="button"
          :class="['pill text-sm', filter === option && 'pill--active']"
          :aria-pressed="filter === option"
          :data-testid="`btn-project-items-filter-${option}`"
          @click="filter = option"
        >
          {{ $t(`projects.items.filter.${option}`) }}
        </button>
      </div>

      <p
        v-if="groups.length === 0"
        class="text-sm txt-secondary"
        data-testid="text-project-items-none"
      >
        {{ $t('projects.items.nothing') }}
      </p>

      <div
        v-for="group in groups"
        :key="group.key"
        class="mb-5"
        :data-testid="`group-project-items-${group.key}`"
      >
        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide txt-secondary">
          {{ heading(group) }} · {{ group.items.length }}
        </h3>
        <ul class="flex flex-col gap-2">
          <ProjectItemRow
            v-for="item in group.items"
            :key="item.id"
            :item="item"
            :busy="board.busy.value.has(item.id)"
            :late="group.kind === 'overdue'"
            @done="(done) => board.setDone(item, done)"
            @answer="(yes) => board.answer(item, yes)"
            @remove="board.remove(item)"
          />
        </ul>
      </div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CalendarDaysIcon, ClipboardDocumentCheckIcon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import ProjectItemRow from './ProjectItemRow.vue'
import type { ProjectItems } from '@/composables/useProjectItems'
import {
  groupDates,
  groupTasks,
  type BoardGroup,
  type DateFilter,
  type TaskFilter,
} from '@/utils/projectBoardGroups'

/**
 * The Tasks or the Calendar tab of a project: its tasks or dates as a list
 * in groups by day, with a choice of which ones to show.
 */
const props = defineProps<{ kind: 'task' | 'date'; board: ProjectItems }>()

const { t, locale } = useI18n()

const filters = computed<readonly (TaskFilter | DateFilter)[]>(() =>
  props.kind === 'task' ? ['all', 'open', 'done'] : ['upcoming', 'past']
)
const filter = ref<TaskFilter | DateFilter>(props.kind === 'task' ? 'all' : 'upcoming')

/** Read with the list, so "overdue" and "next 7 days" hold for what is shown. */
const now = ref(new Date())
watch(
  () => props.board.items.value,
  () => {
    now.value = new Date()
  }
)

const mine = computed(() =>
  props.board.items.value.filter((item) => item.kind === props.kind && item.state !== 'dropped')
)

const groups = computed<BoardGroup[]>(() =>
  props.kind === 'task'
    ? groupTasks(mine.value, filter.value as TaskFilter, now.value)
    : groupDates(mine.value, filter.value as DateFilter, now.value)
)

function heading(group: BoardGroup): string {
  if (group.kind !== 'month' || !group.month) return t(`projects.items.group.${group.kind}`)
  return new Intl.DateTimeFormat(locale.value, { month: 'long', year: 'numeric' }).format(
    group.month
  )
}
</script>
