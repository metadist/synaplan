import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, type Component, type SetupContext } from 'vue'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessageList from '@/components/chat/ChatMessageList.vue'
import { useAuthStore } from '@/stores/auth'
import type { Message } from '@/stores/history'
import { ownPeople } from '@/utils/messagePeople'
import { createTimelineState } from '@/utils/processingTimeline'

const mediaJobs = vi.hoisted(() => ({ cancel: vi.fn() }))
vi.mock('@/stores/mediaJobs', () => ({ useMediaJobsStore: () => mediaJobs }))
const history = vi.hoisted(() => ({ messages: [] as { id: string }[] }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/usageTaximeter', () => ({ useUsageTaximeterStore: () => ({ active: false }) }))
vi.mock('@/composables/useApprovalsFeature', () => ({ isApprovalsEnabled: () => true }))

const runView = vi.hoisted(() => ({ stepsOnlyIds: new Set<string>() }))
vi.mock('@/composables/useChatRunView', () => ({
  useChatRunView: () => ({
    answerParts: (message: { parts: unknown[] }) => message.parts,
    stepsOnly: (message: { id: string }) => runView.stepsOnlyIds.has(message.id),
    owns: () => false,
  }),
}))

const stub = (name: string): Component => ({
  name,
  inheritAttrs: false,
  render: () => h('div', { 'data-stub': name }),
})

/** Renders the approvals slot so the cards inside it can be found. */
const ChatMessageStub: Component = {
  name: 'ChatMessage',
  inheritAttrs: false,
  setup(_: unknown, { slots }: SetupContext) {
    return () => h('div', { 'data-stub': 'ChatMessage' }, slots.approvals?.())
  },
}

function message(id: string, role: Message['role'], over: Partial<Message> = {}): Message {
  return { id, role, parts: [], timestamp: new Date(0), ...over } as Message
}

const question = message('local-0', 'user')
const answer = message('local-1', 'assistant', { backendMessageId: 42 })

function mountList(props: Record<string, unknown> = {}) {
  return mount(ChatMessageList, {
    props: {
      groups: [{ label: 'Today', messages: [question, answer] }],
      liveRows: null,
      approvals: new Map(),
      runChatId: 7,
      processingStatus: '',
      processingMetadata: {},
      processingTimeline: createTimelineState(),
      isGuestMode: false,
      canRewrite: true,
      callActive: false,
      foreignMemory: false,
      busy: false,
      ...props,
    },
    global: {
      stubs: {
        ChatMessage: ChatMessageStub,
        ApprovalCard: stub('ApprovalCard'),
        RunSteps: stub('RunSteps'),
        RunKeepGoing: stub('RunKeepGoing'),
        RunStoppedRow: stub('RunStoppedRow'),
        ProjectBoardLine: stub('ProjectBoardLine'),
        ProjectFullNotice: stub('ProjectFullNotice'),
      },
    },
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
  mediaJobs.cancel.mockReset()
  runView.stepsOnlyIds = new Set()
  history.messages = []
})

describe('ChatMessageList', () => {
  it('shows each day label and one row per message', () => {
    const wrapper = mountList()

    expect(wrapper.find('[data-testid="item-message-group"]').text()).toBe('Today')
    expect(wrapper.findAllComponents({ name: 'ChatMessage' })).toHaveLength(2)
    expect(wrapper.findAllComponents({ name: 'RunKeepGoing' })).toHaveLength(1)
  })

  it('announces an answer nobody asked for only once the server writes one', async () => {
    const people = { ...ownPeople('assistant', 1, 9), unasked: true }
    const coming = message('local-2', 'assistant', { people, isStreaming: true })
    const wrapper = mountList({ groups: [{ label: 'Today', messages: [question, coming] }] })
    const row = () => wrapper.findAllComponents({ name: 'ChatMessage' })[1].element.parentElement

    await wrapper.setProps({ processingStatus: 'started' })
    expect(row()?.classList.contains('hidden')).toBe(true)

    await wrapper.setProps({ processingStatus: 'classifying' })
    expect(row()?.classList.contains('hidden')).toBe(false)
  })

  it('hands each action of a row up with the message it came from', () => {
    const wrapper = mountList()
    const row = wrapper.findAllComponents({ name: 'ChatMessage' })[1]

    row.vm.$emit('continue')
    row.vm.$emit('look-deeper')
    row.vm.$emit('edit-message', 'new text')
    row.vm.$emit('retry', 'again please')
    row.vm.$emit('ask-user', { nodeId: 'n1', answer: 'yes', skip: false })
    row.vm.$emit('again', 42, 3)
    row.vm.$emit('false-positive', 'quoted', 42)

    expect(wrapper.emitted('continue')).toEqual([[answer]])
    expect(wrapper.emitted('look-deeper')).toEqual([[answer]])
    expect(wrapper.emitted('edit-message')).toEqual([[answer, 'new text']])
    expect(wrapper.emitted('retry')).toEqual([[answer, 'again please']])
    expect(wrapper.emitted('ask-user')).toEqual([
      [answer, { nodeId: 'n1', answer: 'yes', skip: false }],
    ])
    expect(wrapper.emitted('again')).toEqual([[42, 3]])
    expect(wrapper.emitted('false-positive')).toEqual([['quoted', 42]])
  })

  it('cancels a media job itself', () => {
    const wrapper = mountList()

    wrapper.findAllComponents({ name: 'ChatMessage' })[1].vm.$emit('media-job-cancel', 'job-1')

    expect(mediaJobs.cancel).toHaveBeenCalledWith('job-1')
  })

  it('pauses rewriting while a call runs', () => {
    const wrapper = mountList({ callActive: true })
    const row = wrapper.findAllComponents({ name: 'ChatMessage' })[0]

    expect(row.vm.$attrs['can-rewrite']).toBe(false)
    expect(row.vm.$attrs['call-paused']).toBe(true)
  })

  it('offers Continue under a cut-off answer only while no turn runs', () => {
    const cut = message('local-2', 'assistant', { backendMessageId: 43, truncated: true })
    const groups = [{ label: 'Today', messages: [cut] }]
    history.messages = [cut]
    const row = (busy: boolean) =>
      mountList({ groups, busy }).findAllComponents({ name: 'ChatMessage' })[0]

    expect(row(false).vm.$attrs.truncated).toBe(true)
    expect(row(true).vm.$attrs.truncated).toBe(false)
  })

  it('offers Continue under the last answer only, and never to a guest', () => {
    const cut = message('local-2', 'assistant', { backendMessageId: 43, truncated: true })
    const groups = [{ label: 'Today', messages: [cut] }]
    const offered = (props: Record<string, unknown> = {}) =>
      mountList({ groups, ...props }).findAllComponents({ name: 'ChatMessage' })[0].vm.$attrs
        .truncated

    history.messages = [cut, message('local-3', 'user')]
    expect(offered()).toBe(false)

    history.messages = [question, cut]
    expect(offered()).toBe(true)
    expect(offered({ isGuestMode: true })).toBe(false)
  })

  it('hides the rows outside the live call on a phone', () => {
    const wrapper = mountList({ liveRows: new Set([answer.id]) })
    const rows = wrapper.findAll('[data-testid="item-message-group"] ~ div')

    expect(wrapper.find('[data-testid="item-message-group"]').classes()).toContain('max-md:hidden')
    expect(rows[0].classes()).toContain('max-md:hidden')
    expect(rows[1].classes()).toContain('contents')
  })

  it('shows a stopped run as its row unless an approval waits in it', () => {
    runView.stepsOnlyIds = new Set([answer.id])
    expect(mountList().findAllComponents({ name: 'RunStoppedRow' })).toHaveLength(1)

    const approval = { id: 9, canAlwaysAllow: false }
    const wrapper = mountList({ approvals: new Map([[answer.id, [approval]]]) })

    expect(wrapper.findAllComponents({ name: 'RunStoppedRow' })).toHaveLength(0)
    const card = wrapper.findComponent({ name: 'ApprovalCard' })
    card.vm.$emit('rejected', 9, 'not now')
    expect(wrapper.emitted('approval-rejected')).toEqual([[9, 'not now']])
  })

  describe('in a chat several people write in', () => {
    const ANA = 1
    const BEN = 2
    const theirs = [
      message('b-1', 'user', { people: ownPeople('user', BEN, 8) }),
      message('b-2', 'assistant', { people: ownPeople('assistant', BEN, 8), truncated: true }),
    ]
    const own = [
      message('a-1', 'user', { people: ownPeople('user', ANA, 7) }),
      message('a-2', 'assistant', { people: ownPeople('assistant', ANA, 7), truncated: true }),
    ]
    const rowsOf = (messages: Message[]) => {
      useAuthStore().user = { id: ANA } as never
      history.messages = messages
      return mountList({
        groups: [{ label: 'Today', messages }],
        processingStatus: 'thinking',
      }).findAllComponents({ name: 'ChatMessage' })
    }

    it('offers the actions of a turn to its own person only', () => {
      const rows = rowsOf([...own, ...theirs]).map((row) => row.vm.$attrs)
      expect(rows.map((attrs) => attrs['can-rewrite'])).toEqual([true, true, false, false])
      expect(rows.map((attrs) => attrs['foreign-memory'])).toEqual([false, false, true, true])
      expect(rows.map((attrs) => attrs['from-other'])).toEqual([false, false, true, false])
    })

    it('offers Continue under the own answer only', () => {
      expect(rowsOf([...own, ...theirs])[3].vm.$attrs['truncated']).toBe(false)
      expect(rowsOf([...theirs, ...own])[3].vm.$attrs['truncated']).toBe(true)
    })

    it('shows the status line of this page on the own answer only', () => {
      const live = [...own, ...theirs].map((one) => ({ ...one, isStreaming: true }))
      const rows = rowsOf(live).map((row) => row.vm.$attrs)
      expect(rows[1]['processing-status']).toBe('thinking')
      expect(rows[3]['processing-status']).toBeUndefined()
    })
  })
})
