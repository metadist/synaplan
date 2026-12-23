<template>
  <div
    role="separator"
    tabindex="0"
    aria-orientation="vertical"
    :aria-label="$t('projects.panes.divider')"
    :aria-valuenow="percent"
    :aria-valuemin="min"
    :aria-valuemax="CHAT_WIDTH_MAX"
    class="project-pane-divider group relative z-10 w-2 flex-shrink-0 cursor-col-resize touch-none select-none focus:outline-none"
    :class="{ 'project-pane-divider--active': dragging }"
    data-testid="divider-project-panes"
    @pointerdown="onPointerDown"
    @pointermove="onPointerMove"
    @pointerup="onPointerEnd"
    @pointercancel="onPointerEnd"
    @keydown="onKeydown"
  >
    <span
      class="pointer-events-none absolute inset-y-0 left-1/2 w-px -translate-x-1/2 bg-light-border/40 transition-[width,background-color] group-hover:w-0.5 group-hover:bg-[var(--brand)] group-focus-visible:w-0.5 group-focus-visible:bg-[var(--brand)] dark:bg-dark-border/30"
      :class="{ '!w-0.5 !bg-[var(--brand)]': dragging }"
      aria-hidden="true"
    />
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { CHAT_WIDTH_MAX } from '@/composables/useProjectLayout'

/**
 * The line between the chat and the tabs of a project page. Dragging it, or
 * the arrow keys while it has the focus, moves it; Home and End go to the
 * narrowest and the widest chat.
 */
defineProps<{ percent: number; min: number }>()
const emit = defineEmits<{
  /** The pointer is at this x of the window. */
  move: [clientX: number]
  step: [direction: -1 | 1]
  edge: [edge: 'min' | 'max']
}>()

const dragging = ref(false)

function onPointerDown(event: PointerEvent): void {
  if (event.button !== 0) return
  dragging.value = true
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
  event.preventDefault()
}

function onPointerMove(event: PointerEvent): void {
  if (dragging.value) emit('move', event.clientX)
}

function onPointerEnd(event: PointerEvent): void {
  if (!dragging.value) return
  dragging.value = false
  ;(event.currentTarget as HTMLElement).releasePointerCapture?.(event.pointerId)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'ArrowLeft') emit('step', -1)
  else if (event.key === 'ArrowRight') emit('step', 1)
  else if (event.key === 'Home') emit('edge', 'min')
  else if (event.key === 'End') emit('edge', 'max')
  else return
  event.preventDefault()
}
</script>
