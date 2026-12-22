import { nextTick, onScopeDispose, ref, type Ref } from 'vue'

const SECOND = 1000
const MINUTE = 60 * SECOND
/** Past the full minute, so the clock has turned when it is read. */
const MARGIN = 20
const ROWS = '[data-testid^="item-project-board-"]'

const now = ref(new Date())
let readers = 0
let timer: ReturnType<typeof setTimeout> | null = null

/** The control of a board row that has the keyboard, as a selector to find it again. */
function held(): string | null {
  const at = document.activeElement
  const row = at?.closest<HTMLElement>(ROWS)?.dataset.testid
  const control = at?.getAttribute('data-testid')
  return row && control ? `[data-testid="${row}"] [data-testid="${control}"]` : null
}

async function read(): Promise<void> {
  const control = held()
  now.value = new Date()
  if (!control) return
  await nextTick()
  // A row that moved to another group was drawn anew and dropped the focus.
  const at = document.activeElement
  if (!at || at === document.body) document.querySelector<HTMLElement>(control)?.focus()
}

function wait(): void {
  if (timer) clearTimeout(timer)
  timer = setTimeout(
    () => {
      void read()
      wait()
    },
    MINUTE - (Date.now() % MINUTE) + MARGIN
  )
}

/** A page in the background runs no timer on time: read again once it is seen. */
function seen(): void {
  if (document.visibilityState !== 'visible') return
  void read()
  wait()
}

/** Reads the clock now, for a list that has just changed. */
export function readBoardNow(): void {
  now.value = new Date()
}

/**
 * The moment a project board is read at, the same for every part of the
 * page. It moves on with each minute and when the page is seen again, so a
 * page left open over midnight shows the new day: what is overdue, which
 * dates are over, and the next occurrence of a repeating date.
 */
export function useBoardNow(): Ref<Date> {
  // Not on every row of a list that is drawn at once: one read a second is enough.
  const behind = Date.now() - now.value.getTime()
  if (behind < 0 || behind >= SECOND) readBoardNow()
  if (readers++ === 0) {
    document.addEventListener('visibilitychange', seen)
    window.addEventListener('focus', seen)
    wait()
  }
  onScopeDispose(() => {
    if (--readers > 0) return
    document.removeEventListener('visibilitychange', seen)
    window.removeEventListener('focus', seen)
    if (timer) clearTimeout(timer)
    timer = null
  })
  return now
}
