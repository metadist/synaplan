<template>
  <div class="flex gap-0 md:gap-4 p-3 md:p-4 text-[16px] leading-6" data-testid="run-stopped-row">
    <div
      class="hidden md:flex w-10 h-10 rounded-full items-center justify-center flex-shrink-0 surface-card"
    >
      <ServiceIcon :service="provider ?? ''" :size="24" />
    </div>
    <div class="flex flex-col flex-1 min-w-0 max-w-[min(100%,60rem)] gap-2 md:justify-center">
      <RunSteps
        :message-id="messageId"
        :stored-message-id="storedMessageId"
        :chat-id="chatId"
        :streaming="false"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
import ServiceIcon from '@/components/icons/ServiceIcon.vue'
import RunSteps from './RunSteps.vue'

/**
 * A run its person stopped before it answered. Stop adds no words, so the
 * row is the line of its steps and no bubble.
 */
defineProps<{
  messageId: string
  storedMessageId?: number
  chatId: number | null
  provider?: string
}>()
</script>
