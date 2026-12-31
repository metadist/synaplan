import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { computed, defineComponent, ref } from 'vue'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import ProjectChatPane from '@/components/projects/ProjectChatPane.vue'
import ProjectChatSwitcher from '@/components/projects/ProjectChatSwitcher.vue'
import { useComposerDrafts } from '@/composables/useComposerDrafts'
import { useInputPersistence } from '@/composables/useInputPersistence'
import { newChatOpening } from '@/composables/useNewChatOpening'
import { projectsApi, type ProjectChatItem, type ProjectItem } from '@/services/api/projectsApi'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore, type Chat } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'

const notifyError = vi.hoisted(() => vi.fn())
const notifyInfo = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    error: notifyError,
    warning: vi.fn(),
    success: vi.fn(),
    info: notifyInfo,
  }),
}))
vi.mock('@/composables/useChatBoot', () => ({
  subscribeChatRealtime: vi.fn(),
  loadBadgesInBackground: vi.fn(),
}))
vi.mock('@/services/authService', () => ({ authService: { isAuthenticated: () => true } }))
// Sharing is on, and whose a chat is stays unanswered: the composer goes away
// for a chat that has to be asked about.
vi.mock('@/composables/useIamFeature', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/composables/useIamFeature')>()),
  isIamSharingEnabled: () => true,
}))
vi.mock('@/services/api/httpClient', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/httpClient')>()
  const asksForChat = (url: string) => /\/api\/v1\/chats\/\d+$/.test(url)
  return {
    ...actual,
    httpClient: vi.fn(async (url: string) =>
      asksForChat(url) ? new Promise(() => undefined) : {}
    ),
  }
})
const readMessages = vi.hoisted(() => vi.fn())
vi.mock('@/services/api', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api')>()),
  chatApi: { getChatMessages: readMessages },
}))

const PROJECT = '11111111-1111-1111-1111-111111111111'
const BEFORE = 9
const OTHER = 4
const NEW = 31

const row = (id: number, updatedAt: string) =>
  ({ id, title: `Chat ${id}`, updatedAt }) as ProjectChatItem
/** A chat of the person's own list. One made after the page start is not in it. */
const listed = (id: number) => ({ id, title: `Chat ${id}`, messageCount: 1 }) as Chat

/** A promise the test settles when it wants the server to answer. */
function later<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason: Error) => void
  const promise = new Promise<T>((done, fail) => {
    resolve = done
    reject = fail
  })
  return { promise, resolve, reject }
}

/** Stands for the composer: it keeps its text per chat with the real one's rules. */
const Composer = defineComponent({
  name: 'ChatInput',
  props: { isStreaming: Boolean, sendLocked: Boolean, chatHandover: Boolean },
  setup(props) {
    const text = ref('')
    const chats = useChatsStore()
    useComposerDrafts(
      { text, files: ref([]), pastedBlocks: ref([]) },
      {
        chatId: computed(() => chats.activeChatId),
        disabled: ref(false),
        held: computed(() => props.chatHandover),
      }
    )
    return { text }
  },
  template: '<textarea v-model="text" />',
})

describe('New chat on a project page', () => {
  let router: Router
  let wrapper: VueWrapper
  let made: ReturnType<typeof later<ProjectChatItem>>
  const create = vi.spyOn(projectsApi, 'createChat')
  const list = vi.spyOn(projectsApi, 'listChats')

  const switcher = () => wrapper.getComponent(ProjectChatSwitcher)
  const composer = () => wrapper.getComponent(Composer)
  const field = () => composer().get('textarea')
  const draftOf = (chatId: number) => useInputPersistence('chat').loadInput(chatId)
  const chatOnScreen = () => ({
    chat: useChatsStore().activeChatId,
    messages: useHistoryStore().messages.length,
    address: router.currentRoute.value.query.chat,
  })
  /** What the page shows: the wait for a new chat, or a chat a person can write in. */
  const waiting = () => ({
    sign: wrapper.find('[data-testid="text-project-chat-creating"]').exists(),
    messagesHidden: wrapper.get('[data-testid="section-messages"]').classes().includes('invisible'),
    title: switcher().props('activeId') === null,
    sendLocked: composer().props('sendLocked'),
    handover: composer().props('chatHandover'),
  })
  const WAITS = {
    sign: true,
    messagesHidden: true,
    title: true,
    sendLocked: true,
    handover: true,
  }
  const READY = {
    sign: false,
    messagesHidden: false,
    title: false,
    sendLocked: false,
    handover: false,
  }

  async function press(): Promise<void> {
    switcher().vm.$emit('new')
    await flushPromises()
  }

  async function pick(chatId: number): Promise<void> {
    switcher().vm.$emit('pick', chatId)
    await flushPromises()
  }

  async function openMessage(chatId: number, messageId: number): Promise<void> {
    void (wrapper.vm as unknown as InstanceType<typeof ProjectChatPane>).openMessage(
      chatId,
      messageId
    )
    await flushPromises()
  }

  async function answer(): Promise<void> {
    made.resolve(row(NEW, '2026-12-21T08:00:00Z'))
    await flushPromises()
  }

  async function openPage(): Promise<void> {
    router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/projects/:id', component: ProjectChatPane }],
    })
    await router.push(`/projects/${PROJECT}?chat=${BEFORE}`)
    wrapper = shallowMount(ProjectChatPane, {
      props: { projectId: PROJECT },
      global: {
        plugins: [router],
        stubs: { ChatArea: false, ChatComposerDock: false, ChatInput: Composer },
      },
    })
    await flushPromises()
  }

  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    useAuthStore().user = { id: 7, level: 'PRO' } as ReturnType<typeof useAuthStore>['user']
    useChatsStore().chats = [listed(BEFORE), listed(OTHER)]
    vi.spyOn(useChatsStore(), 'loadChats').mockResolvedValue(undefined as never)
    vi.spyOn(useAiConfigStore(), 'loadModels').mockResolvedValue(undefined as never)
    vi.spyOn(useAiConfigStore(), 'loadDefaults').mockResolvedValue(undefined as never)
    notifyError.mockReset()
    notifyInfo.mockReset()
    made = later<ProjectChatItem>()
    create.mockReset().mockImplementation(() => made.promise)
    list
      .mockReset()
      .mockImplementation(async () => [
        row(BEFORE, '2026-12-20T08:00:00Z'),
        row(OTHER, '2026-12-10T08:00:00Z'),
      ])
    // Each chat holds a message. The new one is never answered for: nothing waits for that.
    readMessages.mockReset().mockImplementation((chatId: number) =>
      chatId === NEW
        ? new Promise(() => undefined)
        : Promise.resolve({
            success: true,
            messages: [{ id: chatId * 100, direction: 'IN', text: `Said in ${chatId}` }],
          })
    )
  })

  it('says at once that the chat is being made, and shows it empty once it is', async () => {
    await openPage()
    expect(chatOnScreen()).toEqual({ chat: BEFORE, messages: 1, address: String(BEFORE) })
    expect(waiting()).toEqual(READY)

    await press()
    expect(create).toHaveBeenCalledExactlyOnceWith(PROJECT, undefined)
    expect(waiting()).toEqual(WAITS)
    expect(wrapper.get('[role="status"]').text()).toBe('Creating the new chat …')

    await answer()
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: NEW, messages: 0, address: String(NEW) })
    expect(switcher().props('activeId')).toBe(NEW)
  })

  it('keeps what is typed meanwhile for the new chat', async () => {
    await openPage()
    await field().setValue('Half a question')
    await press()
    expect(field().element.value).toBe('')

    await field().setValue('For the new chat')
    await answer()

    expect(field().element.value).toBe('For the new chat')
    expect(draftOf(NEW)).toBe('For the new chat')
    expect(draftOf(BEFORE)).toBe('Half a question')
  })

  it('makes one chat, however often it is pressed', async () => {
    await openPage()
    await press()
    await press()
    await press()
    await answer()

    expect(create).toHaveBeenCalledOnce()
    expect(chatOnScreen().chat).toBe(NEW)
  })

  it('brings back the chat before, and says so, when the server makes none', async () => {
    await openPage()
    await field().setValue('Half a question')
    await press()
    made.reject(new Error('offline'))
    await flushPromises()

    expect(notifyError).toHaveBeenCalledExactlyOnceWith('The chat could not be created.')
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: BEFORE, messages: 1, address: String(BEFORE) })
    expect(field().element.value).toBe('Half a question')

    made = later<ProjectChatItem>()
    await press()
    await answer()
    expect(chatOnScreen().chat).toBe(NEW)
  })

  it('leaves a chat on screen that was picked meanwhile, ready to write in', async () => {
    await openPage()
    await field().setValue('Half a question')
    await press()
    await field().setValue('For the new chat')
    await pick(OTHER)

    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: OTHER, messages: 1, address: String(OTHER) })
    // What was typed goes along with the person, not to the chat before.
    expect(field().element.value).toBe('For the new chat')
    expect(draftOf(BEFORE)).toBe('Half a question')

    await answer()
    expect(chatOnScreen()).toEqual({ chat: OTHER, messages: 1, address: String(OTHER) })
    expect(useProjectChatsStore().chatsOf(PROJECT)[0].id).toBe(NEW)
  })

  it('goes back to the chat before when that one is picked', async () => {
    await openPage()
    await field().setValue('Half a question')
    await press()
    await pick(BEFORE)
    expect(waiting()).toEqual(READY)
    expect(field().element.value).toBe('Half a question')

    await answer()
    expect(chatOnScreen()).toEqual({ chat: BEFORE, messages: 1, address: String(BEFORE) })
  })

  it('waits for the same chat when it is pressed again after a pick', async () => {
    await openPage()
    await press()
    await pick(OTHER)
    await press()
    expect(waiting()).toEqual(WAITS)

    await answer()
    expect(create).toHaveBeenCalledOnce()
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: NEW, messages: 0, address: String(NEW) })
  })

  it('gives way to a message that is opened meanwhile', async () => {
    await openPage()
    await field().setValue('Half a question')
    await press()
    await field().setValue('For the new chat')
    await openMessage(OTHER, OTHER * 100)

    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: OTHER, messages: 1, address: String(OTHER) })
    expect(field().element.value).toBe('For the new chat')
    expect(draftOf(BEFORE)).toBe('Half a question')

    await answer()
    expect(chatOnScreen().chat).toBe(OTHER)
  })

  it('stays with the new chat when it is pressed while a message is being looked for', async () => {
    const found = later<unknown>()
    await openPage()
    await press()
    readMessages.mockImplementation(() => found.promise)
    await openMessage(OTHER, OTHER * 100)
    // The composer is free once that message's chat is there, not before.
    expect(waiting()).toEqual({ ...READY, sendLocked: true, handover: true })
    await press()
    found.resolve({ success: true, messages: [] })
    await flushPromises()
    expect(waiting()).toEqual(WAITS)

    await answer()
    expect(create).toHaveBeenCalledOnce()
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen().chat).toBe(NEW)
  })

  it('says the wait in a status line that is on the page before', async () => {
    await openPage()
    const line = wrapper.get('[data-testid="section-chat-area"] [role="status"]')
    expect(line.text()).toBe('')

    await press()
    expect(line.text()).toBe('Creating the new chat …')
  })

  it('lets go of everything when the page is left', async () => {
    await openPage()
    const moveTo = vi.spyOn(router, 'replace')
    await press()
    wrapper.unmount()
    await flushPromises()
    expect(newChatOpening.value).toBe(false)

    await answer()
    expect(useChatsStore().activeChatId).toBe(BEFORE)
    expect(moveTo).not.toHaveBeenCalled()
  })

  it('says nothing about a chat the server could not make once the page is left', async () => {
    await openPage()
    await press()
    wrapper.unmount()
    made.reject(new Error('offline'))
    await flushPromises()

    expect(notifyError).not.toHaveBeenCalled()
    expect(newChatOpening.value).toBe(false)
  })

  it('comes after the chat the page start opens', async () => {
    const chats = later<ProjectChatItem[]>()
    list.mockImplementation(() => chats.promise)
    await openPage()
    await openMessage(OTHER, OTHER * 100)
    await press()
    expect(wrapper.get('[role="status"]').text()).toBe('Creating the new chat …')
    expect(create).not.toHaveBeenCalled()

    chats.resolve([row(BEFORE, '2026-12-20T08:00:00Z')])
    await flushPromises()
    expect(create).toHaveBeenCalledOnce()
    expect(waiting()).toEqual(WAITS)

    await answer()
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: NEW, messages: 0, address: String(NEW) })
  })

  it('takes the first chat of a project for the new one when pressed while the page starts', async () => {
    const chats = later<ProjectChatItem[]>()
    list.mockImplementation(() => chats.promise)
    readMessages.mockImplementation(async () => ({ success: true, messages: [] }))
    await openPage()
    await press()
    expect(wrapper.get('[role="status"]').text()).toBe('Creating the new chat …')

    // The project has no chat: the page start makes its first one.
    chats.resolve([])
    await answer()

    expect(create).toHaveBeenCalledOnce()
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: NEW, messages: 0, address: String(NEW) })
    expect(newChatOpening.value).toBe(false)
  })

  it('tries a page start that failed again, then makes the chat', async () => {
    const failed = () => wrapper.find('[data-testid="text-project-chat-failed"]').exists()
    list.mockRejectedValueOnce(new Error('offline'))
    await openPage()
    expect(failed()).toBe(true)

    await press()
    expect(failed()).toBe(false)
    expect(create).toHaveBeenCalledOnce()
    expect(waiting()).toEqual(WAITS)

    await answer()
    expect(waiting()).toEqual(READY)
    expect(chatOnScreen()).toEqual({ chat: NEW, messages: 0, address: String(NEW) })
  })

  it('says so and makes no chat when the page start fails again', async () => {
    list.mockRejectedValue(new Error('offline'))
    await openPage()
    await press()

    expect(create).not.toHaveBeenCalled()
    expect(notifyError).toHaveBeenCalledExactlyOnceWith('The chat could not be created.')
    expect(wrapper.find('[data-testid="text-project-chat-failed"]').exists()).toBe(true)
    expect(newChatOpening.value).toBe(false)
  })

  it('goes to another chat of this project when the one on screen is closed to the person', async () => {
    await openPage()
    list.mockImplementation(async () => [row(OTHER, '2026-12-10T08:00:00Z')])

    useChatsStore().activeChatId = null
    useProjectChatsStore().drop(BEFORE)
    await flushPromises()

    expect(chatOnScreen()).toEqual({ chat: OTHER, messages: 1, address: String(OTHER) })
    expect(waiting()).toEqual(READY)
  })

  it('does not open the closed chat again when the list still names it', async () => {
    await openPage()
    list.mockImplementation(async () => [
      row(BEFORE, '2026-12-20T08:00:00Z'),
      row(OTHER, '2026-12-10T08:00:00Z'),
    ])
    useChatsStore().activeChatId = null
    useProjectChatsStore().drop(BEFORE)
    await flushPromises()

    expect(chatOnScreen()).toEqual({ chat: OTHER, messages: 1, address: String(OTHER) })
  })

  it('goes to another chat too when the list of the project lost the closed one first', async () => {
    await openPage()
    list.mockImplementation(async () => [row(OTHER, '2026-12-10T08:00:00Z')])
    await useProjectChatsStore().refresh(PROJECT)
    useChatsStore().activeChatId = null
    useProjectChatsStore().drop(BEFORE)
    await flushPromises()

    expect(chatOnScreen()).toEqual({ chat: OTHER, messages: 1, address: String(OTHER) })
  })

  it('takes what was typed along to it, and to no other chat', async () => {
    await openPage()
    list.mockImplementation(async () => [row(OTHER, '2026-12-10T08:00:00Z')])
    await field().setValue('half a sentence')
    useChatsStore().activeChatId = null
    useProjectChatsStore().drop(BEFORE)
    await flushPromises()

    expect(field().element.value).toBe('half a sentence')
    expect(draftOf(BEFORE)).toBeNull()
    expect(useInputPersistence('chat').loadInput(null)).toBeNull()
  })

  it.each([
    ['another chat without unsent text', 5],
    ['a new chat when each holds unsent text', NEW],
  ])('leaves a chat its own unsent text and goes to %s', async (_name, goesTo) => {
    useInputPersistence('chat').saveInput('of its own', OTHER)
    await openPage()
    const others = [row(OTHER, '2026-12-10T08:00:00Z')]
    if (goesTo !== NEW) {
      others.push(row(goesTo, '2026-12-01T08:00:00Z'))
      useChatsStore().chats.push(listed(goesTo))
    }
    list.mockImplementation(async () => others)
    readMessages.mockImplementation(async (chatId: number) => ({
      success: true,
      messages: [{ id: chatId * 100, direction: 'IN', text: `Said in ${chatId}` }],
    }))
    await field().setValue('half a sentence')
    useChatsStore().activeChatId = null
    useProjectChatsStore().drop(BEFORE)
    await flushPromises()
    await answer()

    expect(chatOnScreen()).toMatchObject({ chat: goesTo, address: String(goesTo) })
    expect(field().element.value).toBe('half a sentence')
    expect(draftOf(BEFORE)).toBeNull()
    expect(draftOf(OTHER)).toBe('of its own')
  })

  it('opens the next chat with its own unsent text when nothing was typed', async () => {
    useInputPersistence('chat').saveInput('of its own', OTHER)
    await openPage()
    list.mockImplementation(async () => [row(OTHER, '2026-12-10T08:00:00Z')])
    useChatsStore().activeChatId = null
    useProjectChatsStore().drop(BEFORE)
    await flushPromises()

    expect(chatOnScreen().chat).toBe(OTHER)
    expect(field().element.value).toBe('of its own')
    expect(create).not.toHaveBeenCalled()
  })

  it('stays with the chat on screen when another one is closed to the person', async () => {
    await openPage()
    const before = chatOnScreen()

    useProjectChatsStore().drop(OTHER)
    await flushPromises()

    expect(chatOnScreen()).toEqual(before)
  })

  it.each([
    ['a shared project', true, 1, String(OTHER)],
    ['a project of one person', false, 0, String(BEFORE)],
  ])('says in %s when a link leads to another chat', async (_name, shared, times, address) => {
    vi.spyOn(useProjectsStore(), 'projectById').mockReturnValue({
      id: PROJECT,
      role: 'owner',
      shared,
      sharing: true,
    } as ProjectItem)
    list.mockImplementation(async () => [row(OTHER, '2026-12-10T08:00:00Z')])
    await openPage()

    expect(chatOnScreen()).toMatchObject({ chat: OTHER, address })
    expect(notifyInfo).toHaveBeenCalledTimes(times)
  })
})
