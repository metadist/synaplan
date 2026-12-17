import { ref } from 'vue'

/**
 * Files dragged onto the chat. `dragging` drives the overlay; the counter
 * keeps it up while the pointer crosses child elements, which fire their own
 * enter and leave events.
 */
export function useFileDrop(onFiles: (files: File[]) => Promise<void> | void) {
  const dragging = ref(false)
  let depth = 0

  const onDragEnter = (event: DragEvent) => {
    if (event.dataTransfer?.types.includes('Files')) {
      depth++
      dragging.value = true
    }
  }

  // Only allows the drop; the state changes on enter and leave.
  const onDragOver = (event: DragEvent) => {
    event.preventDefault()
  }

  const onDragLeave = () => {
    depth--
    // Hide the overlay only when the pointer truly leaves the area.
    if (depth <= 0) {
      depth = 0
      dragging.value = false
    }
  }

  const onDrop = async (event: DragEvent) => {
    depth = 0
    dragging.value = false
    const files = event.dataTransfer?.files
    if (files && files.length > 0) {
      await onFiles(Array.from(files))
    }
  }

  return { dragging, onDragEnter, onDragOver, onDragLeave, onDrop }
}
