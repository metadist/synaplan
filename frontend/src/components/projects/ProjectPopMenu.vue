<template>
  <span v-if="$slots.trigger" ref="wrap" class="inline-flex max-w-full">
    <slot name="trigger" :open="open" :toggle="toggle" />
  </span>
  <Teleport to="#app">
    <div v-if="open" class="fixed inset-0 z-[150]" @click="close(false)">
      <div
        ref="panel"
        role="menu"
        :aria-label="label"
        class="dropdown-panel fixed flex max-h-[min(24rem,calc(100vh-16px))] w-max min-w-52 max-w-[calc(100vw-16px)] flex-col gap-0.5 overflow-y-auto scroll-thin"
        :style="style"
        :data-testid="testid"
        @click.stop
        @keydown="onKeydown"
      >
        <slot :close="close" />
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { nextTick, onUnmounted, ref, watch } from 'vue'
import { anchorMoved } from '@/utils/anchorMoved'
import { usableSpan } from '@/utils/usableSpan'

/**
 * A menu that opens under its trigger and stays on screen: it flips above
 * the trigger and shifts left when there is no room. It lines up with the
 * trigger's right edge, or with its left edge when `align` is `start`. Escape, a click
 * outside, a scroll that moves the trigger and resizing close it; the arrows
 * walk its entries.
 * Without a trigger slot, `openAt(button)` opens it under a button elsewhere.
 */
const props = defineProps<{ label: string; testid?: string; align?: 'start' | 'end' }>()

const emit = defineEmits<{ toggled: [open: boolean] }>()

const PAD = 8
const GAP = 4

const open = ref(false)
const wrap = ref<HTMLElement | null>(null)
let anchor: HTMLElement | null = null
let placedAt: DOMRect | null = null
const panel = ref<HTMLElement | null>(null)
const style = ref<Record<string, string>>({ visibility: 'hidden' })

function entries(): HTMLElement[] {
  return Array.from(panel.value?.querySelectorAll<HTMLElement>('[role^="menuitem"]') ?? []).filter(
    (el) => !el.hasAttribute('disabled')
  )
}

function place(): void {
  const box = anchor?.getBoundingClientRect()
  const el = panel.value
  if (!box || !el) return
  placedAt = box
  const width = el.offsetWidth
  const height = el.offsetHeight
  const wished = props.align === 'start' ? box.left : box.right - width
  const span = usableSpan()
  const left = Math.max(span.left + PAD, Math.min(wished, span.right - PAD - width))
  const below = box.bottom + GAP
  const fitsBelow = below + height <= window.innerHeight - PAD
  const top = fitsBelow ? below : Math.max(PAD, box.top - GAP - height)
  style.value = { left: `${left}px`, top: `${top}px` }
}

function toggle(): Promise<void> {
  return openAt(wrap.value?.querySelector<HTMLElement>('button') ?? wrap.value)
}

async function openAt(target: HTMLElement | null): Promise<void> {
  if (open.value) {
    close(true)
    return
  }
  anchor = target
  placedAt = null
  style.value = { visibility: 'hidden' }
  open.value = true
  await nextTick()
  place()
  // The menu is hidden until it is placed, and a hidden entry takes no focus.
  await nextTick()
  entries()[0]?.focus()
}

function close(refocus = true): void {
  if (!open.value) return
  open.value = false
  if (refocus) anchor?.focus()
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Tab') {
    close(false)
    return
  }
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return
  // An input inside the menu keeps its own arrow keys.
  if (event.target instanceof HTMLInputElement) return
  event.preventDefault()
  const list = entries()
  if (list.length === 0) return
  const at = list.indexOf(document.activeElement as HTMLElement)
  const step = event.key === 'ArrowDown' ? 1 : -1
  list[(at + step + list.length) % list.length].focus()
}

function onDocumentKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Escape') return
  event.stopPropagation()
  close(true)
}

function onScroll(): void {
  if (placedAt && anchorMoved(anchor, placedAt)) close(false)
}

function onResize(): void {
  close(false)
}

function listen(on: boolean): void {
  const method = on ? 'addEventListener' : 'removeEventListener'
  document[method]('keydown', onDocumentKeydown as EventListener, true)
  window[method]('scroll', onScroll, true)
  window[method]('resize', onResize)
}

watch(open, (now) => {
  listen(now)
  emit('toggled', now)
})
onUnmounted(() => listen(false))

defineExpose({ close, openAt })
</script>
