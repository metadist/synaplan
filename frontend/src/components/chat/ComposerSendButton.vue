<script setup lang="ts">
import { ArrowUpIcon } from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * The composer's send slot: Send, or Stop while an answer is underway. Once
 * Stop was pressed and the answer has not ended yet, the slot says so and
 * takes no second click: the step that is underway still finishes.
 */
const props = defineProps<{
  /** An answer is underway: the slot stops it instead of sending. */
  stop: boolean
  /** Stop was pressed and the answer has not ended yet. */
  stopping?: boolean
  disabled?: boolean
}>()

const { t } = useI18n()

const label = computed(() => {
  if (!props.stop) return t('chatInput.send')
  return props.stopping ? t('chat.run.stopping') : t('research.stop')
})
</script>

<template>
  <button
    type="button"
    :disabled="disabled || (stop && stopping)"
    :aria-busy="stop && stopping ? 'true' : undefined"
    class="h-[44px] min-w-[44px] flex items-center justify-center btn-primary !rounded-xl flex-shrink-0 transition-all"
    :aria-label="label"
    :title="stop && stopping ? label : undefined"
    data-testid="btn-chat-send"
    :data-stopping="stop && stopping ? 'true' : undefined"
  >
    <Icon
      v-if="stop && stopping"
      icon="mdi:loading"
      class="w-5 h-5 animate-spin"
      aria-hidden="true"
    />
    <div v-else-if="stop" class="w-4 h-4 bg-current rounded-sm"></div>
    <ArrowUpIcon v-else class="w-5 h-5" />
  </button>
</template>
