<template>
  <p
    v-if="text"
    class="mb-4 flex items-start gap-2 text-sm txt-secondary"
    data-testid="text-project-board-files"
  >
    <component :is="icon" class="mt-0.5 h-4 w-4 flex-shrink-0" aria-hidden="true" />
    <span class="min-w-0">{{ text }}</span>
  </p>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ClockIcon, DocumentMagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import type { BoardFiles } from '@/services/api/projectBoardApi'

/**
 * The line of the Overview about files the board has not read yet: how many
 * are being read, or why some have to wait and that they go on by
 * themselves. A file that waits is the news; the others are only underway.
 */
const props = defineProps<{ files: BoardFiles | null }>()

const { t } = useI18n()

const waits = computed(() => (props.files?.waiting ?? 0) > 0 && props.files?.waitsFor != null)
const icon = computed(() => (waits.value ? ClockIcon : DocumentMagnifyingGlassIcon))

const text = computed(() => {
  const files = props.files
  if (!files) return ''
  if (waits.value) return t(`projects.overview.filesWait.${files.waitsFor}`, files.waiting)
  return files.reading > 0 ? t('projects.overview.filesReading', files.reading) : ''
})
</script>
