<template>
  <!--
    Backgrounded memory extraction status pill. Lives outside the message
    bubble (positioned in the chat area, bottom-right) so it can never push
    content around or make the assistant bubble flicker.
  -->
  <Transition name="memory-toast">
    <div
      v-if="visible"
      class="memory-toast-pill"
      role="status"
      aria-live="polite"
      data-testid="memory-toast"
    >
      <svg
        class="w-4 h-4 txt-brand flex-shrink-0"
        fill="none"
        viewBox="0 0 24 24"
        stroke="currentColor"
        stroke-width="2"
      >
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"
        />
      </svg>
      <span class="text-sm font-medium">{{ message }}</span>
    </div>
  </Transition>
</template>

<script setup lang="ts">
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
