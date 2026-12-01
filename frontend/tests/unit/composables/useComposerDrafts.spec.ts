import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { useComposerDrafts } from '@/composables/useComposerDrafts'

const textKey = 'synaplan_input_chat_7'
const filesKey = 'synaplan_input_attach_chat_7'
const blocksKey = 'synaplan_input_pasted_chat_7'

function composer() {
  const text = ref('')
  const files = ref<Array<{ file_id: number; filename: string; file_type: string }>>([])
  const pastedBlocks = ref<Array<{ id: string; content: string }>>([])
  const scope = { chatId: ref<number | null>(7), disabled: ref(false), held: ref(false) }
  const { clearDrafts } = useComposerDrafts({ text, files, pastedBlocks }, scope)
  return { text, files, pastedBlocks, clearDrafts }
}

describe('useComposerDrafts', () => {
  afterEach(() => {
    localStorage.clear()
    vi.useRealTimers()
  })

  it('keeps text, attachments and pasted blocks of the chat, and a sent message clears all three', async () => {
    vi.useFakeTimers()
    const { text, files, pastedBlocks, clearDrafts } = composer()

    text.value = 'Half a question'
    files.value = [{ file_id: 41, filename: 'notes.pdf', file_type: 'pdf' }]
    pastedBlocks.value = [{ id: 'p1', content: 'pasted table' }]
    await nextTick()
    vi.advanceTimersByTime(600)

    expect(JSON.parse(localStorage.getItem(textKey) ?? '{}').message).toBe('Half a question')
    expect(JSON.parse(localStorage.getItem(filesKey) ?? '{}').files[0].file_id).toBe(41)
    expect(JSON.parse(localStorage.getItem(blocksKey) ?? '{}').blocks[0].content).toBe(
      'pasted table'
    )

    clearDrafts()

    expect(localStorage.getItem(textKey)).toBeNull()
    expect(localStorage.getItem(filesKey)).toBeNull()
    expect(localStorage.getItem(blocksKey)).toBeNull()
  })
})
