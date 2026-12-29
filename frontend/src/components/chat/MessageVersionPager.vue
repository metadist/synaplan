<template>
  <!-- Takes the free room of the footer row and stands in the middle of it. -->
  <div
    class="flex grow items-center justify-center gap-1 print:hidden"
    data-testid="message-versions"
  >
    <button
      type="button"
      class="icon-ghost inline-flex h-7 w-7 items-center justify-center rounded-lg"
      :aria-label="t('chatMessage.versionPrevious')"
      data-testid="btn-version-previous"
      @click="emit('step', -1)"
    >
      <ChevronLeftIcon class="h-4 w-4" />
    </button>
    <span class="text-xs txt-secondary tabular-nums whitespace-nowrap">
      {{ t('chatMessage.versionPosition', { current, total }) }}
    </span>
    <button
      type="button"
      class="icon-ghost inline-flex h-7 w-7 items-center justify-center rounded-lg"
      :aria-label="t('chatMessage.versionNext')"
      data-testid="btn-version-next"
      @click="emit('step', 1)"
    >
      <ChevronRightIcon class="h-4 w-4" />
    </button>
  </div>
</template>

<script setup lang="ts">
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'

/** "2 of 3" with a step back and forward, in the footer of a message. */
defineProps<{ current: number; total: number }>()

const emit = defineEmits<{ step: [delta: number] }>()

const { t } = useI18n()
</script>
