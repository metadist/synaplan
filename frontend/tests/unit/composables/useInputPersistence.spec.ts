/**
 * Tests for useAutoPersist / useInputPersistence — specifically the chatId
 * watcher that decides which draft to load when activeChatId changes.
 *
 * Critical scenario: activeChatId: null → realId while the user has already
 * typed. The text must NOT be wiped; it is carried forward into the new slot.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { defineComponent, ref, nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import {
  useAttachmentPersist,
  useAutoPersist,
  usePastedBlocksPersist,
  type PersistedChatAttachment,
} from '@/composables/useInputPersistence'

const STORAGE_PREFIX = 'synaplan_input_'

function slotKey(chatId: number | null): string {
  return chatId == null ? `${STORAGE_PREFIX}chat` : `${STORAGE_PREFIX}chat_${chatId}`
}

function writeSlot(chatId: number | null, text: string) {
  localStorage.setItem(slotKey(chatId), JSON.stringify({ message: text, timestamp: Date.now() }))
}

describe('useAutoPersist — chatId watcher', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    localStorage.clear()
    vi.restoreAllMocks()
  })

  it('real chat switch: loads the draft of the target chat', async () => {
    const chatId = ref<number | null>(1)
    const input = ref('')

    writeSlot(2, 'draft for chat 2')

    useAutoPersist(input, 'chat', chatId)

    chatId.value = 2
    await nextTick()

    expect(input.value).toBe('draft for chat 2')
  })

  it('null → realId: typed text is kept, not wiped', async () => {
    const chatId = ref<number | null>(null)
    const input = ref('hello world')

    useAutoPersist(input, 'chat', chatId)

    chatId.value = 42
    await nextTick()

    expect(input.value).toBe('hello world')
  })

  it('null → realId with existing draft: the draft wins', async () => {
    const chatId = ref<number | null>(null)
    const input = ref('')

    writeSlot(42, 'saved draft for 42')

    useAutoPersist(input, 'chat', chatId)

    chatId.value = 42
    await nextTick()

    expect(input.value).toBe('saved draft for 42')
  })

  it('real chat switch to chat with no draft: input is cleared', async () => {
    const chatId = ref<number | null>(1)
    const input = ref('leftover text')

    useAutoPersist(input, 'chat', chatId)

    chatId.value = 99
    await nextTick()

    expect(input.value).toBe('')
  })

  it('null → realId: an in-progress upload is kept', async () => {
    const chatId = ref<number | null>(null)
    const files = ref([
      {
        file_id: 0,
        filename: 'most_important_thing.txt',
        file_type: 'txt',
        name: 'most_important_thing.txt',
        processing: true,
      },
    ])

    useAttachmentPersist(files, 'chat', chatId)

    chatId.value = 7
    await nextTick()

    expect(files.value).toEqual([
      {
        file_id: 0,
        filename: 'most_important_thing.txt',
        file_type: 'txt',
        name: 'most_important_thing.txt',
        processing: true,
      },
    ])
  })

  it('held switch: typed text stays and becomes the draft of the chat on screen', async () => {
    const chatId = ref<number | null>(1008)
    const held = ref(true)
    const input = ref('')
    writeSlot(1008, 'draft of the previous chat')

    useAutoPersist(input, 'chat', chatId, undefined, held)
    input.value = 'Who are you?'
    chatId.value = 1009
    await nextTick()
    held.value = false
    await nextTick()

    expect(input.value).toBe('Who are you?')
    expect(JSON.parse(localStorage.getItem(slotKey(1009))!).message).toBe('Who are you?')
    expect(JSON.parse(localStorage.getItem(slotKey(1008))!).message).toBe(
      'draft of the previous chat'
    )
  })

  it('held with nothing typed: release loads the draft of the chat on screen', async () => {
    const chatId = ref<number | null>(1008)
    const held = ref(true)
    const input = ref('')
    writeSlot(1008, 'kept draft')

    useAutoPersist(input, 'chat', chatId, undefined, held)
    held.value = false
    await nextTick()

    expect(input.value).toBe('kept draft')
  })

  it('held from a chat with a draft: the draft stays there and the composer starts empty', async () => {
    const chatId = ref<number | null>(7)
    const held = ref(false)
    const input = ref('draft of chat 7')

    useAutoPersist(input, 'chat', chatId, undefined, held)
    held.value = true
    await nextTick()
    expect(input.value).toBe('')

    input.value = 'For the new chat'
    chatId.value = 8
    await nextTick()
    held.value = false
    await nextTick()

    expect(input.value).toBe('For the new chat')
    expect(JSON.parse(localStorage.getItem(slotKey(8))!).message).toBe('For the new chat')
    expect(JSON.parse(localStorage.getItem(slotKey(7))!).message).toBe('draft of chat 7')
  })

  it('text from the left chat is flushed to its own storage slot', async () => {
    const chatId = ref<number | null>(7)
    const input = ref('unsaved text in chat 7')

    useAutoPersist(input, 'chat', chatId)

    chatId.value = 8
    await nextTick()

    const stored = localStorage.getItem(slotKey(7))
    expect(stored).not.toBeNull()
    const parsed = JSON.parse(stored!)
    expect(parsed.message).toBe('unsaved text in chat 7')
  })

  it('saves a new-chat draft when the composer is left before the save delay', () => {
    const chatId = ref<number | null>(5)
    const input = ref('hello from a new chat')
    const Harness = defineComponent({
      setup() {
        useAutoPersist(input, 'chat', chatId)
      },
      template: '<div />',
    })

    const wrapper = mount(Harness)
    wrapper.unmount()

    const stored = localStorage.getItem(slotKey(5))
    expect(stored).not.toBeNull()
    expect(JSON.parse(stored!).message).toBe('hello from a new chat')
  })
})

interface ComposerFile {
  file_id: number
  filename: string
  file_type: string
  name?: string
  processing: boolean
  staged?: boolean
}

function attachKey(chatId: number | null): string {
  return chatId == null ? `${STORAGE_PREFIX}attach_chat` : `${STORAGE_PREFIX}attach_chat_${chatId}`
}

function writeAttachments(chatId: number | null, files: Array<Omit<ComposerFile, 'processing'>>) {
  localStorage.setItem(attachKey(chatId), JSON.stringify({ files, timestamp: Date.now() }))
}

const ready = (id: number, filename: string): ComposerFile => ({
  file_id: id,
  filename,
  file_type: 'txt',
  processing: false,
  staged: true,
})

describe('useAttachmentPersist — chatId watcher', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    localStorage.clear()
  })

  it('real chat switch: loads the attachments of the target chat', async () => {
    const chatId = ref<number | null>(1)
    const files = ref<ComposerFile[]>([ready(10, 'one.txt')])
    writeAttachments(2, [{ file_id: 20, filename: 'two.txt', file_type: 'txt' }])

    useAttachmentPersist(files, 'chat', chatId)
    chatId.value = 2
    await nextTick()

    expect(files.value.map((f) => f.file_id)).toEqual([20])
  })

  it('null → realId: attachments added before the chat had an id are kept, uploads included', async () => {
    const chatId = ref<number | null>(null)
    const uploading: ComposerFile = {
      file_id: 0,
      filename: 'draft.txt',
      file_type: 'txt',
      name: 'draft.txt',
      processing: true,
      staged: true,
    }
    const files = ref<ComposerFile[]>([ready(10, 'one.txt'), uploading])

    useAttachmentPersist(files, 'chat', chatId)
    chatId.value = 42
    await nextTick()

    expect(files.value).toEqual([ready(10, 'one.txt'), uploading])
    expect(localStorage.getItem(attachKey(null))).toBeNull()
    const stored = JSON.parse(localStorage.getItem(attachKey(42))!)
    expect(stored.files.map((f: ComposerFile) => f.file_id)).toEqual([10])
  })

  it('held switch: attachments stay and move to the chat on screen', async () => {
    const chatId = ref<number | null>(1008)
    const held = ref(true)
    const files = ref<ComposerFile[]>([])
    writeAttachments(1008, [{ file_id: 30, filename: 'old.txt', file_type: 'txt' }])

    useAttachmentPersist(files, 'chat', chatId, undefined, held)
    files.value = [ready(10, 'one.txt')]
    chatId.value = 1009
    await nextTick()
    held.value = false
    await nextTick()

    expect(files.value.map((f) => f.file_id)).toEqual([10])
    expect(JSON.parse(localStorage.getItem(attachKey(1009))!).files[0].file_id).toBe(10)
    expect(JSON.parse(localStorage.getItem(attachKey(1008))!).files[0].file_id).toBe(30)
  })

  it('held from a chat with attachments: they stay with that chat and the composer starts empty', async () => {
    const chatId = ref<number | null>(7)
    const held = ref(false)
    const files = ref<ComposerFile[]>([ready(30, 'old.txt')])

    useAttachmentPersist(files, 'chat', chatId, undefined, held)
    held.value = true
    await nextTick()
    expect(files.value).toEqual([])

    files.value = [ready(10, 'one.txt')]
    chatId.value = 8
    await nextTick()
    held.value = false
    await nextTick()

    expect(files.value.map((f) => f.file_id)).toEqual([10])
    expect(JSON.parse(localStorage.getItem(attachKey(8))!).files[0].file_id).toBe(10)
    expect(JSON.parse(localStorage.getItem(attachKey(7))!).files[0].file_id).toBe(30)
  })

  it('null → realId with saved attachments for that chat: the saved ones win', async () => {
    const chatId = ref<number | null>(null)
    const files = ref<ComposerFile[]>([])
    writeAttachments(42, [{ file_id: 30, filename: 'saved.txt', file_type: 'txt' }])

    useAttachmentPersist(files, 'chat', chatId)
    chatId.value = 42
    await nextTick()

    expect(files.value.map((f) => f.file_id)).toEqual([30])
  })
})

describe('usePastedBlocksPersist — chatId watcher', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    localStorage.clear()
  })

  it('null → realId: pasted blocks are kept and move to the new chat', async () => {
    const chatId = ref<number | null>(null)
    const blocks = ref([{ id: 'b1', content: 'pasted log' }])

    usePastedBlocksPersist(blocks, 'chat', chatId)
    chatId.value = 42
    await nextTick()

    expect(blocks.value).toEqual([{ id: 'b1', content: 'pasted log' }])
    expect(localStorage.getItem(`${STORAGE_PREFIX}pasted_chat`)).toBeNull()
    expect(localStorage.getItem(`${STORAGE_PREFIX}pasted_chat_42`)).not.toBeNull()
  })

  it('held switch: pasted blocks stay and move to the chat on screen', async () => {
    const chatId = ref<number | null>(1008)
    const held = ref(true)
    const blocks = ref<Array<{ id: string; content: string }>>([])

    usePastedBlocksPersist(blocks, 'chat', chatId, undefined, held)
    blocks.value = [{ id: 'b1', content: 'pasted log' }]
    chatId.value = 1009
    await nextTick()
    held.value = false
    await nextTick()

    expect(blocks.value).toEqual([{ id: 'b1', content: 'pasted log' }])
    expect(localStorage.getItem(`${STORAGE_PREFIX}pasted_chat_1009`)).not.toBeNull()
    expect(localStorage.getItem(`${STORAGE_PREFIX}pasted_chat_1008`)).toBeNull()
  })

  it('held from a chat with pasted blocks: they stay with that chat and the composer starts empty', async () => {
    const chatId = ref<number | null>(7)
    const held = ref(false)
    const blocks = ref([{ id: 'b7', content: 'paste of chat 7' }])

    usePastedBlocksPersist(blocks, 'chat', chatId, undefined, held)
    held.value = true
    await nextTick()
    expect(blocks.value).toEqual([])

    blocks.value = [{ id: 'b8', content: 'paste for the new chat' }]
    chatId.value = 8
    await nextTick()
    held.value = false
    await nextTick()

    const slot = (id: number) =>
      JSON.parse(localStorage.getItem(`${STORAGE_PREFIX}pasted_chat_${id}`)!).blocks[0].content
    expect(blocks.value).toEqual([{ id: 'b8', content: 'paste for the new chat' }])
    expect(slot(8)).toBe('paste for the new chat')
    expect(slot(7)).toBe('paste of chat 7')
  })

  it('real chat switch: blocks of the left chat do not follow', async () => {
    const chatId = ref<number | null>(1)
    const blocks = ref([{ id: 'b1', content: 'chat 1 paste' }])

    usePastedBlocksPersist(blocks, 'chat', chatId)
    chatId.value = 2
    await nextTick()

    expect(blocks.value).toEqual([])
  })
})

describe('a composer that goes away in the moment its chat is replaced', () => {
  const Composer = defineComponent({
    setup() {
      const text = ref('')
      const files = ref<PersistedChatAttachment[]>([])
      const blocks = ref<Array<{ id: string; content: string }>>([])
      useAutoPersist(text, 'chat', shown)
      useAttachmentPersist(files, 'chat', shown)
      usePastedBlocksPersist(blocks, 'chat', shown)
      return { text, files, blocks }
    },
    template: '<div />',
  })
  const shown = ref<number | null>(null)
  const kept = (id: number | null) =>
    ['', 'attach_', 'pasted_'].filter((kind) =>
      localStorage.getItem(`${STORAGE_PREFIX}${kind}chat${id === null ? '' : `_${id}`}`)
    )

  function leaveFor(from: number | null, to: number | null) {
    localStorage.clear()
    shown.value = from
    const wrapper = mount(Composer)
    wrapper.vm.text = 'half a sentence'
    wrapper.vm.files = [{ file_id: 3, filename: 'a.pdf', file_type: 'pdf' }]
    wrapper.vm.blocks = [{ id: 'b1', content: 'log' }]
    shown.value = to
    wrapper.unmount()
  }

  it('leaves its content with the chat it was written for', () => {
    leaveFor(1, 2)
    expect(kept(1)).toHaveLength(3)
    expect(kept(2)).toEqual([])
    leaveFor(1, null)
    expect(kept(1)).toHaveLength(3)
    expect(kept(null)).toEqual([])
  })

  it('gives what was written before there was a chat to the new one', () => {
    leaveFor(null, 2)
    expect(kept(2)).toHaveLength(3)
  })
})
