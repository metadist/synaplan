import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import MessagePeopleFoot from '@/components/chat/together/MessagePeopleFoot.vue'
import MessagePeopleHead from '@/components/chat/together/MessagePeopleHead.vue'
import TogetherLine from '@/components/chat/together/TogetherLine.vue'
import { i18n } from '@/i18n'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'
import { ownPeople, type MessagePeople } from '@/utils/messagePeople'

const api = vi.hoisted(() => ({ members: vi.fn(), stop: vi.fn() }))
const showError = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/sharedChatApi', () => ({ fetchChatMembers: api.members }))
vi.mock('@/services/api', () => ({ chatApi: { stopStream: api.stop } }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error: showError }) }))

const ANA = 1
const BEN = 2
const GONE = 9
const person = (userId: number, name: string, role = 'member') => ({
  userId,
  name,
  initials: name.slice(0, 1),
  colorIndex: userId,
  role,
})

function message(
  role: 'user' | 'assistant',
  who: number,
  over: Partial<MessagePeople> = {}
): Message {
  return {
    id: `${role}-${who}`,
    role,
    parts: [],
    timestamp: new Date(0),
    people: { ...ownPeople(role, who, 7), ...over },
  }
}
const mounted = (component: object, one?: Message) =>
  mount(component, { props: one ? { message: one } : {}, global: { plugins: [i18n] } })

beforeEach(async () => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  useAuthStore().user = { id: ANA } as never
  useChatsStore().activeChatId = 5
  api.members.mockResolvedValue([person(ANA, 'Ana', 'owner'), person(BEN, 'Ben')])
  useSharedChatStore().opened(5, 'm1')
  await flushPromises()
})

describe('MessagePeopleHead', () => {
  it('names who wrote a message, and nobody on the own one', () => {
    expect(mounted(MessagePeopleHead, message('user', BEN)).text()).toBe('BBen')
    expect(mounted(MessagePeopleHead, message('user', ANA)).text()).toBe('')
  })

  it('says whom each answer is for, the own one included', () => {
    expect(mounted(MessagePeopleHead, message('assistant', BEN)).text()).toBe('Reply to Ben')
    expect(mounted(MessagePeopleHead, message('assistant', ANA)).text()).toBe('Reply to Ana')
  })

  it('calls an account that is gone a former member, but only once the people are known', async () => {
    const wrapper = mounted(MessagePeopleHead, message('user', GONE))
    expect(wrapper.get('[data-testid="message-author"]').text()).toBe('Former member')
    useSharedChatStore().membersLoaded = false
    await flushPromises()
    expect(wrapper.get('[data-testid="message-author"]').text()).toBe('')
  })
})

describe('after writing together was switched off', () => {
  it('names nobody and offers nothing that would be refused', () => {
    useSharedChatStore().opened(5, null)
    expect(mounted(MessagePeopleHead, message('user', BEN)).html()).toBe('<!--v-if-->')
    expect(mounted(MessagePeopleHead, message('assistant', ANA)).html()).toBe('<!--v-if-->')
    const waiting = mounted(MessagePeopleFoot, message('user', ANA, { waiting: true }))
    expect(waiting.find('button').exists()).toBe(false)
  })
})

describe('MessagePeopleFoot', () => {
  it('says nothing under an ordinary message', () => {
    expect(mounted(MessagePeopleFoot, message('user', BEN)).text()).toBe('')
    expect(mounted(MessagePeopleFoot, message('assistant', BEN)).text()).toBe('')
  })

  it('marks a waiting message for everybody and lets only its person take it back', async () => {
    const other = mounted(MessagePeopleFoot, message('user', BEN, { waiting: true }))
    expect(other.get('[role="status"]').text()).toBe('Waiting for the current answer')
    expect(other.find('button').exists()).toBe(false)

    const own = mounted(MessagePeopleFoot, message('user', ANA, { waiting: true }))
    const before = useSharedChatStore().pokes
    await own.get('[data-testid="btn-message-take-back"]').trigger('click')
    await flushPromises()
    expect(api.stop).toHaveBeenCalledWith(7, 5)
    expect(useSharedChatStore().pokes).toBe(before + 1)
  })

  it('says so when taking back fails', async () => {
    api.stop.mockRejectedValueOnce(new Error('offline'))
    const own = mounted(MessagePeopleFoot, message('user', ANA, { waiting: true }))
    await own.get('button').trigger('click')
    await flushPromises()
    expect(showError).toHaveBeenCalledWith("Couldn't cancel. Please try again.")
    expect(own.get('button').attributes('aria-disabled')).toBe('false')
  })

  it('keeps the keyboard at the message once it was taken back', async () => {
    const wrapper = mount(MessagePeopleFoot, {
      props: { message: message('user', ANA, { waiting: true }) },
      global: { plugins: [i18n] },
      attachTo: document.body,
    })
    wrapper.get('button').element.focus()
    await wrapper.setProps({ message: message('user', ANA, { stopped: true }) })
    await flushPromises()
    expect(document.activeElement).toBe(wrapper.element)
    wrapper.unmount()
  })

  it('says that a message gets no answer', () => {
    const wrapper = mounted(MessagePeopleFoot, message('user', BEN, { unanswered: true }))
    expect(wrapper.text()).toBe('This message did not get an answer.')
  })

  it('says stopped only when nothing of the answer is there', () => {
    const stopped = message('user', BEN, { stopped: true })
    expect(mounted(MessagePeopleFoot, stopped).text()).toBe('Stopped before there was an answer.')
    useHistoryStore().messages = [stopped, message('assistant', BEN)]
    expect(mounted(MessagePeopleFoot, stopped).text()).toBe('')
  })

  it('says who has to answer when the agent asked something', () => {
    const wrapper = mounted(MessagePeopleFoot, message('assistant', BEN, { asksPerson: true }))
    expect(wrapper.text()).toBe('Only Ben can answer this.')
  })
})

describe('TogetherLine', () => {
  it('names who writes here and leaves out who no longer does', async () => {
    api.members.mockResolvedValue([
      person(ANA, 'Ana', 'owner'),
      person(BEN, 'Ben'),
      person(3, 'Cem', 'former'),
    ])
    await useSharedChatStore().loadMembers()
    expect(mounted(TogetherLine).text()).toContain('Ana, Ben')
    expect(mounted(TogetherLine).text()).not.toContain('Cem')
  })

  it('only says what is not used once the reader is the last one', async () => {
    api.members.mockResolvedValue([person(ANA, 'Ana', 'owner'), person(BEN, 'Ben', 'former')])
    await useSharedChatStore().loadMembers()
    expect(mounted(TogetherLine).text()).toBe('Memories and connected apps are not used here.')
  })

  it('says how to ask the AI only while somebody else may write here', async () => {
    expect(mounted(TogetherLine).text()).toContain('Write @AI for an answer.')
    api.members.mockResolvedValue([person(ANA, 'Ana', 'owner'), person(BEN, 'Ben', 'former')])
    await useSharedChatStore().loadMembers()
    expect(mounted(TogetherLine).find('[data-testid="together-ask-ai"]').exists()).toBe(false)
  })

  it('counts the people who do not fit', async () => {
    api.members.mockResolvedValue(['A', 'B', 'C', 'D', 'E', 'F'].map((n, i) => person(i + 1, n)))
    await useSharedChatStore().loadMembers()
    expect(mounted(TogetherLine).text()).toContain('A, B, C, D and 2 more')
  })

  it('is not there in an ordinary chat', () => {
    useSharedChatStore().opened(5, null)
    expect(mounted(TogetherLine).text()).toBe('')
  })
})
