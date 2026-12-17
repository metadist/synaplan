import { describe, expect, it, vi } from 'vitest'
import { useFileDrop } from '@/composables/useFileDrop'

function dragEvent(types: string[], files: File[] = []): DragEvent {
  return {
    dataTransfer: { types, files } as unknown as DataTransfer,
    preventDefault: vi.fn(),
  } as unknown as DragEvent
}

describe('useFileDrop', () => {
  it('shows the overlay only for files', () => {
    const drop = useFileDrop(vi.fn())
    drop.onDragEnter(dragEvent(['text/plain']))
    expect(drop.dragging.value).toBe(false)
    drop.onDragEnter(dragEvent(['Files']))
    expect(drop.dragging.value).toBe(true)
  })

  it('keeps the overlay while the pointer crosses child elements', () => {
    const drop = useFileDrop(vi.fn())
    drop.onDragEnter(dragEvent(['Files']))
    drop.onDragEnter(dragEvent(['Files']))
    drop.onDragLeave(dragEvent(['Files']))
    expect(drop.dragging.value).toBe(true)
    drop.onDragLeave(dragEvent(['Files']))
    expect(drop.dragging.value).toBe(false)
  })

  it('does not let a text drag hide the overlay of a file drag', () => {
    const drop = useFileDrop(vi.fn())
    drop.onDragEnter(dragEvent(['Files']))
    drop.onDragLeave(dragEvent(['text/plain']))
    expect(drop.dragging.value).toBe(true)
  })

  it('shows no overlay and takes no files when nothing can receive them', async () => {
    const onFiles = vi.fn()
    const drop = useFileDrop(onFiles, () => false)
    const file = new File(['x'], 'a.txt')
    drop.onDragEnter(dragEvent(['Files']))
    expect(drop.dragging.value).toBe(false)
    await drop.onDrop(dragEvent(['Files'], [file]))
    expect(onFiles).not.toHaveBeenCalled()
  })

  it('hands the dropped files over and hides the overlay', async () => {
    const onFiles = vi.fn()
    const drop = useFileDrop(onFiles)
    const file = new File(['x'], 'a.txt')
    drop.onDragEnter(dragEvent(['Files']))
    await drop.onDrop(dragEvent(['Files'], [file]))
    expect(onFiles).toHaveBeenCalledWith([file])
    expect(drop.dragging.value).toBe(false)
  })

  it('ignores a drop without files', async () => {
    const onFiles = vi.fn()
    const drop = useFileDrop(onFiles)
    await drop.onDrop(dragEvent(['text/plain']))
    expect(onFiles).not.toHaveBeenCalled()
  })
})
