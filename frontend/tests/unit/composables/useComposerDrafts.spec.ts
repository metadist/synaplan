import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { useComposerDrafts } from '@/composables/useComposerDrafts'
import { forgetDrafts, setDraftAccount } from '@/services/draftStorage'

const textKey = 'synaplan_input_chat_7'
const filesKey = 'synaplan_input_attach_chat_7'
const blocksKey = 'synaplan_input_pasted_chat_7'

function composer() {
  const text = ref('')
  const files = ref<Array<{ file_id: number; filename: string; file_type: string }>>([])
  const pastedBlocks = ref<Array<{ id: string; content: string }>>([])
  const scope = { chatId: ref<number | null>(7), disabled: ref(false), held: ref(false) }
  const page = effectScope()
  const { clearDrafts } = page.run(() =>
    useComposerDrafts({ text, files, pastedBlocks }, scope)
  )!
  return { text, files, pastedBlocks, clearDrafts, close: () => page.stop() }
}

describe('useComposerDrafts', () => {
  afterEach(() => {
    localStorage.clear()
    vi.useRealTimers()
  })

  it('keeps text, attachments and pasted blocks of the chat, and a sent message clears all three', async () => {
    vi.useFakeTimers()
    const { text, files, pastedBlocks, clearDrafts, close } = composer()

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
    close()
  })
})

describe('drafts and accounts', () => {
  const ANA = 2
  const BEN = 3

  /** A composer on a page: leaving the page stores what it still holds. */
  function open(incognito = false) {
    const text = ref('')
    const files = ref<Array<{ file_id: number; filename: string; file_type: string }>>([])
    const pastedBlocks = ref<Array<{ id: string; content: string }>>([])
    const page = mount({
      setup() {
        useComposerDrafts(
          { text, files, pastedBlocks },
          { chatId: ref<number | null>(7), disabled: ref(incognito), held: ref(false) }
        )
        return () => null
      },
    })
    const fill = (message: string) => {
      text.value = message
      files.value = [{ file_id: 41, filename: 'notes.pdf', file_type: 'pdf' }]
      pastedBlocks.value = [{ id: 'p1', content: 'pasted table' }]
    }
    const held = () => [text.value, files.value.length, pastedBlocks.value.length]
    return { page, fill, held }
  }

  const stored = () =>
    Array.from({ length: localStorage.length }, (_, index) => localStorage.key(index) ?? '').filter(
      (key) => key.startsWith('synaplan_input_')
    )

  beforeEach(() => {
    localStorage.clear()
    setDraftAccount(null)
    setDraftAccount(ANA)
  })

  afterEach(() => {
    setDraftAccount(null)
    localStorage.clear()
  })

  it('leaves nothing behind when the person signs out with text in the field', async () => {
    const composer = open()
    composer.fill('Private')
    await nextTick()
    expect(stored()).not.toEqual([])

    forgetDrafts()
    setDraftAccount(null)
    expect(composer.held()).toEqual(['', 0, 0])
    await nextTick()
    composer.page.unmount()

    expect(stored()).toEqual([])
  })

  it('leaves nothing behind when the page closes in the same moment', () => {
    const composer = open()
    composer.fill('Private')

    forgetDrafts()
    setDraftAccount(null)
    composer.page.unmount()

    expect(stored()).toEqual([])
  })

  it('gives the text back to the same person after the session ended, not to another one', async () => {
    const before = open()
    before.fill('Half a question')
    await nextTick()
    setDraftAccount(null)
    before.page.unmount()

    setDraftAccount(BEN)
    const bens = open()
    expect(bens.held()).toEqual(['', 0, 0])
    bens.page.unmount()

    setDraftAccount(null)
    setDraftAccount(ANA)
    const anas = open()
    expect(anas.held()).toEqual(['Half a question', 1, 1])
    anas.page.unmount()
  })

  it('swaps the content when the account changes under an open composer', async () => {
    const composer = open()
    composer.fill('From Ana')
    await nextTick()

    setDraftAccount(BEN)
    expect(composer.held()).toEqual(['', 0, 0])
    composer.fill('From Ben')
    await nextTick()

    setDraftAccount(ANA)
    expect(composer.held()).toEqual(['From Ana', 1, 1])
    composer.page.unmount()
  })

  it('keeps the content on screen while the same person signs in again', async () => {
    const composer = open()
    composer.fill('Still typing')
    await nextTick()

    setDraftAccount(null)
    setDraftAccount(ANA)

    expect(composer.held()).toEqual(['Still typing', 1, 1])
    composer.page.unmount()
  })

  it('stores nothing of an incognito chat, whoever signs in or out', async () => {
    const composer = open(true)
    composer.fill('Secret')
    await nextTick()

    setDraftAccount(BEN)
    expect(stored()).toEqual([])
    forgetDrafts()
    composer.page.unmount()

    expect(stored()).toEqual([])
  })
})
