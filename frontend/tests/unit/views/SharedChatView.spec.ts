import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import SharedChatView from '@/views/SharedChatView.vue'
import { GetSharedChatResponseSchema } from '@/generated/api-schemas'
import { httpClient } from '@/services/api/httpClient'
import {
  SHARED_ANSWER_POLL_DELAYS_MS,
  SHARED_ANSWER_POLL_LIMIT_MS,
  SHARED_ANSWER_READ_TIMEOUT_MS,
} from '@/composables/useSharedAnswerPoll'

vi.mock('@/services/api/httpClient', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/httpClient')>()
  return {
    ...actual,
    httpClient: vi.fn(),
  }
})

const source = {
  n: 1,
  chunkId: 'chunk-1',
  fileId: 9,
  fileName: 'handbook.pdf',
  groupKey: 'docs',
  startLine: 4,
  endLine: 8,
}

const payload = {
  success: true,
  chat: { title: 'Shared', createdAt: '2026-10-01T00:00:00+00:00' },
  messages: [
    {
      id: 1,
      text: 'See the handbook.',
      direction: 'OUT' as const,
      timestamp: 1_700_000_000,
      ragSources: [source],
    },
  ],
}

const passage = {
  success: true,
  chunkId: 'chunk-1',
  fileId: 9,
  fileName: 'handbook.pdf',
  groupKey: 'docs',
  text: 'The cited passage',
  startLine: 4,
  endLine: 8,
}

describe('SharedChatView generated media', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('plays a generated video once, from the public uploads address', async () => {
    const video = {
      success: true,
      chat: { title: 'Luxor', createdAt: '2026-11-26T20:10:35+00:00' },
      messages: [
        {
          id: 2,
          text: '__VIDEO_GENERATED__',
          direction: 'OUT' as const,
          timestamp: 1_700_000_000,
          file: { path: '02/000/clip.mp4', type: 'video' },
          files: [
            {
              id: 9,
              filename: 'clip.mp4',
              fileType: 'video',
              filePath: '02/000/clip.mp4',
              fileSize: 100,
              fileMime: 'video/mp4',
            },
            {
              id: 10,
              filename: 'notes.pdf',
              fileType: 'pdf',
              filePath: '02/000/notes.pdf',
              fileSize: 20,
              fileMime: 'application/pdf',
            },
          ],
        },
      ],
    }
    vi.mocked(httpClient).mockResolvedValue(GetSharedChatResponseSchema.parse(video))

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/shared/:lang/:token', component: SharedChatView },
        { path: '/register', component: { template: '<div />' } },
      ],
    })
    await router.push('/shared/en/public-token')
    await router.isReady()

    const wrapper = mount(SharedChatView, {
      global: {
        plugins: [router],
        stubs: {
          MessageText: { template: '<p>{{ content }}</p>', props: ['content'] },
          MessageImage: { props: ['url'], template: '<img :src="url" />' },
          MessageVideo: { props: ['url'], template: '<video :src="url" />' },
          MessageAudio: { props: ['url'], template: '<audio :src="url" />' },
          MessageCode: true,
          MessageJson: true,
          BrandAttribution: true,
        },
      },
    })
    await flushPromises()

    const players = wrapper.findAll('video')
    expect(players).toHaveLength(1)
    expect(players[0]?.attributes('src')).toBe('/api/v1/files/uploads/02/000/clip.mp4')
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.get('[data-testid="link-shared-attachment"]').attributes('href')).toBe(
      '/api/v1/files/uploads/02/000/notes.pdf'
    )
  })

  it('plays a webm recording as video when the attachment says video/webm', async () => {
    const recording = {
      success: true,
      chat: { title: 'Recording', createdAt: '2026-11-26T20:10:35+00:00' },
      messages: [
        {
          id: 3,
          text: '',
          direction: 'OUT' as const,
          timestamp: 1_700_000_000,
          file: { path: '02/000/screen.webm', type: 'webm' },
          files: [
            {
              id: 11,
              filename: 'screen.webm',
              fileType: 'webm',
              filePath: '02/000/screen.webm',
              fileSize: 100,
              fileMime: 'video/webm',
            },
          ],
        },
        {
          id: 4,
          text: '',
          direction: 'IN' as const,
          timestamp: 1_700_000_001,
          file: { path: '02/000/note.webm', type: 'webm' },
          files: [
            {
              id: 12,
              filename: 'note.webm',
              fileType: 'webm',
              filePath: '02/000/note.webm',
              fileSize: 40,
              fileMime: 'audio/webm',
            },
          ],
        },
      ],
    }
    vi.mocked(httpClient).mockResolvedValue(GetSharedChatResponseSchema.parse(recording))

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/shared/:lang/:token', component: SharedChatView },
        { path: '/register', component: { template: '<div />' } },
      ],
    })
    await router.push('/shared/en/public-token')
    await router.isReady()

    const wrapper = mount(SharedChatView, {
      global: {
        plugins: [router],
        stubs: {
          MessageText: { template: '<p>{{ content }}</p>', props: ['content'] },
          MessageImage: { props: ['url'], template: '<img :src="url" />' },
          MessageVideo: { props: ['url'], template: '<video :src="url" />' },
          MessageAudio: { props: ['url'], template: '<audio :src="url" />' },
          MessageCode: true,
          MessageJson: true,
          BrandAttribution: true,
        },
      },
    })
    await flushPromises()

    const videos = wrapper.findAll('video')
    const audios = wrapper.findAll('audio')
    expect(videos).toHaveLength(1)
    expect(videos[0]?.attributes('src')).toBe('/api/v1/files/uploads/02/000/screen.webm')
    expect(audios).toHaveLength(1)
    expect(audios[0]?.attributes('src')).toBe('/api/v1/files/uploads/02/000/note.webm')
  })
})

describe('SharedChatView knowledge sources', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(httpClient).mockImplementation(async (endpoint: string) => {
      if (endpoint.includes('/rag/chunks/')) return passage
      return GetSharedChatResponseSchema.parse(payload)
    })
  })

  it('keeps ragSources and opens then hides the cited passage', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/shared/:lang/:token', component: SharedChatView },
        { path: '/register', component: { template: '<div />' } },
      ],
    })
    await router.push('/shared/en/public-token')
    await router.isReady()

    const wrapper = mount(SharedChatView, {
      global: {
        plugins: [router],
        stubs: {
          MessageText: { template: '<p>{{ content }}</p>', props: ['content'] },
          MessageImage: true,
          MessageVideo: true,
          MessageAudio: true,
          MessageCode: true,
          MessageJson: true,
          BrandAttribution: true,
        },
      },
    })
    await flushPromises()

    const listed = GetSharedChatResponseSchema.parse(payload)
    expect(listed.messages[0]?.ragSources?.[0]?.chunkId).toBe('chunk-1')
    expect(wrapper.get('[data-testid="knowledge-sources"]').text()).toContain('handbook.pdf')
    expect(wrapper.find('a[href="/files"]').exists()).toBe(false)

    await wrapper.get('[data-testid="knowledge-source-open"]').trigger('click')
    await flushPromises()

    const passageCall = vi
      .mocked(httpClient)
      .mock.calls.find((call) => String(call[0]).includes('/rag/chunks/'))
    expect(passageCall?.[0]).toBe('/api/v1/chats/shared/public-token/rag/chunks/chunk-1')
    expect(wrapper.get('[data-testid="knowledge-source-passage"]').text()).toContain(
      'The cited passage'
    )

    await wrapper.get('[data-testid="knowledge-source-open"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="knowledge-source-passage"]').exists()).toBe(false)
  })

  it.each(['capacitor://localhost', 'https://localhost'])(
    'points canonical and og:url at the configured service from %s',
    async (origin) => {
      vi.stubGlobal('location', {
        ...window.location,
        origin,
        href: `${origin}/shared/en/public-token`,
      })
      vi.stubGlobal('__SYNAPLAN_API_BASE_URL__', 'https://chat.example.test')

      const router = createRouter({
        history: createMemoryHistory(),
        routes: [
          { path: '/shared/:lang/:token', component: SharedChatView },
          { path: '/register', component: { template: '<div />' } },
        ],
      })
      await router.push('/shared/en/public-token')
      await router.isReady()

      mount(SharedChatView, {
        global: {
          plugins: [router],
          stubs: {
            MessageText: { template: '<p>{{ content }}</p>', props: ['content'] },
            MessageImage: true,
            MessageVideo: true,
            MessageAudio: true,
            MessageCode: true,
            MessageJson: true,
            BrandAttribution: true,
          },
        },
      })
      await flushPromises()

      const expected = 'https://chat.example.test/shared/en/public-token'
      expect(document.querySelector('link[rel="canonical"]')?.getAttribute('href')).toBe(expected)
      expect(document.querySelector('meta[property="og:url"]')?.getAttribute('content')).toBe(
        expected
      )

      vi.unstubAllGlobals()
    }
  )
})

describe('SharedChatView answer still being written', () => {
  const question = {
    id: 1,
    text: 'Which partners should we contact first?',
    direction: 'IN' as const,
    timestamp: 1_700_000_000,
  }
  const answer = {
    id: 2,
    text: 'Start with the three hosting partners.',
    direction: 'OUT' as const,
    timestamp: 1_700_000_005,
  }
  const chat = { title: 'Partner list', createdAt: '2026-12-10T22:25:16+00:00' }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(httpClient).mockReset()
    // flushPromises() waits on setImmediate, so only the poll's timers and
    // its clock are fake.
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  async function open() {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/shared/:lang/:token', component: SharedChatView },
        { path: '/register', component: { template: '<div />' } },
      ],
    })
    await router.push('/shared/en/public-token')
    await router.isReady()

    const wrapper = mount(SharedChatView, {
      global: {
        plugins: [router],
        stubs: {
          MessageText: { template: '<p>{{ content }}</p>', props: ['content'] },
          MessageImage: true,
          MessageVideo: true,
          MessageAudio: true,
          MessageCode: true,
          MessageJson: true,
          BrandAttribution: true,
        },
      },
    })
    await flushPromises()
    return wrapper
  }

  it('says the answer is on its way, then shows it without a reload', async () => {
    vi.mocked(httpClient)
      .mockResolvedValueOnce(
        GetSharedChatResponseSchema.parse({
          success: true,
          chat,
          messages: [question],
          answering: true,
        })
      )
      .mockResolvedValueOnce(
        GetSharedChatResponseSchema.parse({
          success: true,
          chat,
          messages: [question, answer],
          answering: false,
        })
      )

    const wrapper = await open()

    const pending = wrapper.find('[data-testid="shared-answer-pending"]')
    expect(pending.exists()).toBe(true)
    expect(pending.attributes('role')).toBe('status')
    expect(pending.text()).toContain('is still working on this answer')
    expect(wrapper.text()).not.toContain(answer.text)

    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_POLL_DELAYS_MS[0])
    await flushPromises()

    expect(wrapper.find('[data-testid="shared-answer-pending"]').exists()).toBe(false)
    expect(wrapper.text()).toContain(answer.text)

    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
    expect(httpClient).toHaveBeenCalledTimes(2)
  })

  it('says that an answer holds no text instead of drawing an empty card', async () => {
    vi.mocked(httpClient).mockResolvedValue(
      GetSharedChatResponseSchema.parse({
        success: true,
        chat,
        messages: [question, { ...answer, text: '' }, { ...answer, id: 3 }],
      })
    )

    const wrapper = await open()

    const notes = wrapper.findAll('[data-testid="shared-answer-empty"]')
    expect(notes).toHaveLength(1)
    expect(notes[0]?.text()).toBe('This answer has no text.')
  })

  it('reads a finished chat once and asks nothing more', async () => {
    vi.mocked(httpClient).mockResolvedValue(
      GetSharedChatResponseSchema.parse({ success: true, chat, messages: [question, answer] })
    )

    const wrapper = await open()

    expect(wrapper.find('[data-testid="shared-answer-pending"]').exists()).toBe(false)
    expect(wrapper.text()).toContain(answer.text)

    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
    expect(httpClient).toHaveBeenCalledTimes(1)
  })

  it('keeps the page and tries again when a read fails', async () => {
    vi.mocked(httpClient)
      .mockResolvedValueOnce(
        GetSharedChatResponseSchema.parse({
          success: true,
          chat,
          messages: [question],
          answering: true,
        })
      )
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce(
        GetSharedChatResponseSchema.parse({
          success: true,
          chat,
          messages: [question, answer],
          answering: false,
        })
      )

    const wrapper = await open()

    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_POLL_DELAYS_MS[0])
    await flushPromises()
    expect(wrapper.text()).toContain(question.text)
    expect(wrapper.find('[data-testid="shared-answer-pending"]').exists()).toBe(true)

    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_POLL_DELAYS_MS[1])
    await flushPromises()
    expect(wrapper.text()).toContain(answer.text)
    expect(httpClient).toHaveBeenCalledTimes(3)
  })

  it('gives up a read that hangs and asks again', async () => {
    let hungSignal: AbortSignal | null | undefined
    const hang = (_url: string, options?: RequestInit) => {
      hungSignal = options?.signal
      // Never settles and never listens to the signal: the poll must not wait on it.
      return new Promise<never>(() => {})
    }
    vi.mocked(httpClient)
      .mockResolvedValueOnce(
        GetSharedChatResponseSchema.parse({
          success: true,
          chat,
          messages: [question],
          answering: true,
        })
      )
      .mockImplementationOnce(hang as unknown as typeof httpClient)
      .mockResolvedValueOnce(
        GetSharedChatResponseSchema.parse({
          success: true,
          chat,
          messages: [question, answer],
          answering: false,
        })
      )

    const wrapper = await open()
    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_POLL_DELAYS_MS[0])
    expect(httpClient).toHaveBeenCalledTimes(2)
    expect(hungSignal?.aborted).toBe(false)

    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_READ_TIMEOUT_MS)
    expect(hungSignal?.aborted).toBe(true)
    expect(wrapper.find('[data-testid="shared-answer-pending"]').exists()).toBe(true)

    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_POLL_DELAYS_MS[1])
    await flushPromises()
    expect(httpClient).toHaveBeenCalledTimes(3)
    expect(wrapper.text()).toContain(answer.text)
    expect(wrapper.find('[data-testid="shared-answer-pending"]').exists()).toBe(false)
  })

  it('offers to check again once it stopped asking by itself', async () => {
    const writing = GetSharedChatResponseSchema.parse({
      success: true,
      chat,
      messages: [question],
      answering: true,
    })
    vi.mocked(httpClient).mockResolvedValue(writing)

    const wrapper = await open()
    await vi.advanceTimersByTimeAsync(SHARED_ANSWER_POLL_LIMIT_MS + 60_000)
    await flushPromises()

    const button = wrapper.find('[data-testid="btn-shared-answer-check-again"]')
    expect(button.exists()).toBe(true)
    expect(wrapper.text()).toContain('taking longer than usual')
    expect(wrapper.text()).not.toContain('is still working on this answer')

    const readsWhenStopped = vi.mocked(httpClient).mock.calls.length
    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
    expect(httpClient).toHaveBeenCalledTimes(readsWhenStopped)

    vi.mocked(httpClient).mockResolvedValue(
      GetSharedChatResponseSchema.parse({
        success: true,
        chat,
        messages: [question, answer],
        answering: false,
      })
    )
    await button.trigger('click')
    await flushPromises()

    expect(httpClient).toHaveBeenCalledTimes(readsWhenStopped + 1)
    expect(wrapper.text()).toContain(answer.text)
    expect(wrapper.find('[data-testid="shared-answer-pending"]').exists()).toBe(false)
  })
})
