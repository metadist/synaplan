<template>
  <button
    v-if="available"
    type="button"
    :disabled="disabled"
    class="btn-secondary px-6 py-2.5 min-h-[44px] rounded-xl flex items-center gap-2 shrink-0 whitespace-nowrap disabled:opacity-50 disabled:cursor-not-allowed"
    data-testid="btn-new-document"
    :aria-expanded="open"
    aria-controls="new-document-row"
    @click="emit('update:open', !open)"
  >
    <DocumentPlusIcon class="w-5 h-5" />
    {{ $t('files.newDocument.action') }}
  </button>
</template>

<script setup lang="ts">
import { DocumentPlusIcon } from '@heroicons/vue/24/outline'
import { canEditInOffice } from '@/composables/useOfficeEditorFeature'

/**
 * Opens the row that makes an empty office file ({@link NewDocumentRow}).
 * Absent where the office editor is not set up: there would be nothing to
 * open the file with.
 */
defineProps<{
  open: boolean
  disabled?: boolean
}>()

const emit = defineEmits<{
  'update:open': [open: boolean]
}>()

const available = canEditInOffice('new.docx')
</script>
