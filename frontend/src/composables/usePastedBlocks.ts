import { computed, ref, type Ref } from 'vue'
import { triggerHapticImpact } from '@/services/api/nativeHaptics'
import {
  asksForTheWeb,
  createPastedBlockId,
  extractPastedBlocks,
  insertedText,
  shouldBecomeBlock,
  wrapPastedBlocks,
  type PastedTextBlock,
} from '@/utils/pastedContent'

function isComposerTextarea(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) {
    return false
  }
  if (target instanceof HTMLTextAreaElement && target.closest('[data-testid="comp-chat-input"]')) {
    return true
  }
  return Boolean(
    target.closest('[data-testid="input-chat-message"], [data-testid="input-textarea"]')
  )
}

function asBlocks(contents: string[]): PastedTextBlock[] {
  return contents.map((content) => ({ id: createPastedBlockId(), content }))
}

/**
 * The pasted texts that stand as cards beside the composer's field: adding,
 * opening, editing and removing them, and the draft they are a part of.
 */
export function usePastedBlocks(typed: Ref<string>, focusField: () => void) {
  const pastedBlocks = ref<PastedTextBlock[]>([])
  const editingId = ref<string | null>(null)
  const editingPastedBlock = computed(
    () => pastedBlocks.value.find((block) => block.id === editingId.value) ?? null
  )

  function removePastedBlock(id: string): void {
    pastedBlocks.value = pastedBlocks.value.filter((block) => block.id !== id)
    if (editingId.value === id) editingId.value = null
    triggerHapticImpact('light')
  }

  function openPastedBlock(id: string): void {
    editingId.value = id
  }

  function closePastedBlock(): void {
    editingId.value = null
    if (typeof window !== 'undefined' && window.matchMedia('(min-width: 640px)').matches) {
      focusField()
    }
  }

  function savePastedBlock(content: string): void {
    const id = editingId.value
    if (!id) return
    if (content.trim()) {
      pastedBlocks.value = pastedBlocks.value.map((block) =>
        block.id === id ? { ...block, content } : block
      )
    } else {
      removePastedBlock(id)
    }
    closePastedBlock()
  }

  function clearPastedBlocks(): void {
    pastedBlocks.value = []
    editingId.value = null
  }

  /** The text goes beside the field instead of into it. */
  function takeAsBlock(event: Event, content: string): void {
    if (!event.cancelable) return
    if (!isComposerTextarea(event.target) && !isComposerTextarea(document.activeElement)) return
    event.preventDefault()
    pastedBlocks.value.push(...asBlocks([content]))
    triggerHapticImpact('light')
  }

  function onPasteText(event: ClipboardEvent): void {
    const content = insertedText(event)
    if (shouldBecomeBlock(content)) takeAsBlock(event, content)
  }

  /** The clipboard of a phone keyboard; what is typed never holds the command and words at once. */
  function onInsertText(event: Event): void {
    const content = insertedText(event)
    if (asksForTheWeb(content)) takeAsBlock(event, content)
  }

  /** What the composer holds, typed and pasted, as one text. */
  function draftText(): string {
    return wrapPastedBlocks(typed.value, pastedBlocks.value)
  }

  /** Hands the draft over and leaves the composer without one. */
  function takeDraftText(): string {
    const draft = draftText()
    typed.value = ''
    clearPastedBlocks()
    return draft
  }

  /** Replaces what is typed. A text that brings pasted blocks along has them as cards again. */
  function setDraftText(text: string): void {
    const draft = extractPastedBlocks(text)
    // Without a block nothing is trimmed: "/search " waits for its words.
    typed.value = draft.blocks.length > 0 ? draft.text : text
    if (draft.blocks.length > 0) pastedBlocks.value = asBlocks(draft.blocks)
  }

  return {
    pastedBlocks,
    editingPastedBlock,
    openPastedBlock,
    removePastedBlock,
    closePastedBlock,
    savePastedBlock,
    clearPastedBlocks,
    onPasteText,
    onInsertText,
    draftText,
    takeDraftText,
    setDraftText,
  }
}
