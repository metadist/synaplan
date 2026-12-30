import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import FileMentionPalette from '@/components/FileMentionPalette.vue'
import ReplyToAnswer from '@/components/chat/together/ReplyToAnswer.vue'
import { useMentionTargets } from '@/composables/useMentionTargets'
import { i18n } from '@/i18n'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import type { Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'

const api = vi.hoisted(() => ({ members: vi.fn(), files: vi.fn() }))
vi.mock('@/services/api/sharedChatApi', () => ({ fetchChatMembers: api.members }))
vi.mock('@/services/filesService', () => ({ default: { listFiles: api.files } }))
vi.mock('vue-i18n', async (original) => ({
  ...(await original<typeof import('vue-i18n')>()),
  useI18n: () => i18n.global,
}))

const person = (userId: number, name: string, role = 'member') => ({
  userId,
  name,
  initials: name.slice(0, 1),
  colorIndex: userId,
  role,
})
const TARGET = '[data-testid="item-mention-target"]'

async function palette(query = '') {
  const wrapper = mount(FileMentionPalette, {
    props: { visible: false, query },
    global: { plugins: [i18n], stubs: { Transition: false, Icon: true } },
  })
  await wrapper.setProps({ visible: true })
  await flushPromises()
  const press = async (key: string) => {
    wrapper.vm.handleKeyDown(new KeyboardEvent('keydown', { key }))
    await flushPromises()
  }
  return { wrapper, press }
}

beforeEach(async () => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  useAuthStore().user = { id: 1 } as never
  useChatsStore().activeChatId = 5
  api.members.mockResolvedValue([
    person(1, 'Ana', 'owner'),
    person(2, 'Ben Smith'),
    person(3, 'Cem', 'former'),
  ])
  api.files.mockResolvedValue({
    files: [{ id: 9, filename: 'offer.pdf', file_type: 'pdf', file_size: 10, status: 'processed' }],
  })
  useSharedChatStore().opened(5, 'm1')
  await flushPromises()
})

describe('the list an "@" opens', () => {
  it('has the AI, the other people and the files, in this order and as one list', async () => {
    const { wrapper, press } = await palette()
    const rows = wrapper.findAll('[role="option"]').map((row) => row.text())
    expect(rows).toHaveLength(3)
    expect(rows[0]).toContain('@AI')
    expect(rows[1]).toContain('@Ben Smith')
    expect(rows[2]).toContain('offer.pdf')
    const spoken = () => wrapper.get('[role="status"]').text()
    expect(spoken()).toBe('@AI, Answers this message')

    await press('ArrowDown')
    expect(spoken()).toBe('@Ben Smith, Writes in this chat')
    await press('Enter')
    expect(wrapper.emitted('mention')).toEqual([['Ben Smith']])
    await press('ArrowDown')
    await press('ArrowDown')
    await press('Tab')
    expect(wrapper.emitted('select')?.[0]).toMatchObject([{ id: 9 }])
  })

  it('is not steered by a mouse that only rests where the list opens', async () => {
    const { wrapper, press } = await palette()
    const ben = wrapper.findAll(TARGET)[1]
    await ben.trigger('mouseenter')
    await press('Enter')
    await ben.trigger('mousemove')
    await press('Enter')
    expect(wrapper.emitted('mention')).toEqual([['AI'], ['Ben Smith']])
  })

  it('finds people by any part of their name and the AI by any of its names', async () => {
    const { wrapper } = await palette('smi')
    expect(wrapper.findAll(TARGET).map((row) => row.text())).toEqual([
      expect.stringContaining('@Ben Smith'),
    ])
    await wrapper.setProps({ query: 'k' })
    expect(wrapper.findAll(TARGET).map((row) => row.text())).toEqual([
      expect.stringContaining('@AI'),
    ])
  })

  it('closes on Enter when nothing fits, so the message can go out', async () => {
    const { wrapper, press } = await palette('nobody')
    await press('Enter')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('stays the list of files where nobody else may write', async () => {
    useSharedChatStore().opened(5, null)
    const { wrapper, press } = await palette()
    expect(wrapper.findAll(TARGET)).toHaveLength(0)
    expect(wrapper.text()).toContain('offer.pdf')
    await wrapper.setProps({ query: 'nobody' })
    await press('Enter')
    expect(wrapper.emitted('close')).toBeUndefined()
  })
})

describe('mentionQuery', () => {
  it('has nothing left to pick once the AI is named, but only where people write', () => {
    const { mentionQuery } = useMentionTargets()
    expect(mentionQuery('Hey @AI')).toBeNull()
    expect(mentionQuery('Hey @Be')).toBe('Be')
    useSharedChatStore().opened(5, null)
    expect(mentionQuery('Hey @AI')).toBe('AI')
  })

  it('goes on looking for a person whose first name is a name of the AI', async () => {
    api.members.mockResolvedValue([person(1, 'Ana', 'owner'), person(2, 'Ki Nguyen')])
    await useSharedChatStore().loadMembers()
    const { mentionQuery, targetsFor } = useMentionTargets()
    expect(mentionQuery('Hey @ki')).toBe('ki')
    expect(targetsFor('ki').map((target) => target.handle)).toEqual(['AI', 'Ki Nguyen'])
    expect(mentionQuery('Hey @AI')).toBeNull()
  })
})

describe('askingAi', () => {
  it('names the AI in a text that is written for it, only where people write', () => {
    const { askingAi } = useMentionTargets()
    expect(askingAi('Sum this up')).toBe('@AI Sum this up')
    expect(askingAi('@ki sum this up')).toBe('@ki sum this up')
    expect(askingAi('/pic a cat')).toBe('/pic a cat')
    useSharedChatStore().opened(5, null)
    expect(askingAi('Sum this up')).toBe('Sum this up')
  })
})

describe('ReplyToAnswer', () => {
  const answer = (over: Partial<Message> = {}): Message => ({
    id: 'a',
    role: 'assistant',
    parts: [],
    timestamp: new Date(0),
    backendMessageId: 12,
    ...over,
  })
  const button = (message: Message, canWrite = true) =>
    mount(ReplyToAnswer, { props: { message, canWrite }, global: { plugins: [i18n] } }).find(
      'button'
    )

  it('is under a finished answer while somebody else may write', () => {
    expect(button(answer()).text()).toBe('Reply')
    expect(button(answer({ role: 'user' })).exists()).toBe(false)
    expect(button(answer({ isStreaming: true })).exists()).toBe(false)
    expect(button(answer({ backendMessageId: undefined })).exists()).toBe(false)
    expect(button(answer(), false).exists()).toBe(false)
  })

  it('is not there for the last person who writes', async () => {
    api.members.mockResolvedValue([person(1, 'Ana', 'owner'), person(2, 'Ben', 'former')])
    await useSharedChatStore().loadMembers()
    expect(button(answer()).exists()).toBe(false)
  })
})
