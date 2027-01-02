<template>
  <div class="flex gap-0.5 shrink-0">
    <button
      v-for="action in actions"
      :key="action.id"
      type="button"
      :class="action.id === 'delete' ? DELETE_BUTTON_CLASS : ACTION_BUTTON_CLASS"
      :title="action.title"
      :aria-label="action.title"
      :data-testid="action.testid"
      :disabled="action.disabled"
      :aria-haspopup="action.id === 'move' ? 'menu' : undefined"
      @click="action.onSelect"
    >
      <component :is="ACTION_ICONS[action.id]" class="w-4 h-4" />
    </button>
  </div>
</template>

<script setup lang="ts">
import { h } from 'vue'
import { Icon } from '@iconify/vue'
import {
  ArrowDownTrayIcon,
  ChatBubbleLeftRightIcon,
  EyeIcon,
  FolderArrowDownIcon,
  PencilSquareIcon,
  ShareIcon,
  TrashIcon,
} from '@heroicons/vue/24/outline'

/**
 * One file-row action. Glyph, order position, density and delete styling are
 * fixed by the house icon map (docs/FRONTEND_CONVENTIONS.md § Iconography) —
 * callers pass titles, test IDs and handlers only, so the same action can
 * never ship two icons (U9/U12).
 */
export interface FileRowAction {
  id: 'openInChat' | 'preview' | 'edit' | 'download' | 'sendToNotion' | 'share' | 'move' | 'delete'
  title: string
  testid?: string
  disabled?: boolean
  /** The click reaches the handler, so an action that opens a menu knows its button. */
  onSelect: (event: MouseEvent) => void
}

defineProps<{
  actions: FileRowAction[]
}>()

const ACTION_ICONS = {
  openInChat: ChatBubbleLeftRightIcon,
  preview: EyeIcon,
  edit: PencilSquareIcon,
  download: ArrowDownTrayIcon,
  sendToNotion: (props: Record<string, unknown>) =>
    h(Icon, { ...props, icon: 'simple-icons:notion' }),
  share: ShareIcon,
  move: FolderArrowDownIcon,
  delete: TrashIcon,
} as const

const ACTION_BUTTON_CLASS =
  'p-1.5 rounded-xl hover:bg-black/5 dark:hover:bg-white/5 txt-secondary enabled:hover:txt-primary transition-colors disabled:opacity-50 disabled:cursor-not-allowed'
const DELETE_BUTTON_CLASS =
  'p-1.5 rounded-xl hover:bg-red-500/10 text-red-400/70 hover:text-red-500 transition-colors disabled:opacity-50 disabled:cursor-not-allowed'
</script>
