import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { flushPromises } from '@vue/test-utils'
import { useProjectBoardOpened } from '@/composables/useProjectBoardOpened'
import { projectBoardApi } from '@/services/api/projectBoardApi'

describe('counting that a board came on screen', () => {
  const opened = vi.spyOn(projectBoardApi, 'opened')
  let scope = effectScope()
  let visible: DocumentVisibilityState = 'visible'

  function open(shown = true) {
    const project = ref('p1')
    const onScreen = ref(shown)
    scope.run(() => useProjectBoardOpened(project, onScreen))
    return { project, onScreen }
  }

  beforeEach(() => {
    vi.useFakeTimers({ now: new Date(2026, 11, 22, 23, 58, 0) })
    vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visible)
    visible = 'visible'
    opened.mockReset().mockResolvedValue(undefined)
    scope = effectScope()
  })

  afterEach(() => {
    scope.stop()
    vi.useRealTimers()
  })

  it('counts a visit once, however often the tab changes', async () => {
    const { onScreen } = open()
    onScreen.value = false
    await nextTick()
    onScreen.value = true
    await nextTick()

    expect(opened).toHaveBeenCalledExactlyOnceWith('p1')
  })

  it('waits until the board is on screen', async () => {
    const { onScreen } = open(false)
    expect(opened).not.toHaveBeenCalled()

    onScreen.value = true
    await nextTick()
    expect(opened).toHaveBeenCalledTimes(1)
  })

  it('counts each project that is opened', async () => {
    const { project } = open()
    project.value = 'p2'
    await nextTick()

    expect(opened.mock.calls).toEqual([['p1'], ['p2']])
  })

  it('counts a page that stays open again on the next day', async () => {
    open()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(opened).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(120_000)
    expect(opened).toHaveBeenCalledTimes(2)
  })

  it('does not count a page in the background until it is seen', async () => {
    visible = 'hidden'
    open()
    await vi.advanceTimersByTimeAsync(180_000)
    expect(opened).not.toHaveBeenCalled()

    visible = 'visible'
    document.dispatchEvent(new Event('visibilitychange'))
    await nextTick()
    expect(opened).toHaveBeenCalledTimes(1)
  })

  it('lets a failed count go', async () => {
    opened.mockRejectedValue(new Error('down'))
    open()
    await flushPromises()

    expect(opened).toHaveBeenCalledTimes(1)
  })
})
