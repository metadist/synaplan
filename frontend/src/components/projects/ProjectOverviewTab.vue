<template>
  <section
    ref="section"
    tabindex="-1"
    class="focus:outline-none"
    data-testid="section-project-overview"
  >
    <ProjectBoardFilesLine :files="files ?? null" />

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
      v-else-if="view.empty && board.rest.value === null"
      :title="$t('projects.overview.empty')"
      :icon="Squares2X2Icon"
      :action-label="$t('projects.items.quick.label.task')"
      :action-icon="PlusIcon"
      test-id="text-project-overview-empty"
      action-test-id="btn-project-overview-add"
      @action="emit('open', 'tasks', 'line')"
    />

    <template v-else>
      <ProjectStatusLine
        v-if="status?.text.value"
        :text="status.text.value"
        :items="board.items.value"
        @open="(item) => emit('open', item.kind === 'date' ? 'calendar' : 'tasks', 'item', item.id)"
      />
      <p
        v-if="progress"
        class="mb-4 text-sm txt-secondary"
        data-testid="text-project-overview-progress"
      >
        {{ progress }}
      </p>

      <ProjectToConfirm
        v-if="view.toConfirm.length > 0"
        :items="view.toConfirm"
        :busy="board.busy.value"
        :currency="project.currency"
        :only-mine="board.onlyMine"
        @done="(item, done) => keepingFocus(item, () => board.setDone(item, done))"
        @answer="(item, yes) => keepingFocus(item, () => board.answer(item, yes))"
        @answer-all="answerAll"
        @show="(item) => keepingFocus(item, () => board.showToAll(item))"
        @remove="(item) => keepingFocus(item, () => board.remove(item))"
        @open-file="(fileId) => emit('openFile', fileId)"
      />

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
            :downloadable="board.savesDates.value"
            :late="view.overdue.has(item.id)"
            :only-mine="board.onlyMine(item)"
            :currency="project.currency"
            @done="(done) => keepingFocus(item, () => board.setDone(item, done))"
            @answer="(yes) => keepingFocus(item, () => board.answer(item, yes))"
            @remove="keepingFocus(item, () => board.remove(item))"
            @open-file="(fileId) => emit('openFile', fileId)"
            @download="board.saveDate(item)"
            @show="keepingFocus(item, () => board.showToAll(item))"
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

      <ProjectItemsRest v-if="board.rest.value === 'failed'" :board="board" />
    </template>

    <!-- Under whatever the tab shows: the currency can be set before the first cost is there or confirmed. -->
    <component
      :is="owns ? 'label' : 'p'"
      v-if="project.currency && !board.loading.value && !board.failed.value"
      class="mt-6 flex flex-wrap items-center justify-end gap-x-3 gap-y-1 text-sm txt-secondary"
      data-testid="line-project-currency"
    >
      {{ $t('projects.overview.currency') }}
      <ProjectCurrencySelect v-if="owns" :project-id="project.id" :currency="project.currency" />
      <span v-else class="txt-primary" data-testid="text-project-currency">{{
        project.currency
      }}</span>
    </component>
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { PlusIcon, Squares2X2Icon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import ProjectBoardFilesLine from './ProjectBoardFilesLine.vue'
import ProjectCurrencySelect from './ProjectCurrencySelect.vue'
import ProjectItemRow from './ProjectItemRow.vue'
import ProjectItemsRest from './ProjectItemsRest.vue'
import ProjectStatusLine from './ProjectStatusLine.vue'
import ProjectToConfirm from './ProjectToConfirm.vue'
import { readBoardNow, useBoardNow } from '@/composables/useBoardNow'
import { useBoardRowFocus } from '@/composables/useBoardRowFocus'
import { useBoardSpot } from '@/composables/useBoardSpot'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { ProjectStatus } from '@/composables/useProjectStatus'
import type { BoardFiles, BoardItem } from '@/services/api/projectBoardApi'
import type { ProjectItem } from '@/services/api/projectsApi'
import { ownsProject } from '@/utils/projectAccess'
import { overviewOf } from '@/utils/projectOverview'
import { statusAsOfText } from '@/utils/projectStatusText'

/**
 * The Overview tab of a project: its written status, how far its tasks are, what waits for a
 * yes, the next tasks and dates, and its costs and decisions. It reads the
 * list the Tasks and Calendar tabs read, so the three never differ. A card
 * is there only when it has something in it; the currency of the costs is
 * always there.
 */
const props = defineProps<{
  board: ProjectItems
  /** The project, for the currency of its costs. */
  project: Pick<ProjectItem, 'id' | 'currency' | 'role'>
  /** The written status of the board, once there is one. */
  status?: ProjectStatus
  /** The files the board has not read yet, once the server said so. */
  files?: BoardFiles | null
}>()
const emit = defineEmits<{
  /** Go to a tab: to the tab itself, to its line to add something, or to one item in it. */
  open: [tab: 'tasks' | 'calendar', focus: 'tab' | 'line' | 'item', itemId?: string]
  openFile: [fileId: number]
}>()

type CardKey = 'tasks' | 'dates' | 'costs' | 'decisions'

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

const { t, locale } = useI18n()
const owns = computed(() => ownsProject(props.project))

/** Read with the list, so "overdue" and "next" hold for what is shown. */
const now = useBoardNow()
watch(() => props.board.items.value, readBoardNow)

const view = computed(() => overviewOf(props.board.items.value, now.value))
const totalTasks = computed(() => view.value.openTasks + view.value.doneTasks)

/** How many tasks are done, once the done ones of a long list are there too. */
const doneText = computed(() => {
  const rest = props.board.rest.value
  if (rest !== null) return rest === 'loading' ? t('projects.items.restLoading') : ''
  const total = totalTasks.value
  if (total === 0) return ''
  return t('projects.overview.progress', { done: view.value.doneTasks, total }, total)
})

/** When the status above was written, and how many tasks are done. */
const progress = computed(() => {
  const at = props.status?.text.value ? props.status.at.value : null
  return [at ? statusAsOfText(at, now.value, locale.value, t) : '', doneText.value]
    .filter((part) => part !== '')
    .join(' ')
})

const cards = computed<Card[]>(() => {
  const all: Card[] = [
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
  // Costs and decisions come with the rest of a long list: a few of them would pass for all.
  const there = props.board.rest.value === null ? all : all.filter((card) => !card.counted)
  return there.filter((card) => card.items.length > 0)
})

/** The cards a person opened in full. */
const whole = ref(new Set<CardKey>())

function toggle(key: CardKey): void {
  const next = new Set(whole.value)
  if (!next.delete(key)) next.add(key)
  whole.value = next
}

useBoardSpot((item) => {
  const card = cards.value.find((one) => one.items.some((other) => other.id === item.id))
  if (card) whole.value = new Set(whole.value).add(card.key)
})

function listed(card: Card): BoardItem[] {
  return whole.value.has(card.key) ? card.items : card.items.slice(0, LIST_SHORT)
}

const section = ref<HTMLElement | null>(null)
/**
 * An item that left hands the keyboard to its neighbour in the same card, or
 * of the same source.
 * The last one of a card hands it to the tab itself, where no key acts on
 * another item.
 */
const keepingFocus = useBoardRowFocus(
  section,
  (root) => root,
  (row) =>
    row.closest<HTMLElement>(
      '[data-testid^="group-project-confirm-"], [data-testid^="card-project-overview-"]'
    )
)

/** The button leaves with its group, or was disabled meanwhile: the keyboard stays on the tab. */
async function answerAll(items: BoardItem[], yes: boolean): Promise<void> {
  await props.board.answerAll(items, yes)
  await nextTick()
  if (!document.activeElement || document.activeElement === document.body) section.value?.focus()
}
</script>
