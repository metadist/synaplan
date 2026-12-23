<template>
  <form class="mb-4" :data-testid="`form-project-quick-${kind}`" @submit.prevent="submit">
    <div class="flex gap-2">
      <input
        ref="field"
        v-model="line.text"
        type="text"
        maxlength="500"
        autocomplete="off"
        enterkeyhint="done"
        class="min-w-0 flex-1 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        :placeholder="$t(`projects.items.quick.placeholder.${kind}`)"
        :aria-label="$t(`projects.items.quick.label.${kind}`)"
        :aria-invalid="line.problem !== null"
        :aria-describedby="line.problem ? problemId : undefined"
        :readonly="line.adding"
        data-testid="input-project-quick"
        @input="quick.forget(kind)"
      />
      <button
        type="submit"
        class="btn-primary flex-shrink-0 px-4 py-2.5 text-sm font-medium disabled:opacity-50"
        :disabled="line.adding || line.text.trim() === ''"
        data-testid="btn-project-quick-add"
      >
        {{ $t('projects.board.add') }}
      </button>
    </div>
    <!-- Always there: a screen reader only announces a region it already knows. -->
    <p
      class="break-words text-sm txt-secondary"
      :class="status && 'mt-2'"
      role="status"
      data-testid="text-project-quick-status"
    >
      {{ status }}
    </p>
    <p
      v-if="line.problem"
      :id="problemId"
      class="mt-2 text-sm text-[var(--status-error-text)]"
      role="alert"
      data-testid="text-project-quick-problem"
    >
      {{ $t(`projects.items.quick.problem.${line.problem}`) }}
    </p>
  </form>
</template>

<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ProjectQuickAdd, QuickAddKind } from '@/composables/useProjectQuickAdd'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardClockText, boardDayText } from '@/utils/projectBoardDay'
import { boardTime, repeatRhythm } from '@/utils/projectBoardGroups'

/**
 * The line on top of the Tasks and the Calendar tab: type a task or a date
 * in plain words, press Enter, and read below what it became.
 */
const props = defineProps<{ kind: QuickAddKind; quick: ProjectQuickAdd }>()
const emit = defineEmits<{ added: [items: BoardItem[]] }>()

const { t, locale } = useI18n()
const field = ref<HTMLInputElement | null>(null)
const problemId = useId()

const line = computed(() => props.quick.lines.value[props.kind])

/** The title with the day, the time and the rhythm that were read, to check at a glance. */
function describe(item: BoardItem): string {
  const at = boardTime(item.kind === 'date' ? item.startAt : item.dueAt)
  const end = boardTime(item.endAt)
  const lastDay = at && end && end.toDateString() !== at.toDateString() ? end : null
  const rhythm = repeatRhythm(item.rrule)
  return [
    item.title,
    at ? boardDayText(at, locale.value) : '',
    at && !item.allDay ? boardClockText(at, locale.value) : '',
    lastDay ? t('projects.items.until', { day: boardDayText(lastDay, locale.value) }) : '',
    rhythm ? t(`projects.items.rhythm.${rhythm}`) : '',
  ]
    .filter((part) => part !== '')
    .join(', ')
}

const status = computed(() => {
  if (line.value.adding) return t('projects.items.quick.adding')
  if (line.value.added.length === 0) return ''
  const items = line.value.added.map(describe).join(' · ')
  return t(line.value.asTyped ? 'projects.items.quick.asTyped' : 'projects.items.quick.added', {
    items,
  })
})

async function submit(): Promise<void> {
  // The button is about to be disabled and would drop the focus.
  field.value?.focus()
  const items = await props.quick.submit(props.kind)
  if (items.length > 0) emit('added', items)
}
</script>
