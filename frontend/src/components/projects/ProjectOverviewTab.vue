<template>
  <section
    ref="section"
    tabindex="-1"
    class="focus:outline-none"
    data-testid="section-project-overview"
  >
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
      v-else-if="view.empty"
      :title="$t('projects.overview.empty')"
      :icon="Squares2X2Icon"
      :action-label="$t('projects.items.quick.label.task')"
      :action-icon="PlusIcon"
      test-id="text-project-overview-empty"
      action-test-id="btn-project-overview-add"
      @action="emit('open', 'tasks', 'line')"
    />

    <template v-else>
      <p
        v-if="totalTasks > 0"
        class="mb-4 text-sm txt-secondary"
        data-testid="text-project-overview-progress"
      >
        {{
          $t('projects.overview.progress', { done: view.doneTasks, total: totalTasks }, totalTasks)
        }}
      </p>

      <div
        v-for="card in cards"
        :key="card.key"
        class="mb-5"
        :data-testid="`card-project-overview-${card.key}`"
      >
        <div class="mb-2 flex items-baseline gap-x-3">
          <h3 class="text-xs font-semibold uppercase tracking-wide txt-secondary">
            {{ card.title }}<template v-if="card.counted"> · {{ card.items.length }}</template>
          </h3>
          <button
            v-if="card.link"
            type="button"
            :class="[LINK, 'ml-auto txt-brand']"
            :data-testid="`btn-project-overview-${card.key}-all`"
            @click="emit('open', card.link.tab, 'tab')"
          >
            {{ card.link.label }}
          </button>
        </div>
        <ul class="flex flex-col gap-2">
          <ProjectItemRow
            v-for="item in listed(card)"
            :key="item.id"
            :item="item"
            :busy="board.busy.value.has(item.id)"
            :late="view.overdue.has(item.id)"
            :currency="currency"
            @done="(done) => keepingFocus(item, () => board.setDone(item, done))"
            @answer="(yes) => keepingFocus(item, () => board.answer(item, yes))"
            @remove="keepingFocus(item, () => board.remove(item))"
          />
        </ul>
        <button
          v-if="card.items.length > LIST_SHORT"
          type="button"
          class="btn-secondary mt-2 px-4 py-2.5 text-sm font-medium"
          :aria-expanded="whole.has(card.key)"
          :data-testid="`btn-project-overview-${card.key}-more`"
          @click="toggle(card.key)"
        >
          {{
            whole.has(card.key)
              ? $t('projects.overview.showLess')
              : $t('projects.overview.showAll', { count: card.items.length })
          }}
        </button>
      </div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { PlusIcon, Squares2X2Icon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import ProjectItemRow from './ProjectItemRow.vue'
import { readBoardNow, useBoardNow } from '@/composables/useBoardNow'
import { useBoardRowFocus } from '@/composables/useBoardRowFocus'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { overviewOf } from '@/utils/projectOverview'

/**
 * The Overview tab of a project: how far its tasks are, what waits for a
 * yes, the next tasks and dates, and its costs and decisions. It reads the
 * list the Tasks and Calendar tabs read, so the three never differ. A card
 * is there only when it has something in it.
 */
const props = defineProps<{
  board: ProjectItems
  /** The ISO 4217 code of the project's costs. */
  currency?: string | null
}>()
const emit = defineEmits<{
  /** Go to a tab: to the tab itself, or to its line to add something. */
  open: [tab: 'tasks' | 'calendar', focus: 'tab' | 'line']
}>()

type CardKey = 'confirm' | 'tasks' | 'dates' | 'costs' | 'decisions'

interface Card {
  key: CardKey
  title: string
  items: BoardItem[]
  /** The heading says how many there are. */
  counted: boolean
  link?: { tab: 'tasks' | 'calendar'; label: string }
}

/** A list longer than this starts short, with a button for the rest. */
const LIST_SHORT = 5

const LINK =
  '-my-1 rounded px-1 py-1 text-sm font-medium hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]'

const { t } = useI18n()

/** Read with the list, so "overdue" and "next" hold for what is shown. */
const now = useBoardNow()
watch(() => props.board.items.value, readBoardNow)

const view = computed(() => overviewOf(props.board.items.value, now.value))
const totalTasks = computed(() => view.value.openTasks + view.value.doneTasks)

const cards = computed<Card[]>(() => {
  const all: Card[] = [
    {
      key: 'confirm',
      title: t('projects.items.toConfirm'),
      items: view.value.toConfirm,
      counted: true,
    },
    {
      key: 'tasks',
      title: t('projects.overview.nextTasks'),
      items: view.value.nextTasks,
      counted: false,
      link: {
        tab: 'tasks',
        label: t('projects.overview.allTasks', { count: view.value.openTasks }),
      },
    },
    {
      key: 'dates',
      title: t('projects.overview.nextDates'),
      items: view.value.nextDates,
      counted: false,
      link: { tab: 'calendar', label: t('projects.tabs.calendar') },
    },
    { key: 'costs', title: t('projects.overview.costs'), items: view.value.costs, counted: true },
    {
      key: 'decisions',
      title: t('projects.overview.decisions'),
      items: view.value.decisions,
      counted: true,
    },
  ]
  return all.filter((card) => card.items.length > 0)
})

/** The cards a person opened in full. */
const whole = ref(new Set<CardKey>())

function toggle(key: CardKey): void {
  const next = new Set(whole.value)
  if (!next.delete(key)) next.add(key)
  whole.value = next
}

function listed(card: Card): BoardItem[] {
  return whole.value.has(card.key) ? card.items : card.items.slice(0, LIST_SHORT)
}

const section = ref<HTMLElement | null>(null)
/**
 * An item that left hands the keyboard to its neighbour in the same card.
 * The last one of a card hands it to the tab itself, where no key acts on
 * another item.
 */
const keepingFocus = useBoardRowFocus(
  section,
  (root) => root,
  (row) => row.closest<HTMLElement>('[data-testid^="card-project-overview-"]')
)
</script>
