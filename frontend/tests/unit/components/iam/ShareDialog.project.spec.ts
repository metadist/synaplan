import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ShareDialog from '@/components/iam/ShareDialog.vue'
import { i18n } from '@/i18n'
import { iamApi } from '@/services/api/iamApi'

const shareMyChats = vi.hoisted(() => vi.fn())
const confirm = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/projectsApi', () => ({ projectsApi: { shareMyChats } }))
vi.mock('@/services/api/iamApi', () => ({
  iamApi: {
    listShares: vi.fn(),
    searchSubjects: vi.fn(),
    grantShare: vi.fn(),
    revokeShare: vi.fn(),
  },
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: vi.fn(), success: vi.fn() }),
}))

const BEN = { type: 'user', id: 2, name: 'Ben', pinned: false }
const share = {
  id: 9,
  kind: 'project',
  resourceId: 'p1',
  subjectType: 'user',
  subjectId: 2,
  permission: 'edit',
  name: 'Ben',
}

async function open(shares: unknown[] = [], offersChats = true) {
  vi.mocked(iamApi.listShares).mockResolvedValue({ shares, shareBlocked: false } as never)
  const wrapper = mount(ShareDialog, {
    props: {
      isOpen: true,
      kind: 'project',
      resourceId: 'p1',
      resourceName: 'Kitchen',
      offersChats,
    },
    global: { plugins: [i18n], stubs: { Teleport: true, Transition: false } },
  })
  await new Promise((resolve) => setTimeout(resolve, 260))
  await flushPromises()
  return wrapper
}
type Dialog = Awaited<ReturnType<typeof open>>
const TICK = '[data-testid="input-project-invite-chats"]'

async function invite(wrapper: Dialog): Promise<void> {
  vi.mocked(iamApi.listShares).mockResolvedValue({ shares: [share], shareBlocked: false } as never)
  wrapper.findComponent({ name: 'SubjectPicker' }).vm.$emit('update:modelValue', BEN)
  await flushPromises()
  await wrapper.get('[data-testid="btn-iam-share-confirm"]').trigger('click')
  await flushPromises()
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  confirm.mockResolvedValue(true)
  shareMyChats.mockResolvedValue(2)
  vi.mocked(iamApi.grantShare).mockResolvedValue(share as never)
  vi.mocked(iamApi.searchSubjects).mockResolvedValue({
    subjects: [BEN, { type: 'everyone', id: 0, name: 'Everyone', pinned: false }],
    personScope: 'shared-group',
  } as never)
})

describe('inviting to a project', () => {
  it('has one level, no "everyone", and says which chats are seen and that no other is shared', async () => {
    const wrapper = await open()
    expect(wrapper.findComponent({ name: 'PermissionSelect' }).exists()).toBe(false)
    expect(wrapper.text()).toContain('the chats already shared with the project')
    expect(wrapper.text()).toContain('Inviting shares no further chat')
    const offered = wrapper.findAll('[role="option"]').map((option) => option.text())
    expect(offered.join()).not.toContain('Everyone')
  })

  it('shares the chats so far only when the person ticks it', async () => {
    const wrapper = await open()
    await invite(wrapper)
    expect(iamApi.grantShare).toHaveBeenCalled()
    expect(shareMyChats).not.toHaveBeenCalled()
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('shares them after the invitation when it is ticked', async () => {
    const wrapper = await open()
    await wrapper.get(TICK).setValue(true)
    await invite(wrapper)
    expect(shareMyChats).toHaveBeenCalledWith('p1')
  })

  it('offers it again when it fails: the invitation is out already', async () => {
    shareMyChats.mockRejectedValueOnce(new Error('down'))
    const wrapper = await open()
    await wrapper.get(TICK).setValue(true)
    await invite(wrapper)
    await wrapper.get('[data-testid="btn-project-invite-chats-retry"]').trigger('click')
    await flushPromises()
    expect(shareMyChats).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="btn-project-invite-chats-retry"]').exists()).toBe(false)
  })

  it('does not say that nobody is in before that is known', async () => {
    let answer: (value: unknown) => void = () => undefined
    const wrapper = await open([share])
    await wrapper.setProps({ isOpen: false })
    vi.mocked(iamApi.listShares).mockReturnValue(
      new Promise((resolve) => (answer = resolve)) as never
    )
    await wrapper.setProps({ isOpen: true, resourceId: 'p2' })
    answer({ shares: [], shareBlocked: false })
    await flushPromises()
    expect(wrapper.find('[data-testid="iam-share-empty"]').exists()).toBe(true)

    vi.mocked(iamApi.listShares).mockReturnValue(new Promise(() => undefined) as never)
    await wrapper.setProps({ resourceId: 'p3' })
    expect(wrapper.find('[data-testid="iam-share-empty"]').exists()).toBe(false)
  })

  it('does not ask once somebody is in, nor without chats', async () => {
    expect((await open([share])).find(TICK).exists()).toBe(false)
    expect((await open([], false)).find(TICK).exists()).toBe(false)
  })

  it('still shares them when the dialog is closed before the server answers', async () => {
    let answer: (value: unknown) => void = () => undefined
    vi.mocked(iamApi.grantShare).mockReturnValue(
      new Promise((resolve) => {
        answer = resolve
      }) as never
    )
    const wrapper = await open()
    await wrapper.get(TICK).setValue(true)
    await invite(wrapper)
    await wrapper.setProps({ isOpen: false })
    answer(share)
    await flushPromises()
    expect(shareMyChats).toHaveBeenCalledWith('p1')
    expect(wrapper.emitted('changed')).toHaveLength(2)
  })
})
