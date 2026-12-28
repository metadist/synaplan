import { ref } from 'vue'

const hasFiles = (event: DragEvent): boolean => event.dataTransfer?.types.includes('Files') ?? false

/**
 * Files dragged onto the chat. `dragging` drives the overlay; the counter
 * keeps it up while the pointer crosses child elements, which fire their own
 * enter and leave events. `canDrop` says whether anything can take the files
 * right now; without it the overlay stays hidden and a drop is ignored.
 */
export function useFileDrop(
  onFiles: (files: File[]) => Promise<unknown> | void,
  canDrop: () => boolean = () => true
) {
  const dragging = ref(false)
  let depth = 0

  const reset = () => {
    depth = 0
    dragging.value = false
  }

  const onDragEnter = (event: DragEvent) => {
    if (!hasFiles(event) || !canDrop()) return
    depth++
    dragging.value = true
  }

  // Only allows the drop; the state changes on enter and leave.
  const onDragOver = (event: DragEvent) => {
    event.preventDefault()
  }

  const onDragLeave = (event: DragEvent) => {
    if (!hasFiles(event)) return
    depth--
    // Hide the overlay only when the pointer truly leaves the area.
    if (depth <= 0) reset()
  }

  const onDrop = async (event: DragEvent) => {
    reset()
    const files = event.dataTransfer?.files
    if (files && files.length > 0 && canDrop()) {
      await onFiles(Array.from(files))
    }
  }

  return { dragging, onDragEnter, onDragOver, onDragLeave, onDrop }
}
