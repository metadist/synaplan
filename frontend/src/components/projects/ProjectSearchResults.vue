<template>
  <div class="flex flex-col gap-3">
    <div
      v-for="group in groups"
      :key="group.key"
      :data-testid="`group-project-search-${group.key}`"
    >
      <h3
        :id="`${uid}-${group.key}`"
        class="px-2 pb-1 text-xs font-semibold uppercase tracking-wide txt-secondary"
      >
        {{ $t(`projects.search.group.${group.key}`) }}
      </h3>
      <ul :aria-labelledby="`${uid}-${group.key}`">
        <li v-for="row in listed(group)" :key="row.key">
          <button
            type="button"
            class="flex w-full items-start gap-2 rounded-lg px-2 py-2 text-left hover:bg-black/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] dark:hover:bg-white/5"
            data-search-row
            :data-testid="`btn-project-search-${row.key}`"
            @click="row.open()"
          >
            <component
              :is="row.icon"
              class="mt-0.5 h-4 w-4 flex-shrink-0 txt-secondary"
              aria-hidden="true"
            />
            <span class="min-w-0 flex-1">
              <ProjectSearchText
                :parts="row.title"
                class="block text-sm txt-primary [overflow-wrap:anywhere]"
              />
              <ProjectSearchText
                v-if="row.detail"
                :parts="row.detail"
                class="block text-xs txt-secondary [overflow-wrap:anywhere]"
              />
              <span v-if="row.about" class="block text-xs txt-secondary [overflow-wrap:anywhere]">{{
                row.about
              }}</span>
            </span>
          </button>
        </li>
      </ul>
      <button
        v-if="group.short && group.rows.length > LIST_SHORT"
        type="button"
        :class="MORE"
        :aria-expanded="whole.has(group.key)"
        data-search-row
        :data-testid="`btn-project-search-all-${group.key}`"
        @click="toggle(group.key)"
      >
        {{
          whole.has(group.key)
            ? $t('projects.overview.showLess')
            : $t('projects.overview.showAll', { count: group.rows.length })
        }}
      </button>
    </div>
    <p
      v-if="moreFailed"
      class="px-2 text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-project-search-more-failed"
    >
      {{ $t('projects.search.failed') }}
    </p>
    <button
      v-if="found.next !== null"
      type="button"
      :class="MORE"
      :aria-disabled="loadingMore"
      data-search-row
      data-testid="btn-project-search-more"
      @click="emit('more')"
    >
      {{ loadingMore ? $t('common.loading') : $t('projects.search.more') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, useId, watch, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  BanknotesIcon,
  CalendarDaysIcon,
  ChatBubbleLeftRightIcon,
  CheckBadgeIcon,
  ClipboardDocumentCheckIcon,
  DocumentIcon,
  DocumentTextIcon,
} from '@heroicons/vue/24/outline'
import ProjectSearchText from './ProjectSearchText.vue'
import type {
  ProjectSearchAnswer,
  SearchItemHit,
  SearchPart,
} from '@/services/api/projectSearchApi'
import { isDefaultChatTitle } from '@/stores/chats'
import { displaySessionTitle } from '@/utils/displaySessionTitle'

/** What a search in a project found, by kind; each row opens its place. */
const props = defineProps<{
  found: ProjectSearchAnswer
  loadingMore: boolean
  moreFailed: boolean
}>()
const emit = defineEmits<{
  openChat: [chatId: number, messageId?: number]
  openItem: [item: SearchItemHit]
  openFile: [fileId: number]
  more: []
}>()

type GroupKey = 'chats' | 'items' | 'files' | 'messages'

interface Row {
  key: string
  icon: Component
  title: SearchPart[]
  detail?: SearchPart[] | null
  about?: string
  open: () => void
}

interface Group {
  key: GroupKey
  rows: Row[]
  /** Starts short, so the messages below stay in sight. */
  short: boolean
}

const LIST_SHORT = 3

const MORE =
  'mt-1 self-start rounded px-2 py-2 text-left text-sm font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]'

const ITEM_ICONS: Record<SearchItemHit['kind'], Component> = {
  task: ClipboardDocumentCheckIcon,
  date: CalendarDaysIcon,
  decision: CheckBadgeIcon,
  cost: BanknotesIcon,
  note: DocumentTextIcon,
}

const { t, locale } = useI18n()
const uid = useId()

function chatName(title: string | null): string {
  return !title || isDefaultChatTitle(title) ? t('chat.newChat') : displaySessionTitle(title)
}

function day(at: string | null): string {
  const time = at ? Date.parse(at) : Number.NaN
  return Number.isNaN(time)
    ? ''
    : new Date(time).toLocaleDateString(locale.value, { dateStyle: 'medium' })
}

function itemAbout(item: SearchItemHit): string {
  const state =
    item.state === 'proposed'
      ? t('projects.items.toConfirm')
      : item.state === 'done' && item.kind === 'task'
        ? t('projects.items.filter.done')
        : ''
  return [t(`projects.search.kind.${item.kind}`), state].filter((part) => part !== '').join(' · ')
}

const groups = computed<Group[]>(() => {
  const all: Group[] = [
    {
      key: 'chats',
      short: true,
      rows: props.found.chats.map((chat) => ({
        key: `chat-${chat.id}`,
        icon: ChatBubbleLeftRightIcon,
        title: chat.title,
        open: () => emit('openChat', chat.id),
      })),
    },
    {
      key: 'items',
      short: true,
      rows: props.found.items.map((item) => ({
        key: `item-${item.id}`,
        icon: ITEM_ICONS[item.kind],
        title: item.title,
        detail: item.detail,
        about: itemAbout(item),
        open: () => emit('openItem', item),
      })),
    },
    {
      key: 'files',
      short: true,
      rows: props.found.files.map((file) => ({
        key: `file-${file.id}`,
        icon: DocumentIcon,
        title: file.name,
        open: () => emit('openFile', file.id),
      })),
    },
    {
      key: 'messages',
      short: false,
      rows: props.found.messages.map((message) => ({
        key: `message-${message.id}`,
        icon: ChatBubbleLeftRightIcon,
        title: message.passage,
        about: [
          t(`projects.search.from.${message.from}`),
          chatName(message.chatTitle),
          day(message.at),
        ]
          .filter((part) => part !== '')
          .join(' · '),
        open: () => emit('openChat', message.chatId, message.id),
      })),
    },
  ]
  return all.filter((group) => group.rows.length > 0)
})

/** The groups a person opened in full; another search starts short again. */
const whole = ref(new Set<GroupKey>())
watch(
  () => props.found.items,
  () => (whole.value = new Set())
)

function toggle(key: GroupKey): void {
  const next = new Set(whole.value)
  if (!next.delete(key)) next.add(key)
  whole.value = next
}

function listed(group: Group): Row[] {
  return !group.short || whole.value.has(group.key) ? group.rows : group.rows.slice(0, LIST_SHORT)
}
</script>
