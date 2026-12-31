import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { useComposerDrafts } from '@/composables/useComposerDrafts'
import { useFilePersistence } from '@/composables/useInputPersistence'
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
  const { clearDrafts } = page.run(() => useComposerDrafts({ text, files, pastedBlocks }, scope))!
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
  function open(incognito = false, chat: number | null = 7) {
    const chatId = ref(chat)
    const disabled = ref(incognito)
    const handingOver = ref(false)
    const text = ref('')
    const files = ref<Array<{ file_id: number; filename: string; file_type: string }>>([])
    const pastedBlocks = ref<Array<{ id: string; content: string }>>([])
    const page = mount({
      setup() {
        useComposerDrafts({ text, files, pastedBlocks }, { chatId, disabled, held: handingOver })
        return () => null
      },
    })
    const fill = (message: string) => {
      text.value = message
      files.value = [{ file_id: 41, filename: 'notes.pdf', file_type: 'pdf' }]
      pastedBlocks.value = [{ id: 'p1', content: 'pasted table' }]
    }
    const held = () => [text.value, files.value.length, pastedBlocks.value.length]
    return { page, fill, held, chatId, disabled, handingOver }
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

  it.each([
    ['its session ends', () => setDraftAccount(null)],
    ['another account signs in', () => setDraftAccount(BEN)],
    ['it is closed', () => undefined],
  ])('an empty tab leaves the draft of another tab alone when %s', async (_when, happens) => {
    const emptyTab = open()
    const typingTab = open()
    typingTab.fill('From the other tab')
    await nextTick()
    typingTab.page.unmount()

    happens()
    emptyTab.page.unmount()

    setDraftAccount(ANA)
    const later = open()
    expect(later.held()).toEqual(['From the other tab', 1, 1])
    later.page.unmount()
  })

  it('a tab with an older text does not put it over a newer one, but its own change counts', async () => {
    const first = open()
    first.fill('Half')
    await nextTick()
    first.page.unmount()
    const oldTab = open()
    const newTab = open()
    newTab.fill('Half a question, finished')
    await nextTick()
    newTab.page.unmount()
    oldTab.page.unmount()

    const later = open()
    expect(later.held()[0]).toBe('Half a question, finished')
    later.fill('')
    await nextTick()
    later.page.unmount()
    expect(localStorage.getItem('synaplan_input_u2_chat_7')).toBeNull()
  })

  it('stores nothing that arrives after the sign-out, until somebody signs in', async () => {
    const composer = open()
    forgetDrafts()
    setDraftAccount(null)
    composer.fill('An upload that finished late')
    await nextTick()
    expect(stored()).toEqual([])

    setDraftAccount(BEN)
    expect(composer.held()).toEqual(['', 0, 0])
    composer.fill('From Ben')
    await nextTick()
    composer.page.unmount()

    expect(stored()).toHaveLength(3)
    expect(stored().every((key) => key.startsWith(`synaplan_input_u${BEN}_`))).toBe(true)
  })

  it('does not turn the text of an incognito chat into a draft when that chat ends', async () => {
    const composer = open(true)
    composer.fill('Secret')
    await nextTick()

    // Leaving the page ends the incognito chat first, in the same moment.
    composer.disabled.value = false
    composer.page.unmount()

    expect(stored()).toEqual([])
  })

  it('leaves the text of an ended incognito chat out of the chat that was behind it', async () => {
    const composer = open(true)
    composer.fill('Secret')
    await nextTick()

    composer.disabled.value = false
    await nextTick()
    composer.chatId.value = 8
    await nextTick()
    expect(composer.held()).toEqual(['', 0, 0])
    expect(stored()).toEqual([])

    composer.fill('An ordinary draft')
    await nextTick()
    composer.page.unmount()
    expect(stored()).toHaveLength(3)
  })

  it('takes the text of an incognito chat off the screen when another account signs in', async () => {
    const composer = open(true)
    composer.fill('Secret')
    await nextTick()

    setDraftAccount(BEN)

    expect(composer.held()).toEqual(['', 0, 0])
    composer.page.unmount()
    expect(stored()).toEqual([])
  })

  it('keeps the draft of the chat being left when the account changes during a new chat', async () => {
    const composer = open()
    composer.fill('From Ana')
    await nextTick()
    composer.handingOver.value = true
    await nextTick()

    setDraftAccount(BEN)
    composer.handingOver.value = false
    await nextTick()
    composer.page.unmount()

    setDraftAccount(ANA)
    const anas = open()
    expect(anas.held()).toEqual(['From Ana', 1, 1])
    anas.page.unmount()
  })

  it('leaves no copy behind when text typed before a chat was open moves into that chat', async () => {
    const { fill, held, chatId, page } = open(false, null)
    fill('typed before the chat was there')
    await nextTick()

    chatId.value = 68
    await nextTick()

    expect(held()).toEqual(['typed before the chat was there', 1, 1])
    page.unmount()
    expect(stored().sort()).toEqual([
      'synaplan_input_u2_attach_chat_68',
      'synaplan_input_u2_chat_68',
      'synaplan_input_u2_pasted_chat_68',
    ])
  })

  it('shows the draft of an account that becomes known while the empty composer is open', async () => {
    const before = open()
    before.fill('From Ana')
    await nextTick()
    before.page.unmount()
    setDraftAccount(null)

    const composer = open()
    expect(composer.held()).toEqual(['', 0, 0])
    setDraftAccount(ANA)

    expect(composer.held()).toEqual(['From Ana', 1, 1])
    composer.page.unmount()
  })
})

describe('the files chosen on the Library page', () => {
  const FILES = [new File(['x'], 'letter.pdf')]
  const names = () =>
    useFilePersistence('files_upload')
      .loadFileMetadata()
      ?.map((f) => f.name)

  beforeEach(() => {
    localStorage.clear()
    setDraftAccount(null)
    setDraftAccount(2)
  })

  afterEach(() => {
    setDraftAccount(null)
    localStorage.clear()
  })

  it('stay with the account an upload began in when its session ends meanwhile', () => {
    const { saveFileMetadata } = useFilePersistence('files_upload')
    setDraftAccount(null)
    saveFileMetadata(FILES)

    setDraftAccount(3)
    expect(names()).toBeUndefined()
    setDraftAccount(2)
    expect(names()).toEqual(['letter.pdf'])
  })

  it('are not stored any more once the person has signed out', () => {
    const { saveFileMetadata } = useFilePersistence('files_upload')
    forgetDrafts()
    setDraftAccount(null)
    saveFileMetadata(FILES)

    expect(localStorage.length).toBe(0)
  })
})
