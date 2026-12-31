<template>
  <div class="mt-2 space-y-1.5">
    <button
      v-for="file in files"
      :key="file.id"
      type="button"
      data-testid="btn-session-file-download"
      :disabled="downloading.has(file.id)"
      :aria-busy="downloading.has(file.id)"
      :class="[
        'flex w-full items-center gap-2 px-2.5 py-1.5 rounded-lg transition-colors text-xs disabled:cursor-wait',
        outgoing
          ? 'bg-white/20 hover:bg-white/30 text-white'
          : 'bg-[var(--brand-alpha-light)] hover:bg-[var(--brand)]/20 txt-primary',
      ]"
      @click="download(file)"
    >
      <Icon :icon="getFileIcon(file.mimeType)" class="w-4 h-4 flex-shrink-0" />
      <span class="truncate max-w-[150px]" :title="file.filename">{{ file.filename }}</span>
      <span class="opacity-70 flex-shrink-0">{{ formatFileSize(file.size) }}</span>
      <Icon
        :icon="downloading.has(file.id) ? 'heroicons:arrow-path' : 'heroicons:arrow-down-tray'"
        :class="['w-3.5 h-3.5 flex-shrink-0', downloading.has(file.id) && 'animate-spin']"
      />
    </button>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useNotification } from '@/composables/useNotification'
import type { SessionMessageFile } from '@/services/api/widgetSessionsApi'
import { downloadFile } from '@/services/filesService'
import { formatFileSize, getFileIcon } from '@/utils/widgetFileLabel'

defineProps<{ files: SessionMessageFile[]; outgoing: boolean }>()

const { t } = useI18n()
const { error } = useNotification()

/** Files on their way: a second click must not fetch the same file again. */
const downloading = ref(new Set<number>())

const download = async (file: SessionMessageFile) => {
  if (downloading.value.has(file.id)) return
  downloading.value.add(file.id)
  try {
    await downloadFile(file.id, file.filename)
  } catch {
    error(t('files.downloadFailed'))
  } finally {
    downloading.value.delete(file.id)
  }
}
</script>
