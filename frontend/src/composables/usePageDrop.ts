import { onMounted, onUnmounted, ref } from 'vue'

/**
 * A drop target over a whole page. Something dragged in from outside the
 * page (files, or a mail a mail program hands over) lights the target; a
 * drag that started inside the page is left alone. The drop answers with
 * its files, which may be none: some mail programs hand over nothing.
 */
export function usePageDrop(onDrop: (files: File[]) => void, enabled: () => boolean = () => true) {
  const dragging = ref(false)
  let depth = 0
  let internal = false

  function fromOutside(event: DragEvent): boolean {
    return enabled() && !internal && event.dataTransfer !== null
  }

  function onDragStart(): void {
    internal = true
  }

  function onDragEnd(): void {
    internal = false
  }

  function onDragEnter(event: DragEvent): void {
    if (!fromOutside(event)) return
    event.preventDefault()
    depth++
    dragging.value = true
  }

  function onDragOver(event: DragEvent): void {
    if (!fromOutside(event)) return
    event.preventDefault()
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy'
  }

  function onDragLeave(event: DragEvent): void {
    if (!fromOutside(event)) return
    depth = Math.max(0, depth - 1)
    if (depth === 0) dragging.value = false
  }

  function onDropEvent(event: DragEvent): void {
    if (!fromOutside(event)) return
    event.preventDefault()
    depth = 0
    dragging.value = false
    onDrop(Array.from(event.dataTransfer?.files ?? []))
  }

  onMounted(() => {
    document.addEventListener('dragstart', onDragStart)
    document.addEventListener('dragend', onDragEnd)
  })
  onUnmounted(() => {
    document.removeEventListener('dragstart', onDragStart)
    document.removeEventListener('dragend', onDragEnd)
  })

  return {
    dragging,
    handlers: {
      dragenter: onDragEnter,
      dragover: onDragOver,
      dragleave: onDragLeave,
      drop: onDropEvent,
    },
  }
}
