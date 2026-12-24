import { inject, provide, shallowRef, watch, type InjectionKey, type ShallowRef } from 'vue'
import type { BoardItem } from '@/services/api/projectBoardApi'

type Spot = ShallowRef<BoardItem | null>

const SPOT: InjectionKey<Spot> = Symbol('board-spot')

/** The item a person asked to see; the lists of the page read it. */
export function provideBoardSpot(): Spot {
  const spot: Spot = shallowRef(null)
  provide(SPOT, spot)
  return spot
}

/**
 * A list that may hide an item, behind a filter, a "Show all" or a part of
 * its tab, brings the asked one on screen. A list that is only mounted for
 * it is told as well.
 */
export function useBoardSpot(reveal: (item: BoardItem) => void): void {
  const spot = inject(SPOT, null)
  if (!spot) return
  watch(spot, (item) => item && reveal(item), { immediate: true })
}
