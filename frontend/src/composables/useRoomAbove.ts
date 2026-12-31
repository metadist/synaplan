import { nextTick, onBeforeUnmount, ref, watch, type Ref } from 'vue'

/** Between the list and the box it opens above, and between the list and the top edge. */
const GAP = 8
/** The fixed buttons at the top of the phone layout. The list stays below them where it can. */
const TOP_BUTTONS = 56
/** With less than this, the list takes the row of the top buttons as well. */
const ENOUGH = 200

function topInset(): number {
  // The inset is an env() expression: only a real property resolves it to pixels.
  const probe = document.createElement('div')
  probe.style.cssText = 'position:fixed;visibility:hidden;height:var(--app-top-inset,0px)'
  document.body.appendChild(probe)
  const height = probe.getBoundingClientRect().height
  probe.remove()
  return height
}

/** The upper edge of what can be seen around the box: every ancestor that clips cuts it down. */
function visibleTop(box: HTMLElement): number {
  let top = topInset()
  for (let node = box.parentElement; node; node = node.parentElement) {
    const overflow = getComputedStyle(node).overflowY
    if (overflow === 'visible' || overflow === '') continue
    top = Math.max(top, node.getBoundingClientRect().top)
  }
  return top
}

/** The height a list may take between `top` and the box that starts at `boxTop`. */
export function roomBetween(top: number, boxTop: number): number {
  const all = boxTop - top - GAP * 2
  const belowButtons = all - TOP_BUTTONS
  return Math.max(0, Math.floor(belowButtons >= ENOUGH ? belowButtons : all))
}

/**
 * For a list that opens directly above the message field (`absolute
 * bottom-full` in the composer card): how tall it may become without leaving
 * the screen. The composer rises with the keyboard and grows with its text, so
 * the room is measured again whenever the card or anything around it changes
 * its size.
 *
 * `fixed` does not work in there: the card's `backdrop-filter` makes it the
 * containing block, so an offset for the keyboard counts from the card, which
 * is above the keyboard already.
 *
 * A press outside the card closes the list.
 */
export function useRoomAbove(
  list: Ref<HTMLElement | null>,
  visible: () => boolean,
  close: () => void
): Ref<number | null> {
  const room = ref<number | null>(null)
  let observer: ResizeObserver | null = null
  let card: HTMLElement | null = null

  function measure(): void {
    if (card) room.value = roomBetween(visibleTop(card), card.getBoundingClientRect().top)
  }

  function onPress(event: PointerEvent): void {
    if (card && event.target instanceof Node && !card.contains(event.target)) close()
  }

  function stop(): void {
    observer?.disconnect()
    observer = null
    card = null
    window.removeEventListener('resize', measure)
    document.removeEventListener('pointerdown', onPress, true)
  }

  watch(
    visible,
    async (open) => {
      stop()
      if (!open) return
      await nextTick()
      card = list.value?.parentElement ?? null
      if (!card || !visible()) return
      measure()
      window.addEventListener('resize', measure)
      document.addEventListener('pointerdown', onPress, true)
      if (typeof ResizeObserver === 'undefined') return
      observer = new ResizeObserver(measure)
      for (let node: HTMLElement | null = card; node; node = node.parentElement) {
        observer.observe(node)
      }
    },
    { immediate: true }
  )

  onBeforeUnmount(stop)

  return room
}
