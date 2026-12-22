<template>
  <StatusText />
</template>

<script setup lang="ts">
import { computed, h, ref, watch, type VNode } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBoardNow } from '@/composables/useBoardNow'
import { loadNamespaces } from '@/i18n/loader'
import { isSupportedLanguage } from '@/i18n/shared'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { statusLanguage, statusParts, type Translate } from '@/utils/projectStatusText'

/**
 * The written status on top of a project's Overview. The text comes from
 * a model: it is shown as plain text, never as markup. Its time words are
 * counted when it is read, in the language the status is written in, and
 * words that name an open task or date lead to it.
 */
const props = defineProps<{
  /** The status as the server stores it, with its markers. */
  text: string
  items: BoardItem[]
}>()
const emit = defineEmits<{
  open: [item: BoardItem]
}>()

const LINK =
  'rounded txt-brand underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]'

const { t, locale } = useI18n()
const now = useBoardNow()

/** The language of the time words: the status's own, once its words are loaded. */
const words = ref(locale.value)

watch(
  () => [statusLanguage(props.text), locale.value] as const,
  async ([written, page]) => {
    if (!written || written === page || !isSupportedLanguage(written)) {
      words.value = page
      return
    }
    try {
      await loadNamespaces(written, ['chat'])
      if (statusLanguage(props.text) === written) words.value = written
    } catch {
      words.value = page
    }
  },
  { immediate: true }
)

const inWords: Translate = (key, named = {}, plural) =>
  plural === undefined
    ? t(key, named, { locale: words.value })
    : t(key, named, { plural, locale: words.value })

const parts = computed(() => statusParts(props.text, props.items, now.value, words.value, inWords))

function tabOf(item: BoardItem): string {
  return item.kind === 'date' ? 'calendar' : 'tasks'
}

/** A plain click goes to the item on this page; any other opens the link as the browser does. */
function follow(event: MouseEvent, item: BoardItem): void {
  if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  emit('open', item)
}

/** Drawn by hand: a template would put spaces between the words and their links. */
function StatusText(): VNode {
  return h(
    'p',
    {
      class: 'mb-2 text-sm txt-primary',
      lang: words.value,
      'aria-live': 'polite',
      'data-testid': 'text-project-status',
    },
    parts.value.map((part) => {
      const item = part.item
      return item
        ? h(
            'a',
            {
              href: `?tab=${tabOf(item)}`,
              class: LINK,
              'data-testid': 'link-project-status-item',
              onClick: (event: MouseEvent) => follow(event, item),
            },
            part.text
          )
        : part.text
    })
  )
}
</script>
