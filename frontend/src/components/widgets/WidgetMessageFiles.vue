<template>
  <div class="mt-2 space-y-1.5">
    <!-- aria-disabled instead of disabled: a disabled button drops the keyboard focus. -->
    <button
      v-for="file in files"
      :key="file.id"
      type="button"
      data-testid="btn-session-file-download"
      :title="stripInvisibleCharacters(file.filename)"
      :aria-disabled="downloading.has(file.id)"
      :aria-busy="downloading.has(file.id)"
      :class="[
        'relative flex w-full items-center gap-2 px-2.5 py-1.5 pointer-coarse:min-h-11 rounded-lg transition-colors text-xs text-left aria-disabled:cursor-wait! focus:outline-none focus-visible:ring-2',
        outgoing
          ? 'bg-white/15 hover:bg-white/20 text-white focus-visible:ring-white'
          : 'bg-[var(--brand-alpha-light)] hover:bg-[var(--brand)]/20 txt-primary focus-visible:ring-[var(--brand)]',
      ]"
      @click="download(file)"
    >
      <Icon
        :icon="getWidgetFileIcon(file.mimeType)"
        class="w-4 h-4 flex-shrink-0"
        aria-hidden="true"
      />
      <span class="sr-only">{{ t('widget.downloadFile') }}:</span>
      <span class="min-w-0 flex-1 truncate">{{ stripInvisibleCharacters(file.filename) }}</span>
      <span class="flex-shrink-0">{{ formatFileSize(file.size) }}</span>
      <Icon
        :icon="downloading.has(file.id) ? 'heroicons:arrow-path' : 'heroicons:arrow-down-tray'"
        :class="['w-3.5 h-3.5 flex-shrink-0', downloading.has(file.id) && 'animate-spin']"
        aria-hidden="true"
      />
    </button>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import type { SessionMessageFile } from '@/services/api/widgetSessionsApi'
import { downloadFile } from '@/services/filesService'
import { formatFileSize } from '@/utils/messageFileDisplay'
import { stripInvisibleCharacters } from '@/utils/safeFilename'
import { getWidgetFileIcon } from '@/utils/widgetFileIcon'

defineProps<{ files: SessionMessageFile[]; outgoing: boolean }>()

/** Answers for a file that was deleted: trying again does not bring it back. */
const GONE_STATUSES = [404, 410]

const { t } = useI18n()
const { error: showError } = useNotification()

/** Files on their way: a second click must not fetch the same file again. */
const downloading = ref(new Set<number>())

const download = async (file: SessionMessageFile) => {
  if (downloading.value.has(file.id)) return
  downloading.value.add(file.id)
  try {
    await downloadFile(file.id, stripInvisibleCharacters(file.filename))
  } catch (error) {
    const gone = error instanceof ApiError && GONE_STATUSES.includes(error.status)
    showError(t(gone ? 'iam.fileUnavailable' : 'files.downloadFailed'))
  } finally {
    downloading.value.delete(file.id)
  }
}
</script>
