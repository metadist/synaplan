<template>
  <StatusText />
</template>

<script setup lang="ts">
import { computed, h, type VNode } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBoardNow } from '@/composables/useBoardNow'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { statusParts } from '@/utils/projectStatusText'

/**
 * The written status on top of a project's Overview. The text comes from
 * a model: it is shown as plain text, never as markup. Its time words are
 * counted when it is read, and words that name an open task or date lead
 * to it.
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

const parts = computed(() => statusParts(props.text, props.items, now.value, locale.value, t))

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
