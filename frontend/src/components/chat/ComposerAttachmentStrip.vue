<template>
  <!-- The padding is the room for the focus ring, which the scroll box would cut off. -->
  <div
    ref="strip"
    class="-mx-0.5 mb-3 flex max-h-56 flex-wrap items-start gap-2 overflow-y-auto p-0.5 scroll-p-0.5"
    @keydown.enter="ignoreHeldKey"
  >
    <QuoteChip v-if="quote" :quote="quote" @remove="keepingFocus(() => emit('clearQuote'))" />

    <PastedTextCard
      v-for="block in pastedBlocks"
      :key="block.id"
      :content="block.content"
      @open="emit('openPasted', block.id)"
      @remove="keepingFocus(() => emit('removePasted', block.id))"
    />

    <template v-for="(file, index) in files" :key="attachmentKey(file, index)">
      <ComposerMediaCard
        v-if="composerMediaKind(file)"
        :name="file.filename || file.name || ''"
        :kind="composerMediaKind(file) === 'video' ? 'video' : 'image'"
        :src="attachmentPreviewSrc(file)"
        :processing="file.processing"
        @remove="keepingFocus(() => emit('removeFile', index))"
      />
      <div
        v-else
        class="flex items-center gap-2 px-3 py-2 surface-chip rounded-lg"
        data-testid="chip-chat-file"
      >
        <Icon :icon="fileChipIcon(file.file_type || file.name || '')" class="w-4 h-4" />
        <span class="text-sm txt-secondary">{{ file.filename || file.name }}</span>
        <span v-if="file.processing" class="text-xs txt-muted">(processing...)</span>
        <button
          type="button"
          class="icon-ghost p-0 min-w-0 w-auto h-auto"
          :aria-label="t('files.removeFile')"
          :disabled="file.processing"
          data-testid="btn-remove-chat-file"
          @click="keepingFocus(() => emit('removeFile', index))"
        >
          <XMarkIcon class="w-4 h-4" />
        </button>
      </div>
    </template>
  </div>
</template>

<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import QuoteChip from '@/components/QuoteChip.vue'
import PastedTextCard from '@/components/chat/PastedTextCard.vue'
import ComposerMediaCard from '@/components/chat/ComposerMediaCard.vue'
import type { QuotedReference } from '@/composables/useMessageQuoting'
import type { PastedTextBlock } from '@/utils/pastedContent'
import {
  attachmentKey,
  attachmentPreviewSrc,
  composerMediaKind,
  type UploadedFile,
} from '@/components/chat/composerAttachment'

defineProps<{
  files: UploadedFile[]
  quote: QuotedReference | null
  pastedBlocks: PastedTextBlock[]
}>()

const emit = defineEmits<{
  removeFile: [index: number]
  clearQuote: []
  openPasted: [id: string]
  removePasted: [id: string]
  /** The card that goes had the focus, and no other can take it: the text field does. */
  focusField: []
}>()

const { t } = useI18n()

const REMOVE_BUTTONS = ['btn-quote-remove', 'btn-pasted-text-remove', 'btn-remove-chat-file']
  .map((id) => `[data-testid="${id}"]:not(:disabled)`)
  .join(', ')

const strip = ref<HTMLElement | null>(null)

const removeButtons = () => [
  ...(strip.value?.querySelectorAll<HTMLButtonElement>(REMOVE_BUTTONS) ?? []),
]

/** A held Enter would press the next button the moment it gets the focus. */
function ignoreHeldKey(event: KeyboardEvent): void {
  if (event.repeat) event.preventDefault()
}

/**
 * A card that is removed by a key takes the focus with it. The focus goes to the
 * remove button of the card after it, else of the one before, else to the text
 * field. After a click or a tap it stays where it is: the text field would open
 * the on-screen keyboard of a phone.
 */
async function keepingFocus(remove: () => void): Promise<void> {
  const buttons = removeButtons()
  const at = buttons.findIndex((button) => button.matches(':focus-visible'))
  // Before the card goes: with the last one this strip is gone and cannot ask.
  if (at >= 0 && buttons.length === 1) emit('focusField')
  remove()
  if (at < 0) return
  await nextTick()
  const left = removeButtons()
  left[Math.min(at, left.length - 1)]?.focus()
}

function fileChipIcon(fileType: string): string {
  const ext = fileType.toLowerCase()
  if (['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'].includes(ext)) return 'mdi:image'
  if (['mp4', 'webm', 'mov', 'avi'].includes(ext)) return 'mdi:video'
  if (['mp3', 'wav', 'ogg', 'm4a', 'flac', 'opus'].includes(ext)) return 'mdi:microphone'
  if (['pdf'].includes(ext)) return 'mdi:file-pdf'
  if (['doc', 'docx'].includes(ext)) return 'mdi:file-word'
  if (['xls', 'xlsx'].includes(ext)) return 'mdi:file-excel'
  if (['ppt', 'pptx'].includes(ext)) return 'mdi:file-powerpoint'
  if (['txt', 'ocnote'].includes(ext)) return 'mdi:file-document'
  return 'mdi:file'
}
</script>
