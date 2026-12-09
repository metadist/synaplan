<script setup lang="ts">
import { MicrophoneIcon } from '@heroicons/vue/24/outline'
</script>

<template>
  <span class="live-mute-icon" aria-hidden="true">
    <MicrophoneIcon class="h-5 w-5" />
    <span class="live-mute-icon__line" />
  </span>
</template>

<style scoped>
/* The composer's microphone with a line through it: the mute switch of a
   live conversation. Heroicons has no such glyph, and the line keeps it the
   same microphone the dictation button shows. */
.live-mute-icon {
  position: relative;
  display: inline-flex;
}

.live-mute-icon__line {
  position: absolute;
  left: 50%;
  top: 50%;
  width: 1.5rem;
  height: 1.5px;
  border-radius: 1px;
  background: currentColor;
  transform: translate(-50%, -50%) rotate(45deg);
}
</style>
