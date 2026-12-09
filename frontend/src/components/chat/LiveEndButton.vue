<script setup lang="ts">
import { PhoneXMarkIcon } from '@heroicons/vue/24/outline'

/**
 * Ends a live conversation. It fills the composer's action slot while
 * nothing is typed. With a draft the slot belongs to Send, and this button
 * sits next to the microphone as a quiet one, so a slip of the thumb sends
 * the message instead of hanging up.
 */
defineProps<{ quiet?: boolean }>()
</script>

<template>
  <button
    type="button"
    :class="[
      'h-[44px] min-w-[44px] flex items-center justify-center !rounded-xl flex-shrink-0',
      quiet ? 'live-end--quiet' : 'btn-danger',
    ]"
    :aria-label="$t('chatInput.liveVoice.end')"
    :title="$t('chatInput.liveVoice.end')"
    data-testid="btn-chat-live-voice"
  >
    <PhoneXMarkIcon class="w-5 h-5" />
  </button>
</template>

<style scoped>
/* The red of .btn-danger as ink: 4.8:1 on a light surface, and the lighter
   red on a dark one stays above the 3:1 an icon needs. */
.live-end--quiet {
  color: #dc2626;
  transition: background 0.15s;
}

.live-end--quiet:hover,
.live-end--quiet:focus-visible {
  background: rgb(220 38 38 / 0.12);
  outline: none;
}

:global(.dark .live-end--quiet) {
  color: #f87171;
}
</style>
