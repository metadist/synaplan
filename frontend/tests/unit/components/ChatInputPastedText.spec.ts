import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, nextTick, ref } from 'vue'
import ChatInput from '@/components/ChatInput.vue'
import type { ComposerHandle } from '@/components/chat/composerHandle'
import { busyRefused } from '@/composables/useBusyRetryOffer'
import { useNotification } from '@/composables/useNotification'
import { chatApi } from '@/services/api/chatApi'
import { PASTE_BLOCK_MIN_CHARS } from '@/utils/pastedContent'

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {}, fullPath: '/chat' }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'en' } }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    speech: {
      webSpeechEnabled: false,
      whisperEnabled: false,
      speechToTextAvailable: false,
    },
  }),
}))

vi.mock('@/services/api/chatApi', () => ({
  chatApi: {
    uploadChatFile: vi.fn(),
    transcribeAudio: vi.fn(),
    enhanceMessage: vi.fn(),
  },
}))

const longPaste = 'L'.repeat(PASTE_BLOCK_MIN_CHARS)

const mounting = {
  attachTo: document.body,
  global: {
    mocks: { $t: (key: string) => key },
    stubs: {
      Icon: true,
      Textarea: {
        template: '<textarea data-testid="input-chat-message" />',
        methods: { focus() {} },
      },
      CommandPalette: true,
      FileMentionPalette: true,
      ToolsDropdown: true,
      ToolBadge: true,
      ModelDropdown: true,
      KnowledgeFolderPicker: true,
      FileSelectionModal: true,
      PastedTextModal: true,
      QuoteChip: true,
    },
  },
}

const mountInput = (): VueWrapper => mount(ChatInput, mounting)

const pasteIntoComposer = async (wrapper: VueWrapper, text: string) => {
  const textarea = wrapper.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement
  textarea.focus()
  await wrapper.get('[data-testid="comp-chat-input"]').trigger('paste', {
    clipboardData: {
      items: [],
      getData: (type: string) => (type === 'text/plain' ? text : ''),
    },
  })
  await nextTick()
  return textarea
}

const CARD = '[data-testid="chip-pasted-text"]'

/** What the composer shows and what others reach on it. */
const composer = (wrapper: VueWrapper) =>
  wrapper.vm as unknown as {
    message: string
    setInputText: (text: string) => void
    submitText: (text: string) => Promise<boolean>
    draftText: () => string
  }

const sentText = async (wrapper: VueWrapper) => {
  await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
  const [text, options] = wrapper.emitted('send')?.at(-1) as [string, { webSearch: boolean }]
  return { text, webSearch: options.webSearch }
}

describe('ChatInput pasted text blocks', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
  })

  it('leaves a short paste in the textarea', async () => {
    const wrapper = mountInput()
    const textarea = await pasteIntoComposer(wrapper, 'short note')

    expect(wrapper.find('[data-testid="chip-pasted-text"]').exists()).toBe(false)
    expect(document.activeElement).toBe(textarea)
  })

  it('turns a long paste into a card and keeps the textarea focused', async () => {
    const wrapper = mountInput()
    const textarea = await pasteIntoComposer(wrapper, longPaste)

    expect(wrapper.find('[data-testid="chip-pasted-text"]').exists()).toBe(true)
    expect(document.activeElement).toBe(textarea)
  })

  it('removes the card with the X button', async () => {
    const wrapper = mountInput()
    await pasteIntoComposer(wrapper, longPaste)

    await wrapper.get('[data-testid="btn-pasted-text-remove"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="chip-pasted-text"]').exists()).toBe(false)
  })

  it('enables send from a pasted block alone and wraps the text on send', async () => {
    const wrapper = mountInput()
    await pasteIntoComposer(wrapper, longPaste)

    const send = wrapper.get('[data-testid="btn-chat-send"]')
    expect((send.element as HTMLButtonElement).disabled).toBe(false)

    await send.trigger('click')
    const emitted = wrapper.emitted('send')
    expect(emitted).toBeTruthy()
    expect(String(emitted?.[0]?.[0])).toContain('<pasted-content>')
    expect(String(emitted?.[0]?.[0])).toContain(longPaste)
    expect(wrapper.find('[data-testid="chip-pasted-text"]').exists()).toBe(false)
  })

  it('asks for no web search when a short paste begins with the command', async () => {
    const wrapper = mountInput()
    await pasteIntoComposer(wrapper, '/search our prices')

    expect(wrapper.find(CARD).exists()).toBe(true)
    expect(composer(wrapper).message).toBe('')
    expect(await sentText(wrapper)).toEqual({
      text: '<pasted-content>\n/search our prices\n</pasted-content>',
      webSearch: false,
    })
  })

  it('takes what a phone keyboard inserts from its clipboard as a paste, and no typed key', async () => {
    const wrapper = mountInput()
    const field = wrapper.get('[data-testid="input-chat-message"]')
    const insert = (data: string) => {
      const event = new InputEvent('beforeinput', { data, bubbles: true, cancelable: true })
      return field.element.dispatchEvent(event)
    }

    for (const key of '/search our') expect(insert(key)).toBe(true)
    expect(insert('our prices')).toBe(true)
    await nextTick()
    expect(wrapper.find(CARD).exists()).toBe(false)

    expect(insert('/search our prices')).toBe(false)
    await nextTick()
    expect(wrapper.find(CARD).exists()).toBe(true)
  })

  it.each([
    ['in the middle of a text', 'Look at this: ', 14, 14],
    ['over a part of a text', 'Look at this', 8, 12],
  ])('leaves the command in the field %s, where it is a word', async (_where, text, from, to) => {
    const wrapper = mountInput()
    const field = wrapper.get<HTMLTextAreaElement>('[data-testid="input-chat-message"]').element
    field.value = text
    field.setSelectionRange(from, to)
    const piece = { items: [], getData: () => '/search our prices' }
    const paste = new Event('paste', { bubbles: true, cancelable: true })

    expect(field.dispatchEvent(Object.assign(paste, { clipboardData: piece }))).toBe(true)
    const event = { data: '/search our prices', bubbles: true, cancelable: true }
    expect(field.dispatchEvent(new InputEvent('beforeinput', event))).toBe(true)
    await nextTick()
    expect(wrapper.find(CARD).exists()).toBe(false)
  })

  it('makes no card of a long text that is inserted without a paste', async () => {
    const wrapper = mountInput()
    const event = { data: longPaste, bubbles: true, cancelable: true }
    const field = wrapper.get('[data-testid="input-chat-message"]').element

    expect(field.dispatchEvent(new InputEvent('beforeinput', event))).toBe(true)
    await nextTick()
    expect(wrapper.find(CARD).exists()).toBe(false)
  })

  it('takes no paste that lands in another field of the composer', async () => {
    const wrapper = mountInput()
    const other = document.createElement('input')
    wrapper.get('[data-testid="comp-chat-input"]').element.append(other)
    other.focus()
    const paste = new Event('paste', { bubbles: true, cancelable: true })
    const long = { clipboardData: { items: [], getData: () => longPaste } }

    expect(other.dispatchEvent(Object.assign(paste, long))).toBe(true)
    await nextTick()
    expect(wrapper.find(CARD).exists()).toBe(false)
  })

  it('leaves an insertion alone that it cannot stop', async () => {
    const wrapper = mountInput()
    const event = new InputEvent('beforeinput', { data: '/search our prices', bubbles: true })
    wrapper.get('[data-testid="input-chat-message"]').element.dispatchEvent(event)
    await nextTick()

    expect(wrapper.find(CARD).exists()).toBe(false)
  })

  it('sends a typed command as before', async () => {
    const wrapper = mountInput()
    composer(wrapper).setInputText('/search ')
    expect(composer(wrapper).message).toBe('/search ')
    composer(wrapper).message = '/search our prices'
    await nextTick()

    expect((await sentText(wrapper)).text).toBe('/search our prices')
  })

  it('has the pasted blocks of a text that comes back as cards again', async () => {
    const wrapper = mountInput()
    await pasteIntoComposer(wrapper, '/search our prices')
    composer(wrapper).message = 'Is this right?'
    const draft = composer(wrapper).draftText()
    await wrapper.get('[data-testid="btn-pasted-text-remove"]').trigger('click')
    expect(composer(wrapper).draftText()).toBe('Is this right?')

    composer(wrapper).setInputText(draft)
    await nextTick()
    expect(composer(wrapper).message).toBe('Is this right?')
    expect(wrapper.findAll(CARD)).toHaveLength(1)

    await expect(composer(wrapper).submitText(draft)).resolves.toBe(true)
    expect(wrapper.emitted('send')?.map(([text]) => text)).toEqual([draft])
  })

  it('keeps a pasted card when a text without one is put in', async () => {
    const wrapper = mountInput()
    await pasteIntoComposer(wrapper, longPaste)
    composer(wrapper).setInputText('Sum it up')
    await nextTick()

    expect(wrapper.findAll(CARD)).toHaveLength(1)
    expect((await sentText(wrapper)).text).toBe(
      `<pasted-content>\n${longPaste}\n</pasted-content>\n\nSum it up`
    )
  })

  it.each([
    ['our prices', '/search our prices of this year', 'our prices of this year'],
    ['/search prices', '/search our prices of this year', '/search our prices of this year'],
  ])(
    'lets a rewritten text ask for the web only where the person did: %j',
    async (own, by, now) => {
      vi.mocked(chatApi.enhanceMessage).mockResolvedValueOnce({ enhanced: by } as never)
      const wrapper = mountInput()
      composer(wrapper).setInputText(own)
      await nextTick()
      await wrapper.get('[data-testid="btn-chat-enhance"]').trigger('click')
      await flushPromises()

      expect(composer(wrapper).message).toBe(now)
    }
  )
})

describe('ChatInput: a message a busy server did not take', () => {
  /** The composer as the chat has it: what it exposes, and nothing else of it. */
  function mountInChat(props: Record<string, unknown> = {}) {
    const input = ref<ComposerHandle | null>(null)
    const chat = mount(
      defineComponent({
        components: { ChatInput },
        setup: () => ({ input, props }),
        template: '<ChatInput ref="input" v-bind="props" />',
      }),
      mounting
    )
    const wrapper = chat.findComponent(ChatInput) as unknown as VueWrapper
    const refuse = (text: string) => {
      busyRefused(
        text,
        (key) => key,
        input.value,
        () => true
      )
      return () => useNotification().notifications.value.at(-1)!.action!.onClick()
    }
    return { wrapper, refuse }
  }

  const refused =
    '<pasted-content>\n/search our prices\n</pasted-content>\n\n/tmp\n\nWhy is it full?'

  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
    useNotification().notifications.value.splice(0)
  })

  it('has it back as it was, and sends it from there once', async () => {
    const { wrapper, refuse } = mountInChat()
    const tryAgain = refuse(refused)
    await nextTick()
    expect(composer(wrapper).message).toBe('/tmp\n\nWhy is it full?')
    expect(wrapper.findAll(CARD)).toHaveLength(1)

    tryAgain()
    await flushPromises()
    expect(wrapper.emitted('send')?.map(([text]) => text)).toEqual([refused])
    expect(composer(wrapper).draftText()).toBe('')
  })

  it('sends it past the next message, whose text, cards and web search stay', async () => {
    const { wrapper, refuse } = mountInChat()
    await pasteIntoComposer(wrapper, longPaste)
    composer(wrapper).message = 'The next one'
    const next = composer(wrapper).draftText()
    const own = wrapper.vm as unknown as { activeTool: string | null }
    own.activeTool = 'search'
    await nextTick()

    refuse(refused)()
    await flushPromises()
    const [text, options] = wrapper.emitted('send')?.[0] as [string, Record<string, unknown>]
    expect(text).toBe(refused)
    for (const key of ['webSearch', 'fileIds', 'voiceReply', 'quotedText', 'asksAi']) {
      expect(options[key]).toBeUndefined()
    }
    expect(composer(wrapper).draftText()).toBe(next)
    expect(own.activeTool).toBe('search')
    expect((await sentText(wrapper)).webSearch).toBe(true)
  })

  it.each([{ isStreaming: true }, { sendLocked: true }])(
    'keeps it on offer while the composer cannot send: %j',
    async (props) => {
      const { wrapper, refuse } = mountInChat(props)
      composer(wrapper).message = 'The next one'
      await nextTick()

      refuse(refused)()
      await flushPromises()
      expect(wrapper.emitted('send')).toBeUndefined()
      expect(composer(wrapper).draftText()).toBe('The next one')
      const offers = useNotification().notifications.value.filter((note) => note.action)
      expect(offers.map((note) => note.message)).toEqual([
        'chatError.busyKeptDraft',
        'chatError.busyKeptDraft',
      ])
    }
  )
})
