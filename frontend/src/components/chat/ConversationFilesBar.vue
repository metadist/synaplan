<template>
  <div
    v-if="files.length > 0"
    ref="root"
    class="relative shrink-0"
    data-testid="conversation-files-bar"
    @mouseenter="openPopover"
    @mouseleave="onMouseLeave"
    @keydown.escape="closePopover"
  >
    <!-- Same 44px control as the plus button beside it. The file list only
         opens on hover or click, so the composer row stays one button wide. -->
    <button
      type="button"
      class="surface-chip icon-ghost relative h-[44px] min-w-[44px] flex items-center justify-center gap-2 !rounded-xl touch-manipulation focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
      :class="{ 'px-3': !canAttach }"
      :aria-label="$t('chat.conversationFiles.count', files.length)"
      :title="$t('chat.conversationFiles.count', files.length)"
      :aria-expanded="open"
      aria-haspopup="dialog"
      data-testid="conversation-files-toggle"
      @click="toggle"
    >
      <Icon icon="mdi:paperclip" class="w-5 h-5" />
      <!-- Without a composer the button stands alone, so it says what it opens. -->
      <span v-if="!canAttach" class="text-sm font-medium">
        {{ $t('chat.conversationFiles.count', files.length) }}
      </span>
      <span
        v-else
        class="absolute -top-1 -right-1 min-w-[1rem] h-4 px-1 rounded-full bg-[var(--brand)] text-[color:var(--on-brand)] text-[10px] font-semibold inline-flex items-center justify-center"
      >
        {{ files.length }}
      </span>
    </button>

    <!-- Popover: the actual file list, opening upward so it is never clipped by
         the composer at the bottom of the viewport. The outer wrapper carries
         the vertical offset as padding (not margin) so the hover area bridges
         the gap between the trigger and the panel — a margin gap would drop the
         hover and the panel could never be reached without a click. -->
    <div
      v-show="open"
      class="absolute bottom-full left-0 pb-2 z-40"
      data-testid="conversation-files-popover"
    >
      <div
        class="w-[min(18rem,calc(100vw-5.5rem))] surface-card border border-light-border/30 dark:border-dark-border/20 rounded-xl shadow-lg p-3"
        role="dialog"
        :aria-label="$t('chat.conversationFiles.title')"
      >
        <p class="text-xs font-medium txt-primary mb-1">{{ $t('chat.conversationFiles.title') }}</p>
        <p v-if="canAttach" class="text-xs txt-secondary mb-2">
          {{ $t('chat.conversationFiles.hint') }}
        </p>
        <div class="flex flex-col gap-1.5 max-h-64 overflow-y-auto" role="list">
          <div
            v-for="file in files"
            :key="file.reference"
            class="flex items-center gap-1"
            role="listitem"
          >
            <button
              type="button"
              class="btn-secondary flex-1 min-w-0 px-3 py-1.5 rounded-xl text-xs font-medium inline-flex items-center gap-1.5 text-left disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="file.id === null"
              :title="file.name"
              data-testid="conversation-file-chip"
              @click="emit('preview', file)"
            >
              <Icon
                :icon="fileIcon(file.fileType || file.category)"
                class="w-3.5 h-3.5 flex-shrink-0"
              />
              <span class="truncate">{{ file.name }}</span>
            </button>
            <button
              v-if="canAttach && sentByReader(file)"
              type="button"
              class="btn-secondary px-2 py-1.5 text-xs font-medium"
              :disabled="file.id === null"
              :title="$t('chat.conversationFiles.attach', { name: file.name })"
              :aria-label="$t('chat.conversationFiles.attach', { name: file.name })"
              data-testid="conversation-file-reattach"
              @click="onAttach(file)"
            >
              {{ $t('chatMessage.fileReattach') }}
            </button>
            <button
              v-if="canDelete && file.id !== null && (owner || sentByReader(file))"
              type="button"
              class="p-1.5 rounded-xl hover:bg-black/5 dark:hover:bg-white/10 txt-secondary hover:txt-primary transition-colors shrink-0"
              :title="$t('chat.conversationFiles.delete', { name: file.name })"
              :aria-label="$t('chat.conversationFiles.delete', { name: file.name })"
              data-testid="conversation-file-remove"
              @click="onRemove(file)"
            >
              <XMarkIcon class="w-4 h-4" />
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'

import type { ConversationFileRow } from '@/composables/useConversationFiles'

const props = withDefaults(
  defineProps<{
    files: ConversationFileRow[]
    canAttach?: boolean
    canDelete?: boolean
    /** Who writes in somebody else's chat takes out only the files they sent. */
    owner?: boolean
    sentByReader?: (file: ConversationFileRow) => boolean
  }>(),
  { owner: true, sentByReader: () => true }
)

const emit = defineEmits<{
  attach: [file: ConversationFileRow]
  preview: [file: ConversationFileRow]
  remove: [file: ConversationFileRow]
}>()

const root = ref<HTMLElement | null>(null)
const open = ref(false)
// A click pins the popover open so it survives the pointer leaving; hover alone
// closes it again. Touch devices have no hover, so the click path is what makes
// the list reachable there.
const pinned = ref(false)

const canAttach = computed(() => props.canAttach !== false)
const canDelete = computed(() => props.canDelete === true)

const openPopover = () => {
  open.value = true
}

const closePopover = () => {
  open.value = false
  pinned.value = false
}

const onMouseLeave = () => {
  if (!pinned.value) {
    open.value = false
  }
}

const toggle = () => {
  pinned.value = !pinned.value
  open.value = pinned.value
}

const onAttach = (file: ConversationFileRow) => {
  if (!canAttach.value || file.id === null || !props.sentByReader(file)) {
    return
  }
  emit('attach', file)
  closePopover()
}

// Removing only takes the file out of this chat. The parent drops it from the
// list immediately; the file itself stays in the user's files.
const onRemove = (file: ConversationFileRow) => {
  if (!canDelete.value || file.id === null) {
    return
  }
  emit('remove', file)
}

const onDocumentClick = (event: MouseEvent) => {
  if (!open.value) {
    return
  }
  if (root.value && !root.value.contains(event.target as Node)) {
    closePopover()
  }
}

onMounted(() => {
  document.addEventListener('click', onDocumentClick)
})

onUnmounted(() => {
  document.removeEventListener('click', onDocumentClick)
})

const fileIcon = (fileType: string): string => {
  const ext = fileType.toLowerCase()
  if (['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'image'].includes(ext)) return 'mdi:image'
  if (['mp4', 'webm', 'mov', 'avi', 'video'].includes(ext)) return 'mdi:video'
  if (['mp3', 'wav', 'ogg', 'm4a', 'flac', 'opus', 'audio'].includes(ext)) return 'mdi:microphone'
  if (ext === 'pdf') return 'mdi:file-pdf-box'
  if (['doc', 'docx'].includes(ext)) return 'mdi:file-word-box'
  if (['xls', 'xlsx'].includes(ext)) return 'mdi:file-excel-box'
  if (['ppt', 'pptx'].includes(ext)) return 'mdi:file-powerpoint-box'
  return 'mdi:file-document-outline'
}
</script>
