import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'
import ChatInput from '@/components/ChatInput.vue'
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

const mountInput = (): VueWrapper =>
  mount(ChatInput, {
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
  })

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
    takeDraftText: () => string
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

    expect(composer(wrapper).takeDraftText()).toBe(draft)
    await nextTick()
    expect(composer(wrapper).message).toBe('')
    expect(composer(wrapper).draftText()).toBe('')
    expect(wrapper.find(CARD).exists()).toBe(false)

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
