import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { usePageDrop } from '@/composables/usePageDrop'

interface Extra {
  types?: string[]
  items?: { kind: string; webkitGetAsEntry: () => { isDirectory: boolean; name: string } }[]
  target?: Element
}

function dragEvent(type: string, files: File[] | null, extra: Extra = {}): DragEvent {
  const event = new Event(type, { bubbles: true, cancelable: true }) as DragEvent
  Object.defineProperty(event, 'dataTransfer', {
    value:
      files === null
        ? null
        : { files, dropEffect: 'none', types: extra.types ?? ['Files'], items: extra.items ?? [] },
  })
  if (extra.target) Object.defineProperty(event, 'target', { value: extra.target })
  return event
}

function mountPage(enabled = true) {
  const onDrop = vi.fn()
  let drop!: ReturnType<typeof usePageDrop>
  const Page = defineComponent({
    setup() {
      drop = usePageDrop(onDrop, () => enabled)
      return () => h('div')
    },
  })
  const wrapper = mount(Page, { attachTo: document.body })
  return { onDrop, drop: () => drop, wrapper }
}

describe('usePageDrop', () => {
  it('lights up for a drag from outside and hands over the files', () => {
    const { onDrop, drop, wrapper } = mountPage()
    const file = new File(['x'], 'a.pdf')

    drop().handlers.dragenter(dragEvent('dragenter', [file]))
    expect(drop().dragging.value).toBe(true)

    const event = dragEvent('drop', [file])
    drop().handlers.drop(event)
    expect(event.defaultPrevented).toBe(true)
    expect(drop().dragging.value).toBe(false)
    expect(onDrop).toHaveBeenCalledWith({ files: [file], folders: 0 })
    wrapper.unmount()
  })

  it('answers a drop that brings no file with an empty list', () => {
    const { onDrop, drop, wrapper } = mountPage()
    drop().handlers.drop(dragEvent('drop', []))
    expect(onDrop).toHaveBeenCalledWith({ files: [], folders: 0 })
    wrapper.unmount()
  })

  it('stays lit while the drag moves between the page’s parts', () => {
    const { drop, wrapper } = mountPage()
    drop().handlers.dragenter(dragEvent('dragenter', []))
    drop().handlers.dragenter(dragEvent('dragenter', []))
    drop().handlers.dragleave(dragEvent('dragleave', []))
    expect(drop().dragging.value).toBe(true)
    drop().handlers.dragleave(dragEvent('dragleave', []))
    expect(drop().dragging.value).toBe(false)
    wrapper.unmount()
  })

  it('leaves a drag alone that started inside the page', () => {
    const { onDrop, drop, wrapper } = mountPage()
    document.dispatchEvent(new Event('dragstart'))
    drop().handlers.dragenter(dragEvent('dragenter', []))
    drop().handlers.drop(dragEvent('drop', []))
    expect(drop().dragging.value).toBe(false)
    expect(onDrop).not.toHaveBeenCalled()

    document.dispatchEvent(new Event('dragend'))
    drop().handlers.drop(dragEvent('drop', []))
    expect(onDrop).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('leaves a folder out and counts it', () => {
    const { onDrop, drop, wrapper } = mountPage()
    const file = new File(['x'], 'a.pdf', { type: 'application/pdf' })
    const folder = new File([], 'Scans')
    const entry = (isDirectory: boolean, name: string) => ({
      kind: 'file',
      webkitGetAsEntry: () => ({ isDirectory, name }),
    })
    drop().handlers.drop(
      dragEvent('drop', [file, folder], { items: [entry(false, 'a.pdf'), entry(true, 'Scans')] })
    )
    expect(onDrop).toHaveBeenCalledWith({ files: [file], folders: 1 })
    wrapper.unmount()
  })

  it('leaves text alone that is dragged onto a field, but takes a file there', () => {
    const { onDrop, drop, wrapper } = mountPage()
    const field = document.createElement('textarea')
    const text = dragEvent('drop', [], { types: ['text/plain'], target: field })
    drop().handlers.dragenter(dragEvent('dragenter', [], { types: ['text/plain'], target: field }))
    drop().handlers.drop(text)
    expect(drop().dragging.value).toBe(false)
    expect(text.defaultPrevented).toBe(false)
    expect(onDrop).not.toHaveBeenCalled()

    const file = new File(['x'], 'a.pdf')
    drop().handlers.drop(dragEvent('drop', [file], { target: field }))
    expect(onDrop).toHaveBeenCalledWith({ files: [file], folders: 0 })
    wrapper.unmount()
  })

  it('does nothing while it is switched off', () => {
    const { onDrop, drop, wrapper } = mountPage(false)
    drop().handlers.dragenter(dragEvent('dragenter', []))
    drop().handlers.drop(dragEvent('drop', []))
    expect(drop().dragging.value).toBe(false)
    expect(onDrop).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
