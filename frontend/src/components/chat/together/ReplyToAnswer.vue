<template>
  <button
    v-if="visible"
    type="button"
    class="-my-1 inline-flex w-fit items-center gap-1.5 rounded px-1 py-1 text-sm font-medium txt-secondary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] print:hidden"
    data-testid="btn-reply-to-answer"
    @click="emit('reply', message)"
  >
    <ArrowUturnLeftIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
    {{ $t('chat.together.reply') }}
  </button>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { ArrowUturnLeftIcon } from '@heroicons/vue/24/outline'
import type { Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'

/**
 * "Reply" under an answer, in a chat other people may write in: the next
 * message is about this answer, so the AI answers it without being named.
 */
const props = defineProps<{
  message: Message
  /** The reader may write in this chat now. */
  canWrite: boolean
}>()
const emit = defineEmits<{ reply: [message: Message] }>()

const shared = useSharedChatStore()
const visible = computed(
  () =>
    props.canWrite &&
    shared.others.length > 0 &&
    props.message.role === 'assistant' &&
    !props.message.isStreaming &&
    Boolean(props.message.backendMessageId)
)
</script>
