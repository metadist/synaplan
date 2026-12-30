import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'
import ChatInput from '@/components/ChatInput.vue'
import { chatApi } from '@/services/api/chatApi'
import { deleteFile } from '@/services/filesService'
import { ApiError } from '@/services/api/httpClient'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useChatsStore } from '@/stores/chats'
import { useModelMixStore } from '@/stores/modelMix'
import type { AIModel } from '@/types/ai-models'
import { PASTE_BLOCK_MIN_CHARS } from '@/utils/pastedContent'

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {}, fullPath: '/chat' }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, string>) => {
      const translations: Record<string, string> = {
        'chatInput.tools.summarizeInstruction':
          'Summarize the attached document. Length: {length}. Answer in {language}.',
        'chatInput.tools.summarizeLengthValue.short': 'short',
        'chatInput.tools.summarizeLengthValue.medium': 'medium',
        'chatInput.tools.summarizeLengthValue.long': 'long',
        'chatInput.tools.summarizeLang.de': 'German',
        'chatInput.tools.summarizeLang.en': 'English',
        'chatInput.tools.summarizeLang.es': 'Spanish',
        'chatInput.tools.summarizeLang.fr': 'French',
        'chatInput.tools.summarizeLang.tr': 'Turkish',
        'files.refusal.file.limit.ask': '{name}: limit used up',
        'files.refusal.file.limit.until': '{name}: limit used up until {date}',
        'files.refusal.file.failed': '{name}: not added',
        'files.refusal.file.type_refused': '{name}: this kind is not taken',
      }
      const template = translations[key] ?? key
      if (!params) {
        return template
      }
      return template.replace(/\{(\w+)\}/g, (_, name: string) => params[name] ?? `{${name}}`)
    },
    te: () => false,
    locale: { value: 'en' },
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    billing: { enabled: false },
    speech: {
      webSpeechEnabled: false,
      whisperEnabled: false,
      speechToTextAvailable: false,
    },
  }),
}))

vi.mock('@/services/api/chatApi', () => ({
  chatApi: {
    uploadChatFile: vi.fn().mockResolvedValue({
      success: true,
      file_id: 1,
      filename: 'doc.pdf',
      size: 3,
      mime: 'application/pdf',
      file_type: 'pdf',
      status: 'ready',
      extracted_text_length: 10,
    }),
    transcribeAudio: vi.fn(),
  },
}))

const notifications = vi.hoisted(() => ({
  success: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
  info: vi.fn(),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => notifications,
}))

vi.mock('@/services/filesService', () => ({
  getFileGroups: vi.fn().mockResolvedValue([]),
  deleteFile: vi.fn().mockResolvedValue({ success: true, message: 'ok' }),
}))

vi.mock('@/services/api/configApi', () => ({
  configApi: {
    getModels: vi.fn().mockResolvedValue({ success: true, models: {}, providers: [] }),
    getDefaultModels: vi.fn().mockResolvedValue({ success: true, defaults: {} }),
    saveDefaultModels: vi.fn().mockResolvedValue({ success: true, message: 'ok' }),
    resetDefaultModels: vi.fn().mockResolvedValue({ success: true, message: 'ok', defaults: {} }),
  },
}))

const TextareaStub = {
  props: ['modelValue', 'placeholder', 'rows'],
  emits: ['update:modelValue', 'focus', 'blur'],
  template:
    '<textarea data-testid="input-chat-message" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
  methods: {
    focus(this: { $el: HTMLTextAreaElement }) {
      this.$el.focus()
    },
  },
}

type ChatInputExposed = {
  armSummarize: () => void
  uploadFiles: (files: File[]) => Promise<number>
}

const mountInput = (props: Record<string, unknown> = {}): VueWrapper =>
  mount(ChatInput, {
    attachTo: document.body,
    props,
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        Icon: true,
        Textarea: TextareaStub,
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

const uploadedFile = (filename: string, mime: string, fileType: string, fileId: number) => ({
  success: true,
  file_id: fileId,
  filename,
  size: 3,
  mime,
  file_type: fileType,
  status: 'ready',
  extracted_text_length: 0,
})

const attachPdf = async (wrapper: VueWrapper) => {
  await (wrapper.vm as unknown as ChatInputExposed).uploadFiles([
    new File(['hi'], 'doc.pdf', { type: 'application/pdf' }),
  ])
  await flushPromises()
}

describe('ChatInput summarize tool', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
  })

  it('shows options when armed and hides them on send', async () => {
    const wrapper = mountInput()
    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(false)

    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(true)

    await attachPdf(wrapper)
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
    await wrapper.vm.$nextTick()

    expect(wrapper.emitted('send')).toBeTruthy()
    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(false)
  })

  it('hides options when the last attachment is removed', async () => {
    const wrapper = mountInput()
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(wrapper)
    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(true)

    await wrapper.get('[data-testid="btn-remove-chat-file"]').trigger('click')
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(false)
  })

  it('prefills the composer only when it is empty', async () => {
    const wrapper = mountInput()
    const textarea = wrapper.get('[data-testid="input-chat-message"]')

    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(wrapper)
    expect((textarea.element as HTMLTextAreaElement).value).toBe(
      'Summarize the attached document. Length: medium. Answer in English.'
    )

    const typed = mountInput()
    await typed.get('[data-testid="input-chat-message"]').setValue('keep my wording')
    ;(typed.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(typed)
    expect(
      (typed.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement).value
    ).toBe('keep my wording')
  })

  it('prefills when a file is already attached', async () => {
    const wrapper = mountInput()
    await attachPdf(wrapper)
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await wrapper.vm.$nextTick()

    expect(
      (wrapper.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement).value
    ).toBe('Summarize the attached document. Length: medium. Answer in English.')
  })

  it('rewrites the generated instruction when length or language changes', async () => {
    const wrapper = mountInput()
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(wrapper)

    const textarea = wrapper.get('[data-testid="input-chat-message"]')
    await wrapper.get('[data-testid="select-summarize-length"]').setValue('short')
    await wrapper.vm.$nextTick()
    expect((textarea.element as HTMLTextAreaElement).value).toBe(
      'Summarize the attached document. Length: short. Answer in English.'
    )

    await wrapper.get('[data-testid="select-summarize-language"]').setValue('fr')
    await wrapper.vm.$nextTick()
    expect((textarea.element as HTMLTextAreaElement).value).toBe(
      'Summarize the attached document. Length: short. Answer in French.'
    )
  })

  it('does not overwrite a manually edited instruction', async () => {
    const wrapper = mountInput()
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(wrapper)

    await wrapper.get('[data-testid="input-chat-message"]').setValue('keep my wording')
    await wrapper.get('[data-testid="select-summarize-length"]').setValue('long')
    await wrapper.get('[data-testid="select-summarize-language"]').setValue('de')
    await wrapper.vm.$nextTick()

    expect(
      (wrapper.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement).value
    ).toBe('keep my wording')
  })

  it('asks the AI with a summary, and with nothing else', async () => {
    const wrapper = mountInput()
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Dinner at eight?')
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(wrapper)
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')

    const asked = (wrapper.emitted('send') ?? []).map(
      ([, options]) => (options as { asksAi?: boolean } | undefined)?.asksAi
    )
    expect(asked).toEqual([undefined, true])
  })

  it('sends the selected summarize language with the attachment', async () => {
    const wrapper = mountInput()
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await attachPdf(wrapper)
    await wrapper.get('[data-testid="select-summarize-language"]').setValue('fr')
    await wrapper.vm.$nextTick()
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
    await wrapper.vm.$nextTick()

    const sent = wrapper.emitted('send')?.[0] as [string, { language?: string; fileIds?: number[] }]
    expect(sent[1]).toMatchObject({ language: 'fr', fileIds: [1] })
  })

  it('does not send while summarize is armed without a file', async () => {
    const wrapper = mountInput()
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await wrapper.vm.$nextTick()
    await wrapper.get('[data-testid="input-chat-message"]').setValue('summarize this')
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
    await wrapper.vm.$nextTick()

    expect(wrapper.emitted('send')).toBeFalsy()
    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(true)
  })

  it('does not arm for guests', async () => {
    const wrapper = mountInput({ isGuestMode: true })
    ;(wrapper.vm as unknown as ChatInputExposed).armSummarize()
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="summarize-options"]').exists()).toBe(false)
    expect(wrapper.emitted('guestFeatureGate')).toEqual([['attach']])
  })
})

describe('ChatInput staged attachments', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
    vi.mocked(deleteFile).mockClear()
    vi.mocked(chatApi.uploadChatFile).mockReset()
    vi.mocked(chatApi.uploadChatFile).mockResolvedValue({
      success: true,
      file_id: 1,
      filename: 'doc.pdf',
      size: 3,
      mime: 'application/pdf',
      file_type: 'pdf',
      status: 'ready',
      extracted_text_length: 10,
    })
  })

  it('deletes a staged upload when the chip is removed', async () => {
    const wrapper = mountInput()
    await attachPdf(wrapper)

    await wrapper.get('[data-testid="btn-remove-chat-file"]').trigger('click')
    await flushPromises()

    expect(deleteFile).toHaveBeenCalledWith(1)
    expect(wrapper.find('[data-testid="btn-remove-chat-file"]').exists()).toBe(false)
  })

  it('deletes the staged row when extraction fails', async () => {
    vi.mocked(chatApi.uploadChatFile).mockResolvedValueOnce({
      success: true,
      file_id: 9,
      filename: 'bad.pdf',
      size: 3,
      mime: 'application/pdf',
      file_type: 'pdf',
      status: 'error',
      extracted_text_length: 0,
      extraction_error: 'document_extraction_failed',
    })

    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles([
      new File(['x'], 'bad.pdf', { type: 'application/pdf' }),
    ])
    await flushPromises()

    expect(deleteFile).toHaveBeenCalledWith(9)
    expect(wrapper.find('[data-testid="btn-remove-chat-file"]').exists()).toBe(false)
  })

  it('deletes a file that was still being read when another chat was opened', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 5
    const wrapper = mountInput()
    vi.mocked(chatApi.uploadChatFile).mockImplementationOnce(async () => {
      chats.activeChatId = 6
      await nextTick()
      return uploadedFile('doc.pdf', 'application/pdf', 'pdf', 7)
    })
    await attachPdf(wrapper)

    expect(deleteFile).toHaveBeenCalledWith(7)
    expect(wrapper.find('[data-testid="btn-remove-chat-file"]').exists()).toBe(false)
  })

  it('uploads the next file only once an unreadable one is deleted', async () => {
    const order: string[] = []
    vi.mocked(deleteFile).mockImplementationOnce(async () => {
      await new Promise((resolve) => setTimeout(resolve, 5))
      order.push('deleted')
      return { success: true, message: 'ok' }
    })
    vi.mocked(chatApi.uploadChatFile)
      .mockResolvedValueOnce({
        ...uploadedFile('bad.pdf', 'application/pdf', 'pdf', 9),
        extraction_error: 'document_extraction_failed',
      })
      .mockImplementationOnce(async () => {
        order.push('next upload')
        return uploadedFile('good.pdf', 'application/pdf', 'pdf', 10)
      })

    await (mountInput().vm as unknown as ChatInputExposed).uploadFiles([
      new File(['x'], 'bad.pdf', { type: 'application/pdf' }),
      new File(['x'], 'good.pdf', { type: 'application/pdf' }),
    ])

    expect(order).toEqual(['deleted', 'next upload'])
  })

  it('keeps a partially read document attached and says how much was read', async () => {
    notifications.warning.mockClear()
    vi.mocked(chatApi.uploadChatFile).mockResolvedValueOnce({
      success: true,
      file_id: 11,
      filename: 'plan.pdf',
      size: 3,
      mime: 'application/pdf',
      file_type: 'pdf',
      status: 'extracted',
      extracted_text_length: 900,
      extraction_quality: 'partial',
      extraction_coverage: { unit: 'page', total: 40, unread: 30 },
    })

    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles([
      new File(['x'], 'plan.pdf', { type: 'application/pdf' }),
    ])
    await flushPromises()

    expect(deleteFile).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="btn-remove-chat-file"]').exists()).toBe(true)
    expect(notifications.warning).toHaveBeenCalledTimes(1)
    expect(notifications.warning).toHaveBeenCalledWith(
      'chatInput.documentPartiallyRead.pages',
      10000
    )
  })

  it('does not warn about a document that was read in full', async () => {
    notifications.warning.mockClear()

    const wrapper = mountInput()
    await attachPdf(wrapper)

    expect(notifications.warning).not.toHaveBeenCalled()
  })
})

const pickedChatModel = (): AIModel => ({
  id: 55,
  service: 'OpenAI',
  name: 'GPT-5.4',
  tag: 'CHAT',
  providerId: 'gpt-5.4',
  quality: 9,
  rating: 1,
  priceIn: 1,
  priceOut: 1,
  description: null,
  isSystemModel: false,
  features: [],
})

describe('ChatInput explicit model pick', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
  })

  it('drops the explicit model pick after a model mix is applied', async () => {
    const aiConfig = useAiConfigStore()
    aiConfig.models.CHAT = [pickedChatModel()]

    const wrapper = mount(ChatInput, {
      attachTo: document.body,
      global: {
        mocks: { $t: (key: string) => key },
        stubs: {
          Icon: true,
          Textarea: TextareaStub,
          CommandPalette: true,
          FileMentionPalette: true,
          ToolsDropdown: true,
          ToolBadge: true,
          ModelDropdown: {
            name: 'ModelDropdown',
            props: ['modelValue'],
            emits: ['update:modelValue'],
            template:
              '<button type="button" data-testid="model-chip-name" @click="$emit(\'update:modelValue\', 55)">{{ modelValue === null ? "default" : "GPT" }}</button>',
          },
          KnowledgeFolderPicker: true,
          FileSelectionModal: true,
          PastedTextModal: true,
          QuoteChip: true,
        },
      },
    })

    const chip = wrapper.get('[data-testid="model-chip-name"]')
    expect(chip.text()).toBe('default')

    await chip.trigger('click')
    await wrapper.vm.$nextTick()

    expect(chip.text()).toBe('GPT')

    expect(await useModelMixStore().applyMix('default')).toBe(true)
    await wrapper.vm.$nextTick()

    expect(chip.text()).toBe('default')

    await wrapper.get('[data-testid="input-chat-message"]').setValue('Hello')
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')

    const sent = wrapper.emitted('send')?.[0] as [string, { modelId?: number }]
    expect(sent[0]).toBe('Hello')
    expect(sent[1].modelId).toBeUndefined()

    wrapper.unmount()
  })
})

describe('ChatInput media previews', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
    vi.mocked(deleteFile).mockClear()
    vi.mocked(chatApi.uploadChatFile).mockReset()
  })

  it('shows a picture with its name and keeps a document as a chip', async () => {
    vi.mocked(chatApi.uploadChatFile)
      .mockResolvedValueOnce(uploadedFile('shot.png', 'image/png', 'png', 2))
      .mockResolvedValueOnce(uploadedFile('notes.pdf', 'application/pdf', 'pdf', 3))

    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles([
      new File(['x'], 'shot.png', { type: 'image/png' }),
      new File(['x'], 'notes.pdf', { type: 'application/pdf' }),
    ])
    await flushPromises()

    const image = wrapper.get('[data-testid="img-composer-media"]')
    expect(image.attributes('alt')).toBe('shot.png')
    expect(wrapper.get('[data-testid="card-composer-media"]').text()).toContain('shot.png')
    expect(wrapper.find('[data-testid="chip-chat-file"]').text()).toContain('notes.pdf')
    expect(wrapper.findAll('[data-testid="img-composer-media"]')).toHaveLength(1)

    await wrapper
      .get('[data-testid="card-composer-media"] [data-testid="btn-remove-chat-file"]')
      .trigger('click')
    await flushPromises()

    expect(deleteFile).toHaveBeenCalledWith(2)
    expect(wrapper.find('[data-testid="img-composer-media"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="chip-chat-file"]').exists()).toBe(true)
  })

  it('shows a video still with a play mark and opens it larger', async () => {
    vi.mocked(chatApi.uploadChatFile).mockResolvedValueOnce(
      uploadedFile('clip.mp4', 'video/mp4', 'mp4', 4)
    )

    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles([
      new File(['x'], 'clip.mp4', { type: 'video/mp4' }),
    ])
    await flushPromises()

    expect(wrapper.find('[data-testid="media-composer-video"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="badge-composer-video"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chip-chat-file"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="card-composer-media"]').text()).toContain('clip.mp4')

    await wrapper.get('[data-testid="btn-composer-media"]').trigger('click')
    await flushPromises()

    const dialog = document.body.querySelector('[data-testid="modal-composer-media"]')
    expect(dialog).not.toBeNull()
    expect(dialog?.textContent).toContain('clip.mp4')
    expect(document.body.querySelector('[data-testid="media-composer-video-large"]')).not.toBeNull()

    wrapper.unmount()
  })
})

describe('ChatInput refused files', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
    vi.mocked(chatApi.uploadChatFile).mockReset()
    notifications.error.mockClear()
    notifications.success.mockClear()
  })

  const ENGLISH = 'Rate limit exceeded for FILE_ANALYSIS'
  const LIMIT_TOAST_MS = 10000
  const names = ['a.pdf', 'b.pdf', 'c.pdf']
  const picked = names.map((name) => new File(['x'], name, { type: 'application/pdf' }))
  const paste = async (wrapper: VueWrapper) => {
    await wrapper.get('[data-testid="comp-chat-input"]').trigger('paste', {
      clipboardData: {
        items: picked.map((file) => ({ kind: 'file', type: file.type, getAsFile: () => file })),
        files: picked,
        getData: () => '',
      },
    })
    await flushPromises()
  }

  it('names the files a used-up limit left out, keeps what is attached and tries no further file', async () => {
    vi.mocked(chatApi.uploadChatFile)
      .mockResolvedValueOnce(uploadedFile('a.pdf', 'application/pdf', 'pdf', 1))
      .mockRejectedValueOnce(new ApiError(429, ENGLISH, 'rate_limited'))
    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles(picked)
    await flushPromises()

    expect(chatApi.uploadChatFile).toHaveBeenCalledTimes(2)
    expect(notifications.error.mock.calls).toEqual([
      ['b.pdf, c.pdf: limit used up', LIMIT_TOAST_MS],
    ])
    expect(wrapper.findAll('[data-testid="btn-remove-chat-file"]')).toHaveLength(1)
  })

  it('names the date where the limit frees again', async () => {
    vi.mocked(chatApi.uploadChatFile).mockRejectedValueOnce(
      new ApiError(429, ENGLISH, 'rate_limited', { resetAt: 1_800_000_000 })
    )
    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles(picked)

    expect(notifications.error.mock.calls).toEqual([
      [
        expect.stringMatching(/^a\.pdf, b\.pdf, c\.pdf: limit used up until .*2027/),
        LIMIT_TOAST_MS,
      ],
    ])
  })

  it('goes on with the next file when only this one failed', async () => {
    vi.mocked(chatApi.uploadChatFile)
      .mockRejectedValueOnce(new ApiError(500, ENGLISH))
      .mockResolvedValueOnce(uploadedFile('b.pdf', 'application/pdf', 'pdf', 2))
      .mockResolvedValueOnce(uploadedFile('c.pdf', 'application/pdf', 'pdf', 3))
    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles(picked)
    await flushPromises()

    expect(wrapper.findAll('[data-testid="btn-remove-chat-file"]')).toHaveLength(2)
    expect(notifications.error.mock.calls).toEqual([['a.pdf: not added']])
  })

  it('says why the one file was refused and attaches the others', async () => {
    vi.mocked(chatApi.uploadChatFile)
      .mockResolvedValueOnce(uploadedFile('a.pdf', 'application/pdf', 'pdf', 1))
      .mockRejectedValueOnce(
        new ApiError(400, 'File storage failed: File type not allowed', 'type_refused')
      )
      .mockResolvedValueOnce(uploadedFile('c.pdf', 'application/pdf', 'pdf', 3))
    const wrapper = mountInput()
    const attached = await (wrapper.vm as unknown as ChatInputExposed).uploadFiles(picked)
    await flushPromises()

    expect(attached).toBe(2)
    expect(notifications.error.mock.calls).toEqual([['b.pdf: this kind is not taken']])
    expect(wrapper.findAll('[data-testid="btn-remove-chat-file"]')).toHaveLength(2)
  })

  it('claims no pasted file that was refused', async () => {
    vi.mocked(chatApi.uploadChatFile).mockRejectedValueOnce(
      new ApiError(429, ENGLISH, 'rate_limited')
    )
    await paste(mountInput())

    expect(notifications.error).toHaveBeenCalledTimes(1)
    expect(notifications.success).not.toHaveBeenCalled()
  })

  it('counts the pasted files that are attached', async () => {
    vi.mocked(chatApi.uploadChatFile)
      .mockResolvedValueOnce(uploadedFile('a.pdf', 'application/pdf', 'pdf', 1))
      .mockResolvedValueOnce(uploadedFile('b.pdf', 'application/pdf', 'pdf', 2))
      .mockResolvedValueOnce(uploadedFile('c.pdf', 'application/pdf', 'pdf', 3))
    await paste(mountInput())

    expect(notifications.success.mock.calls).toEqual([['chatInput.filesPasted']])
    expect(notifications.error).not.toHaveBeenCalled()
  })

  it('counts a pasted file as attached although another one was removed meanwhile', async () => {
    vi.mocked(chatApi.uploadChatFile).mockResolvedValueOnce(
      uploadedFile('old.pdf', 'application/pdf', 'pdf', 9)
    )
    const wrapper = mountInput()
    await (wrapper.vm as unknown as ChatInputExposed).uploadFiles([
      new File(['x'], 'old.pdf', { type: 'application/pdf' }),
    ])
    await flushPromises()

    vi.mocked(chatApi.uploadChatFile).mockImplementationOnce(async () => {
      await wrapper.get('[data-testid="btn-remove-chat-file"]').trigger('click')
      return uploadedFile('a.pdf', 'application/pdf', 'pdf', 1)
    })
    vi.mocked(chatApi.uploadChatFile)
      .mockResolvedValueOnce(uploadedFile('b.pdf', 'application/pdf', 'pdf', 2))
      .mockResolvedValueOnce(uploadedFile('c.pdf', 'application/pdf', 'pdf', 3))
    await paste(wrapper)

    expect(wrapper.findAll('[data-testid="btn-remove-chat-file"]')).toHaveLength(3)
    expect(notifications.success.mock.calls).toEqual([['chatInput.filesPasted']])
  })
})

describe('ChatInput beforeSend', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    document.body.innerHTML = ''
    vi.mocked(chatApi.uploadChatFile).mockReset()
    vi.mocked(chatApi.uploadChatFile).mockResolvedValue(
      uploadedFile('notes.pdf', 'application/pdf', 'pdf', 7)
    )
  })

  const pasteBlock = async (wrapper: VueWrapper) => {
    const textarea = wrapper.get('[data-testid="input-chat-message"]')
    ;(textarea.element as HTMLTextAreaElement).focus()
    await wrapper.get('[data-testid="comp-chat-input"]').trigger('paste', {
      clipboardData: {
        items: [],
        getData: (type: string) => (type === 'text/plain' ? 'P'.repeat(PASTE_BLOCK_MIN_CHARS) : ''),
      },
    })
  }

  it('keeps text, attachments, pasted blocks and the quote when the send is refused', async () => {
    const beforeSend = vi.fn().mockResolvedValue(false)
    const wrapper = mountInput({
      beforeSend,
      quote: { text: 'quoted line', messageId: 4 },
    })
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Hello with a file')
    await attachPdf(wrapper)
    await pasteBlock(wrapper)

    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
    await flushPromises()

    expect(beforeSend).toHaveBeenCalledWith('Hello with a file')
    expect(wrapper.emitted('send')).toBeFalsy()
    expect(wrapper.emitted('clearQuote')).toBeFalsy()
    expect(
      (wrapper.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement).value
    ).toBe('Hello with a file')
    expect(wrapper.find('[data-testid="chip-chat-file"]').text()).toContain('notes.pdf')
    expect(wrapper.find('[data-testid="chip-pasted-text"]').exists()).toBe(true)
  })

  it('clears the draft only after beforeSend accepts', async () => {
    let resolveSend: (accepted: boolean) => void = () => {}
    const beforeSend = vi.fn(
      () =>
        new Promise<boolean>((resolve) => {
          resolveSend = resolve
        })
    )
    const wrapper = mountInput({
      beforeSend,
      quote: { text: 'quoted line', messageId: 4 },
    })
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Hello')
    await attachPdf(wrapper)

    const pending = wrapper.get('[data-testid="btn-chat-send"]').trigger('click')
    expect(wrapper.emitted('send')).toBeFalsy()
    expect(wrapper.find('[data-testid="chip-chat-file"]').exists()).toBe(true)

    resolveSend(true)
    await pending

    expect(wrapper.emitted('send')).toBeTruthy()
    expect(wrapper.emitted('clearQuote')).toEqual([[]])
    expect(
      (wrapper.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement).value
    ).toBe('')
    expect(wrapper.find('[data-testid="chip-chat-file"]').exists()).toBe(false)
  })

  it('still clears inside the click when beforeSend accepts immediately', async () => {
    const beforeSend = vi.fn().mockReturnValue(true)
    const wrapper = mountInput({ beforeSend })
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Hello')

    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')

    expect(beforeSend).toHaveBeenCalledWith('Hello')
    expect(wrapper.emitted('send')?.[0]?.[0]).toBe('Hello')
    expect(
      (wrapper.get('[data-testid="input-chat-message"]').element as HTMLTextAreaElement).value
    ).toBe('')
  })
})
