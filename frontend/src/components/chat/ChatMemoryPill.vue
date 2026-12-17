<template>
  <!-- The live region stays mounted so screen readers announce the pill when
     it appears; a region inserted together with its text is often missed. -->
  <div role="status" aria-live="polite" aria-atomic="true">
    <Transition name="memory-toast">
      <div v-if="visible" class="memory-toast-pill" data-testid="memory-toast">
        <LightBulbIcon class="w-4 h-4 txt-brand flex-shrink-0" aria-hidden="true" />
        <span class="text-sm font-medium">{{ message }}</span>
      </div>
    </Transition>
  </div>
</template>

<script setup lang="ts">
import { LightBulbIcon } from '@heroicons/vue/24/outline'

// Status pill of the backgrounded memory extraction. It sits in the chat area
// (bottom-right, absolutely positioned) instead of inside the message bubble,
// so it never pushes content around or makes the answer flicker.

defineProps<{
  visible: boolean
  message: string
}>()
</script>

<style scoped>
/*
 * Positioned against the chat area so it doesn't shift the layout. Sits just
 * above the chat input on desktop and stays out of the way on mobile.
 *
 * The brand border and brand-tinted glow keep the pill visible in both light
 * and dark mode.
 */
.memory-toast-pill {
  position: absolute;
  bottom: 5.5rem;
  right: 1rem;
  z-index: 30;
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem 0.875rem;
  border-radius: 9999px;
  background-color: var(--bg-card);
  border: 2px solid var(--brand);
  box-shadow:
    0 6px 20px rgba(0, 0, 0, 0.18),
    0 0 0 4px var(--brand-alpha-light);
  color: var(--text-primary);
  pointer-events: none;
  white-space: nowrap;
  max-width: calc(100vw - 2rem);
}

.memory-toast-enter-active,
.memory-toast-leave-active {
  transition:
    opacity 200ms ease-out,
    transform 200ms ease-out;
}

.memory-toast-enter-from,
.memory-toast-leave-to {
  opacity: 0;
  transform: translateY(8px);
}
</style>
