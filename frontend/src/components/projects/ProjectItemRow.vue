<template>
  <li
    class="flex items-start gap-x-3 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2.5"
    :data-testid="`item-project-board-${item.id}`"
    :data-state="item.state"
  >
    <!-- The day of a date moves above its title where the two do not fit side by side. -->
    <div class="flex min-w-0 flex-1 items-start gap-x-3" :class="isDate && 'flex-wrap'">
      <p
        v-if="isDate"
        class="w-32 flex-shrink-0 text-sm font-medium txt-primary"
        data-testid="text-project-item-day"
      >
        {{ startDay }}
      </p>
      <QuestionMarkCircleIcon
        v-else-if="proposed"
        class="mt-0.5 h-5 w-5 flex-shrink-0 txt-secondary"
        aria-hidden="true"
      />
      <component
        :is="isCost ? BanknotesIcon : isNote ? DocumentTextIcon : CheckBadgeIcon"
        v-else-if="!isTask"
        class="mt-0.5 h-5 w-5 flex-shrink-0 txt-secondary"
        aria-hidden="true"
      />
      <!-- The label is the touch target: the box alone is 20 pixels. -->
      <label v-else class="-m-2 flex flex-shrink-0 cursor-pointer p-2">
        <input
          type="checkbox"
          class="checkbox-brand mt-0.5"
          :checked="done"
          :disabled="busy"
          :aria-label="$t('projects.items.markDone', { title: item.title })"
          data-testid="input-project-item-done"
          @change="emit('done', !done)"
        />
      </label>

      <div class="min-w-0 flex-1" :class="isDate && 'basis-44'">
        <!-- An amount moves below the title where the two do not fit side by side. -->
        <div class="flex flex-wrap gap-x-3">
          <p
            class="min-w-0 flex-1 basis-40 break-words text-sm"
            :class="isTask && done ? 'txt-secondary line-through' : 'txt-primary'"
            data-testid="text-project-item-title"
          >
            {{ item.title }}
          </p>
          <p
            v-if="amountText"
            class="whitespace-nowrap pr-1 text-sm font-medium tabular-nums txt-primary"
            data-testid="text-project-item-amount"
          >
            {{ amountText }}
          </p>
        </div>
        <p v-if="item.detail" class="line-clamp-2 break-words text-xs txt-secondary">
          {{ item.detail }}
        </p>
        <p v-if="facts.length > 0 || dueText" class="break-words text-xs txt-secondary">
          <span
            v-if="dueText"
            :class="late && 'font-medium text-red-600 dark:text-red-400'"
            data-testid="text-project-item-due"
            >{{ dueText }}</span
          >
          <!-- By position: a place and a contact can say the same. -->
          <template v-for="(fact, index) in facts" :key="index">
            <span v-if="index > 0 || dueText" aria-hidden="true"> · </span>{{ fact }}
          </template>
        </p>
        <p v-if="item.sourceFile && !underSource" class="text-xs txt-secondary">
          <button
            type="button"
            class="max-w-full rounded text-left [overflow-wrap:anywhere] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
            data-testid="btn-project-item-file"
            @click="emit('openFile', item.sourceFile.id)"
          >
            {{ $t('projects.items.fromFile', { name: item.sourceFile.name }) }}
          </button>
        </p>
        <ProjectOnlyYou v-if="onlyMine" :name="item.title" :busy="busy" @show="emit('show')" />
        <p
          v-if="proposal"
          class="mt-1 text-sm txt-secondary"
          data-testid="text-project-item-proposal"
        >
          {{ proposal }}
          <!-- Which file asks, before the yes: the date itself may come from another one. -->
          <button
            v-if="item.proposedChangeFile && !underSource"
            type="button"
            class="max-w-full rounded text-left text-xs [overflow-wrap:anywhere] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
            data-testid="btn-project-item-change-file"
            @click="emit('openFile', item.proposedChangeFile.id)"
          >
            {{ $t('projects.items.fromFile', { name: item.proposedChangeFile.name }) }}
          </button>
          <span class="whitespace-nowrap">
            <button
              type="button"
              :class="[LINK, 'txt-brand']"
              :disabled="busy"
              data-testid="btn-project-item-yes"
              @click="emit('answer', true)"
            >
              {{ $t('projects.board.yes') }}
            </button>
            <button
              type="button"
              :class="[LINK, 'ml-1 txt-secondary']"
              :disabled="busy"
              data-testid="btn-project-item-no"
              @click="emit('answer', false)"
            >
              {{ $t('projects.board.no') }}
            </button>
          </span>
        </p>
      </div>
    </div>

    <div class="flex flex-shrink-0 items-center gap-x-1">
      <button
        v-if="proposed"
        type="button"
        :class="[LINK, 'txt-brand']"
        :disabled="busy"
        data-testid="btn-project-item-add"
        @click="emit('answer', true)"
      >
        {{ $t('projects.board.add') }}
      </button>
      <ProjectDateMenu
        v-if="downloadable && isDate && !proposed"
        :title="item.title"
        @download="emit('download')"
      />
      <button
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg disabled:opacity-50"
        :disabled="busy"
        :aria-label="removeLabel"
        :title="removeLabel"
        data-testid="btn-project-item-remove"
        @click="proposed ? emit('answer', false) : emit('remove')"
      >
        <XMarkIcon class="h-5 w-5" aria-hidden="true" />
      </button>
    </div>
  </li>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  BanknotesIcon,
  CheckBadgeIcon,
  DocumentTextIcon,
  QuestionMarkCircleIcon,
  XMarkIcon,
} from '@heroicons/vue/24/outline'
import ProjectDateMenu from './ProjectDateMenu.vue'
import ProjectOnlyYou from './ProjectOnlyYou.vue'
import { useBoardNow } from '@/composables/useBoardNow'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardClockText, boardDayText } from '@/utils/projectBoardDay'
import { boardOccurrence, boardTime, repeatRhythm } from '@/utils/projectBoardGroups'
import { boardAmountText, proposedChangeText } from '@/utils/projectBoardText'

/**
 * One item of a project's board. A task is ticked; a date shows its day; a
 * cost shows its amount; a decision the day it was made; a note says that it
 * is one. An item the AI proposed waits here for "Add", and a change it
 * proposed to an item for a yes or no.
 */
const props = defineProps<{
  item: BoardItem
  /** The item waits for the server. */
  busy?: boolean
  /** An open task whose day is over. */
  late?: boolean
  /** The ISO 4217 code of the project's costs. */
  currency?: string | null
  /** The heading above the row already names the file it came from. */
  underSource?: boolean
  /** The heading above the row already says that it waits for an answer. */
  toConfirm?: boolean
  /** A date can be saved as a calendar file. */
  downloadable?: boolean
  /** The others in the project do not see it. */
  onlyMine?: boolean
}>()
const emit = defineEmits<{
  done: [done: boolean]
  answer: [yes: boolean]
  remove: []
  /** Show the file this item was read from. */
  openFile: [fileId: number]
  download: []
  /** Show it to everybody in the project. */
  show: []
}>()

const LINK =
  '-my-1 rounded px-1 py-1 text-sm font-medium hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50'

const { t, locale } = useI18n()

const isDate = computed(() => props.item.kind === 'date')
const isTask = computed(() => props.item.kind === 'task')
const isCost = computed(() => props.item.kind === 'cost')
const isNote = computed(() => props.item.kind === 'note')
const proposed = computed(() => props.item.state === 'proposed')
const done = computed(() => props.item.state === 'done')

const now = useBoardNow()

const day = (date: Date): string => boardDayText(date, locale.value, now.value)
const clock = (date: Date): string => boardClockText(date, locale.value)

const repeats = (rhythm: string): string => t(`projects.items.rhythm.${rhythm}`)

function sameDay(a: Date, b: Date): boolean {
  return a.toDateString() === b.toDateString()
}

/** When the date takes place: a repeating one at its next occurrence. */
const takes = computed(() => boardOccurrence(props.item, now.value))
const start = computed(() => takes.value?.start ?? null)
const startDay = computed(() => (start.value ? day(start.value) : ''))

/** A task's day, with its time of day when it has one. */
const dueText = computed(() => {
  const due = boardTime(props.item.dueAt)
  if (!due) return ''
  return props.item.allDay ? day(due) : `${day(due)}, ${clock(due)}`
})

/** A date's time of day, or how long it runs. */
function span(): string {
  const from = start.value
  if (!from) return ''
  const to = takes.value?.end ?? null
  if (to && !sameDay(from, to)) {
    const until = t('projects.items.until', { day: day(to) })
    return props.item.allDay ? until : `${clock(from)} ${until}, ${clock(to)}`
  }
  if (props.item.allDay) return t('projects.items.allDay')
  return to && to.getTime() !== from.getTime() ? `${clock(from)}–${clock(to)}` : clock(from)
}

/** A cost's amount; "about" in front of an estimate. */
const amountText = computed(() => {
  if (!isCost.value) return ''
  // A cost in another currency than the project's names its own.
  const amount = boardAmountText(
    props.item.amount,
    props.item.currency ?? props.currency,
    locale.value
  )
  return amount && props.item.estimated ? t('projects.items.about', { amount }) : amount
})

const facts = computed(() => {
  const item = props.item
  const rhythm = repeatRhythm(item.rrule)
  return [
    isDate.value ? span() : '',
    rhythm ? t(`projects.items.rhythm.${rhythm}`) : '',
    item.waitingSince ? t('projects.items.waiting') : '',
    item.place ?? '',
    item.contact ?? '',
    isDate.value && proposed.value && !props.toConfirm ? t('projects.items.toConfirm') : '',
    isNote.value ? t('projects.items.note') : '',
    isCost.value && done.value ? t('projects.items.paid') : '',
    props.item.kind === 'decision' ? day(new Date(props.item.createdAt)) : '',
  ].filter((fact) => fact !== '')
})

/** The change the AI proposes to this item, in a few words. */
const proposal = computed(() => {
  const fields = props.item.proposedChange
  if (!fields || proposed.value) return ''
  if (fields.state === 'done') return t('projects.items.proposedDone')
  if (fields.state === 'dropped') return t('projects.items.proposedCancelled')
  const { title, ...rest } = fields
  const shown = title === props.item.title ? rest : fields
  const gone = (what: string): string => t(`projects.items.gone.${what}`)
  const to = proposedChangeText(shown, day, clock, repeats, gone)
  return to ? t('projects.items.proposedChange', { to }) : t('projects.items.proposedPlain')
})

const removeLabel = computed(() =>
  t(proposed.value ? 'projects.items.reject' : 'projects.items.remove', {
    title: props.item.title,
  })
)
</script>
