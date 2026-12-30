import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { useFilesBeingRead } from '@/composables/useFilesBeingRead'
import en from '@/i18n/locales/en/files.json'
import type { FileItem, FileVectorState } from '@/services/filesService'

const error = vi.fn()
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error }) }))

const file = (id: number, state: FileVectorState, failure: string | null = null) =>
  ({ id, filename: `${id}.txt`, vector_state: state, failure }) as FileItem

function watching(first: FileItem[]) {
  const files = ref(first)
  const refresh = vi.fn(async () => {})
  const host = mount(
    defineComponent({
      setup() {
        useFilesBeingRead(files, refresh)
        return () => h('div')
      },
    })
  )
  return { files, refresh, host }
}

describe('useFilesBeingRead', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    error.mockClear()
  })
  afterEach(() => vi.useRealTimers())

  it('asks for nothing while no file is being read', async () => {
    const { refresh } = watching([file(1, 'vectorized'), file(2, 'failed', 'no_text')])
    await vi.advanceTimersByTimeAsync(60_000)

    expect(refresh).not.toHaveBeenCalled()
    expect(error).not.toHaveBeenCalled()
  })

  it('asks until the file is read, also after a load that failed, and then stops', async () => {
    const { files, refresh } = watching([file(1, 'pending')])
    refresh.mockRejectedValueOnce(new Error('offline')).mockImplementationOnce(async () => {
      files.value = [file(1, 'vectorized')]
    })
    vi.spyOn(console, 'error').mockImplementation(() => {})
    await vi.advanceTimersByTimeAsync(60_000)

    expect(refresh).toHaveBeenCalledTimes(2)
    expect(error).not.toHaveBeenCalled()
  })

  it('says why a file it waited for could not be read, once', async () => {
    const { files, refresh } = watching([file(1, 'pending'), file(2, 'failed', 'no_text')])
    refresh.mockImplementation(async () => {
      files.value = [file(1, 'failed', 'interrupted'), file(2, 'failed', 'no_text')]
    })
    await vi.advanceTimersByTimeAsync(60_000)

    expect(error.mock.calls).toEqual([[`1.txt: ${en.files.failure.interrupted}`]])
  })

  it('stops with the page', async () => {
    const { refresh, host } = watching([file(1, 'pending')])
    host.unmount()
    await vi.advanceTimersByTimeAsync(60_000)

    expect(refresh).not.toHaveBeenCalled()
  })
})
