import { onMounted, onUnmounted, ref } from 'vue'

const FIELD = 'input:not([type="checkbox"]):not([type="file"]), textarea, [contenteditable="true"]'

/** What a drop brought: its files, and how many folders were left out. */
export interface PageDrop {
  files: File[]
  folders: number
}

function carriesFiles(transfer: DataTransfer): boolean {
  return Array.from(transfer.types ?? []).includes('Files')
}

/** Text dragged onto a field belongs to the field, not to the page. */
function forField(event: DragEvent): boolean {
  const target = event.target
  if (!(target instanceof Element) || target.closest(FIELD) === null) return false
  return event.dataTransfer !== null && !carriesFiles(event.dataTransfer)
}

/** A folder arrives as a file without content; a browser cannot send it. */
function read(transfer: DataTransfer | null): PageDrop {
  const all = Array.from(transfer?.files ?? [])
  const folders = new Set<string>()
  for (const item of Array.from(transfer?.items ?? [])) {
    const entry = item.kind === 'file' ? item.webkitGetAsEntry?.() : null
    if (entry?.isDirectory) folders.add(entry.name)
  }
  if (folders.size === 0) return { files: all, folders: 0 }
  return {
    files: all.filter((file) => !(folders.has(file.name) && file.type === '')),
    folders: folders.size,
  }
}

/**
 * A drop target over a whole page. Something dragged in from outside the
 * page (files, or a mail a mail program hands over) lights the target; a
 * drag that started inside the page is left alone, and so is text dragged
 * onto a field. The drop answers with its files, which may be none: some
 * mail programs hand over nothing. Folders are counted, not handed over.
 */
export function usePageDrop(onDrop: (drop: PageDrop) => void, enabled: () => boolean = () => true) {
  const dragging = ref(false)
  let depth = 0
  let internal = false

  function fromOutside(event: DragEvent): boolean {
    return enabled() && !internal && event.dataTransfer !== null && !forField(event)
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
    onDrop(read(event.dataTransfer))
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
