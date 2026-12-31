<template>
  <p
    v-if="files.uploading.value"
    class="flex items-center gap-2 text-sm txt-secondary"
    role="status"
    data-testid="text-project-files-uploading"
  >
    <Icon icon="mdi:loading" class="h-4 w-4 animate-spin" aria-hidden="true" />
    {{ $t('projects.files.uploading', files.uploading.value) }}
  </p>

  <div
    v-if="files.dropWithoutFile.value"
    class="flex items-start gap-3 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2.5"
    role="alert"
    data-testid="text-project-files-no-file"
  >
    <EnvelopeIcon class="mt-0.5 h-5 w-5 flex-shrink-0 txt-secondary" aria-hidden="true" />
    <p class="min-w-0 flex-1 text-sm txt-primary">{{ $t('projects.files.dropWithoutFile') }}</p>
    <button
      type="button"
      class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
      :aria-label="$t('common.close')"
      data-testid="btn-project-files-no-file-close"
      @click="files.dismissDropNotice()"
    >
      <XMarkIcon class="h-5 w-5" aria-hidden="true" />
    </button>
  </div>

  <div
    v-if="unread > 1"
    class="flex flex-wrap items-center justify-between gap-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2"
    data-testid="text-project-files-unread"
  >
    <p class="text-sm txt-secondary">
      {{ $t('projects.files.unreadMany', unread) }}
    </p>
    <button
      type="button"
      class="btn-secondary min-h-9 px-3 py-1.5 text-xs font-medium"
      :disabled="reading"
      data-testid="btn-project-files-read-all"
      @click="readAll"
    >
      {{ $t('projects.files.readAll') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { Icon } from '@iconify/vue'
import { EnvelopeIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import type { ProjectFiles } from '@/composables/useProjectFiles'

/**
 * What the Files tab says above its list: an upload on its way, the sentence
 * for a drop that brought no file, and files that still wait to be read.
 */
const props = defineProps<{
  files: ProjectFiles
  /** How many files wait to be read that the person may have read. */
  unread: number
}>()

const reading = ref(false)

async function readAll(): Promise<void> {
  reading.value = true
  try {
    await props.files.readAll()
  } finally {
    reading.value = false
  }
}
</script>
