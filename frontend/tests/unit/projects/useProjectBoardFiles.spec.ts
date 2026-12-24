import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import ProjectBoardFilesLine from '@/components/projects/ProjectBoardFilesLine.vue'
import { useProjectBoardFiles } from '@/composables/useProjectBoardFiles'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { projectBoardApi, type BoardFiles, type BoardItem } from '@/services/api/projectBoardApi'
import { englishI18n } from './fixtures'

function left(reading: number, waiting = 0, waitsFor: BoardFiles['waitsFor'] = null): BoardFiles {
  return { success: true, reading, waiting, waitsFor }
}

describe('the files the board has yet to read', () => {
  const readFiles = vi.spyOn(projectBoardApi, 'readFiles')
  let scope = effectScope()
  let visible = 'visible'

  function open(project = ref('p1')) {
    const files = ref<ProjectSourceItem[]>([])
    const items = ref<BoardItem[]>([])
    const state = scope.run(() => useProjectBoardFiles(project, { files }, { items }))
    if (!state) throw new Error('no scope')
    return { state, files, items, project }
  }

  beforeEach(() => {
    vi.useFakeTimers()
    visible = 'visible'
    vi.spyOn(document, 'visibilityState', 'get').mockImplementation(
      () => visible as DocumentVisibilityState
    )
    readFiles.mockReset().mockResolvedValue(left(0))
    scope = effectScope()
  })

  afterEach(() => {
    scope.stop()
    vi.useRealTimers()
  })

  it('are asked for once when none is left', async () => {
    open()
    await vi.advanceTimersByTimeAsync(600000)
    expect(readFiles).toHaveBeenCalledExactlyOnceWith('p1')
  })

  it('are asked for again until they are read, and seldom while they only wait', async () => {
    readFiles
      .mockResolvedValueOnce(left(2))
      .mockResolvedValueOnce(left(0, 1, 'budget'))
      .mockResolvedValueOnce(left(0))
    const { state } = open()
    await flushPromises()
    expect(state.value?.reading).toBe(2)

    await vi.advanceTimersByTimeAsync(5000)
    expect(state.value?.waitsFor).toBe('budget')
    await vi.advanceTimersByTimeAsync(5000)
    expect(readFiles).toHaveBeenCalledTimes(2)
    await vi.advanceTimersByTimeAsync(55000)
    expect(state.value).toEqual(left(0))
    await vi.advanceTimersByTimeAsync(600000)
    expect(readFiles).toHaveBeenCalledTimes(3)
  })

  it('are asked for when another file became ready, not when one was removed', async () => {
    const { files } = open()
    await flushPromises()
    files.value = [{ id: 1, state: 'ready' } as ProjectSourceItem]
    await nextTick()
    expect(readFiles).toHaveBeenCalledTimes(2)
    files.value = []
    await nextTick()
    expect(readFiles).toHaveBeenCalledTimes(2)
  })

  it('go on at once when somebody made room in a full project', async () => {
    readFiles.mockResolvedValueOnce(left(0, 1, 'full')).mockResolvedValueOnce(left(1))
    const { state, items } = open()
    items.value = [{ id: 'a' } as BoardItem, { id: 'b' } as BoardItem]
    await flushPromises()
    expect(readFiles).toHaveBeenCalledTimes(1)
    items.value = [{ id: 'b' } as BoardItem]
    await flushPromises()
    expect(state.value?.reading).toBe(1)
    items.value = []
    await flushPromises()
    expect(readFiles).toHaveBeenCalledTimes(2)
  })

  it('are not asked for while nobody looks, and at once when somebody does again', async () => {
    readFiles.mockResolvedValue(left(1))
    open()
    visible = 'hidden'
    await vi.advanceTimersByTimeAsync(60000)
    expect(readFiles).toHaveBeenCalledTimes(1)
    visible = 'visible'
    document.dispatchEvent(new Event('visibilitychange'))
    expect(readFiles).toHaveBeenCalledTimes(2)
  })

  it('keep what they said through a failed question and ask again', async () => {
    readFiles.mockResolvedValueOnce(left(1)).mockRejectedValueOnce(new Error('down'))
    const { state } = open()
    await vi.advanceTimersByTimeAsync(5000)
    expect(state.value?.reading).toBe(1)
    await vi.advanceTimersByTimeAsync(5000)
    expect(state.value?.reading).toBe(0)
  })

  it('never show the answer of the project that was left', async () => {
    let answer: (files: BoardFiles) => void = () => undefined
    readFiles.mockReturnValueOnce(new Promise((done) => (answer = done)))
    const { state, project } = open()
    project.value = 'p2'
    await flushPromises()
    answer(left(9))
    await flushPromises()
    expect(state.value).toEqual(left(0))
  })
})

describe('the line about them', () => {
  const line = (files: BoardFiles | null) =>
    mount(ProjectBoardFilesLine, { props: { files }, global: { plugins: [englishI18n()] } })

  it('is there only while files are left', () => {
    expect(line(null).text()).toBe('')
    expect(line(left(0)).text()).toBe('')
    expect(line(left(1)).text()).toContain('The AI is reading a file.')
    expect(line(left(3)).text()).toContain('The AI is reading 3 files.')
  })

  it('says why files wait, also while others are read', () => {
    expect(line(left(2, 1, 'budget')).text()).toContain('One file is not read yet because')
    expect(line(left(0, 4, 'full')).text()).toContain('4 files are not read to their end')
    expect(line(left(0, 2, 'model')).text()).toContain('the AI is not answering right now')
  })
})
