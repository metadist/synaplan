import { nextTick, onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { chooseControlBarFit, type ControlBarFit } from '@/utils/fitControlBar'

/** The model button in the row, as far as the fit needs it. */
export interface ControlBarModelButton {
  $el?: Element
  /** Its icons are cut off, or its name is down to a few letters. */
  isCut?: () => boolean
}

/**
 * Keeps the composer's control row on one line and its model button whole.
 *
 * The right-hand group shrinks before the row overflows, so the row alone says
 * too late that it is full: the model button is asked as well.
 */
export function useControlBarFit(
  bar: Ref<HTMLElement | null>,
  modelButton: Ref<ControlBarModelButton | null>,
  enabled: () => boolean
) {
  const hideToolsSummary = ref(false)
  const collapseModelName = ref(false)
  let fitting = false

  const apply = (state: ControlBarFit): void => {
    hideToolsSummary.value = state.hideToolsSummary
    collapseModelName.value = state.collapseModelName
  }

  const fits = async (state: ControlBarFit): Promise<boolean> => {
    apply(state)
    await nextTick()
    const row = bar.value
    if (!row) return true
    return row.scrollWidth - row.clientWidth <= 1 && !modelButton.value?.isCut?.()
  }

  const fitControlBar = async (): Promise<void> => {
    if (!bar.value || fitting || !enabled()) return
    fitting = true
    try {
      apply(await chooseControlBarFit(fits))
    } finally {
      fitting = false
    }
  }

  // What stands beside the model button takes its room from the same group: a
  // files button or a project name that arrives, changes or leaves does not
  // change the width of the row.
  const watched = new Set<Element>()
  const observer =
    typeof ResizeObserver === 'undefined'
      ? null
      : new ResizeObserver(() => {
          watchSizes()
          void fitControlBar()
        })
  const watchSizes = (): void => {
    const group = modelButton.value?.$el?.parentElement
    for (const element of [bar.value, group, ...(group?.children ?? [])]) {
      if (!element || watched.has(element)) continue
      watched.add(element)
      observer?.observe(element)
    }
  }
  watch(
    [bar, () => modelButton.value?.$el],
    () => {
      observer?.disconnect()
      watched.clear()
      watchSizes()
      void fitControlBar()
    },
    { flush: 'post', immediate: true }
  )
  onBeforeUnmount(() => observer?.disconnect())

  return { hideToolsSummary, collapseModelName, fitControlBar }
}
