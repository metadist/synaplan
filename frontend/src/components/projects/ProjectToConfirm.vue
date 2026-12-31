<template>
  <div class="mb-5" data-testid="card-project-overview-confirm">
    <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide txt-secondary">
      {{ $t('projects.items.toConfirm') }} · {{ items.length }}
    </h3>
    <div class="flex flex-col gap-4">
      <div
        v-for="source in sources"
        :key="source.key"
        role="group"
        :aria-label="nameOf(source) || $t('projects.items.toConfirm')"
        :data-testid="`group-project-confirm-${source.key}`"
      >
        <div class="mb-1 flex flex-wrap items-center gap-x-4">
          <p class="min-w-0 text-sm txt-secondary [overflow-wrap:anywhere]">
            <button
              v-if="source.file"
              type="button"
              class="max-w-full rounded text-left hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
              data-testid="btn-project-confirm-file"
              @click="emit('openFile', source.file.id)"
            >
              {{ nameOf(source) }}
            </button>
            <template v-else>{{ nameOf(source) }}</template>
          </p>
          <div v-if="source.items.length > 1" class="ml-auto flex flex-wrap gap-x-4">
            <button
              type="button"
              :class="[LINK, 'txt-brand']"
              :disabled="waits(source)"
              data-testid="btn-project-confirm-add-all"
              @click="emit('answerAll', source.items, true)"
            >
              {{ $t(YES_TO_ALL[yesToAll(source.items)], { count: source.items.length }) }}
            </button>
            <button
              type="button"
              :class="[LINK, 'txt-secondary']"
              :disabled="waits(source)"
              data-testid="btn-project-confirm-reject-all"
              @click="emit('answerAll', source.items, false)"
            >
              {{ $t('projects.items.rejectAll', { count: source.items.length }) }}
            </button>
          </div>
        </div>
        <ul class="flex flex-col gap-2">
          <ProjectItemRow
            v-for="item in listed(source)"
            :key="item.id"
            :item="item"
            :busy="busy.has(item.id)"
            :currency="currency"
            :under-source="source.from !== 'chat'"
            :only-mine="onlyMine?.(item)"
            to-confirm
            @done="(done) => emit('done', item, done)"
            @answer="(yes) => emit('answer', item, yes)"
            @remove="emit('remove', item)"
            @open-file="(fileId) => emit('openFile', fileId)"
            @show="emit('show', item)"
          />
        </ul>
        <button
          v-if="source.items.length > LIST_SHORT"
          type="button"
          class="btn-secondary mt-2 px-4 py-2.5 text-sm font-medium"
          :aria-expanded="whole.has(source.key)"
          data-testid="btn-project-confirm-more"
          @click="toggle(source.key)"
        >
          {{
            whole.has(source.key)
              ? $t('projects.overview.showLess')
              : $t('projects.overview.showAll', { count: source.items.length })
          }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ProjectItemRow from './ProjectItemRow.vue'
import { useBoardSpot } from '@/composables/useBoardSpot'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { proposalSources, yesToAll, type ProposalSource } from '@/utils/projectOverview'

/**
 * What the AI proposed and a person has not answered yet, by the file or
 * the chat it came from. Each entry is answered on its own; a source with
 * several can be answered in one go, the ones not shown yet included, which
 * is why both buttons say how many.
 */
const props = defineProps<{
  items: BoardItem[]
  /** Items that wait for an answer of the server. */
  busy: Set<string>
  /** The ISO 4217 code of the project's costs. */
  currency?: string | null
  /** Whether the others in the project do not see an item. */
  onlyMine?: (item: BoardItem) => boolean
}>()
const emit = defineEmits<{
  answer: [item: BoardItem, yes: boolean]
  answerAll: [items: BoardItem[], yes: boolean]
  done: [item: BoardItem, done: boolean]
  remove: [item: BoardItem]
  openFile: [fileId: number]
  show: [item: BoardItem]
}>()

/** A list longer than this starts short, with a button for the rest. */
const LIST_SHORT = 5

const LINK =
  'rounded py-2 text-sm font-medium hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50'

/** The button says what it does: a yes to cancellations removes dates. */
const YES_TO_ALL = {
  add: 'projects.items.addAll',
  remove: 'projects.items.removeAll',
  accept: 'projects.items.acceptAll',
} as const

const { t } = useI18n()

const sources = computed(() => proposalSources(props.items))

function nameOf(source: ProposalSource): string {
  if (source.file) return t('projects.items.fromFile', { name: source.file.name })
  if (source.from === 'hiddenFile') return ''
  if (source.from === 'goneFile') return t('projects.items.fromGoneFile')
  return t(source.from === 'pasted' ? 'projects.items.fromPasted' : 'projects.items.fromChat')
}

function waits(source: ProposalSource): boolean {
  return source.items.some((item) => props.busy.has(item.id))
}

/** The sources a person opened in full. */
const whole = ref(new Set<string>())

function toggle(key: string): void {
  const next = new Set(whole.value)
  if (!next.delete(key)) next.add(key)
  whole.value = next
}

useBoardSpot((item) => {
  const source = sources.value.find((one) => one.items.some((other) => other.id === item.id))
  if (source) whole.value = new Set(whole.value).add(source.key)
})

function listed(source: ProposalSource): BoardItem[] {
  return whole.value.has(source.key) ? source.items : source.items.slice(0, LIST_SHORT)
}
</script>
