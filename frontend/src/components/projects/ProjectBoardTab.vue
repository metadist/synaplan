<template>
  <section ref="section" :data-testid="`section-project-${kind}s`">
    <ProjectQuickAdd v-if="!board.failed.value" :kind="kind" :quick="quick" @added="reveal" />
    <ProjectCalendarDrop
      v-if="kind === 'date' && calendar && !board.failed.value"
      :calendar="calendar"
    />
    <ProjectCalendarFeed
      v-if="kind === 'date' && projectId && board.savesDates.value && !board.failed.value"
      :project-id="projectId"
    />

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
      v-else-if="mine.length === 0 && board.rest.value === null"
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
        v-if="groups.length === 0 && complete"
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
          {{ heading(group) }}<template v-if="counted(group)"> · {{ group.items.length }}</template>
        </h3>
        <ProjectRows
          v-slot="{ row: item }"
          :rows="group.items"
          :wanted="wanted"
          :partial="!counted(group)"
          class="flex flex-col gap-2"
        >
          <ProjectItemRow
            :item="item"
            :busy="board.busy.value.has(item.id)"
            :downloadable="board.savesDates.value"
            :late="group.kind === 'overdue'"
            :only-mine="board.onlyMine(item)"
            @done="(done) => keepingFocus(item, () => board.setDone(item, done))"
            @answer="(yes) => keepingFocus(item, () => board.answer(item, yes))"
            @remove="keepingFocus(item, () => board.remove(item))"
            @open-file="(fileId) => emit('openFile', fileId)"
            @download="board.saveDate(item)"
            @show="keepingFocus(item, () => board.showToAll(item))"
          />
        </ProjectRows>
      </div>

      <ProjectItemsRest v-if="!complete" :board="board" />
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CalendarDaysIcon, ClipboardDocumentCheckIcon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import ProjectCalendarDrop from './ProjectCalendarDrop.vue'
import ProjectCalendarFeed from './ProjectCalendarFeed.vue'
import ProjectItemRow from './ProjectItemRow.vue'
import ProjectItemsRest from './ProjectItemsRest.vue'
import ProjectQuickAdd from './ProjectQuickAdd.vue'
import ProjectRows from './ProjectRows.vue'
import { readBoardNow, useBoardNow } from '@/composables/useBoardNow'
import { useBoardRowFocus } from '@/composables/useBoardRowFocus'
import { useBoardSpot } from '@/composables/useBoardSpot'
import type { ProjectCalendarFiles } from '@/composables/useProjectCalendarFiles'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { ProjectQuickAdd as QuickAdd } from '@/composables/useProjectQuickAdd'
import type { BoardItem } from '@/services/api/projectBoardApi'
import {
  groupDates,
  groupTasks,
  type BoardGroup,
  type DateFilter,
  type TaskFilter,
} from '@/utils/projectBoardGroups'

/**
 * The Tasks or the Calendar tab of a project: its tasks or dates as a list
 * in groups by day, with a line to add one and a choice of which ones to show.
 */
const props = defineProps<{
  kind: 'task' | 'date'
  board: ProjectItems
  quick: QuickAdd
  calendar?: ProjectCalendarFiles
  projectId?: string
}>()
const emit = defineEmits<{ openFile: [fileId: number] }>()

const { t, locale } = useI18n()

const filters = computed<readonly (TaskFilter | DateFilter)[]>(() =>
  props.kind === 'task' ? ['all', 'open', 'done'] : ['upcoming', 'past']
)
const filter = ref<TaskFilter | DateFilter>(props.kind === 'task' ? 'all' : 'upcoming')

/** Read with the list, so "overdue" and "next 7 days" hold for what is shown. */
const now = useBoardNow()
watch(() => props.board.items.value, readBoardNow)

const mine = computed(() =>
  props.board.items.value.filter((item) => item.kind === props.kind && item.state !== 'dropped')
)

function grouped(items: BoardItem[], by: TaskFilter | DateFilter): BoardGroup[] {
  return props.kind === 'task'
    ? groupTasks(items, by as TaskFilter, now.value)
    : groupDates(items, by as DateFilter, now.value)
}

const groups = computed(() => grouped(mine.value, filter.value))

/**
 * Whether this view is all there. Of a long list, what is over or done may
 * still be missing: what has come is shown, and nothing is said of the rest.
 */
const complete = computed(
  () => props.board.rest.value === null || filter.value === 'open' || filter.value === 'upcoming'
)

/** Whether the number of a group holds: the tasks that are not done are there from the start. */
function counted(group: BoardGroup): boolean {
  return complete.value || (group.kind !== 'done' && group.kind !== 'month')
}

/** The ids of what was added, changed or asked for last: a long group opens for them. */
const wanted = ref<string[]>([])

/** What was just added is on screen: a filter that hides it gives way. */
function reveal(added: BoardItem[]): void {
  wanted.value = added.map((item) => item.id)
  const shows = (by: TaskFilter | DateFilter) => grouped(added, by).length > 0
  if (!shows(filter.value)) filter.value = filters.value.find(shows) ?? filter.value
}

useBoardSpot((item) => {
  if (item.kind === props.kind) reveal([item])
})

const section = ref<HTMLElement | null>(null)

/** No item is left to stand on: the filter in use, else the line to add with. */
const keep = useBoardRowFocus(
  section,
  (root) =>
    root.querySelector<HTMLElement>('[aria-pressed="true"]') ??
    root.querySelector<HTMLElement>('[data-testid="input-project-quick"]')
)

/** A change of an item: the line above forgets what it last added, the keyboard stays. */
function keepingFocus(item: BoardItem, change: () => Promise<void>): Promise<void> {
  props.quick.forget(props.kind)
  return keep(item, async () => {
    await change()
    // It may have gone to another group.
    wanted.value = [item.id]
  })
}

function heading(group: BoardGroup): string {
  if (group.kind !== 'month' || !group.month) return t(`projects.items.group.${group.kind}`)
  return new Intl.DateTimeFormat(locale.value, { month: 'long', year: 'numeric' }).format(
    group.month
  )
}
</script>
