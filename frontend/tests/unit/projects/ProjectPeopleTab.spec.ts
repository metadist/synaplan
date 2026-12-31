import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectPeopleTab from '@/components/projects/ProjectPeopleTab.vue'
import type { ProjectItem, ProjectMemberItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n, projectItem } from './fixtures'

const api = vi.hoisted(() => ({ members: vi.fn(), get: vi.fn(), listChats: vi.fn() }))
const iam = vi.hoisted(() => ({ listShares: vi.fn(), revokeShare: vi.fn() }))
const confirm = vi.hoisted(() => vi.fn())
const leaveProject = vi.hoisted(() => vi.fn())
const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: api }))
vi.mock('@/services/api/iamApi', () => ({ iamApi: iam }))
vi.mock('@/composables/useIamFeature', async (original) => ({
  ...(await original<typeof import('@/composables/useIamFeature')>()),
  isIamSharingEnabled: () => true,
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/composables/useProjectActions', () => ({ useProjectActions: () => ({ leaveProject }) }))

const person = (overrides: Partial<ProjectMemberItem>): ProjectMemberItem =>
  ({
    userId: 1,
    name: 'Ana',
    role: 'member',
    isYou: false,
    invited: true,
    groups: [],
    ...overrides,
  }) as ProjectMemberItem
const OWNER = person({ userId: 1, name: 'Ana', role: 'owner', invited: false })
const TEAM = { id: 4, name: 'Family' }

async function open(
  members: ProjectMemberItem[],
  project: Partial<ProjectItem> = {},
  attachTo?: HTMLElement
) {
  api.members.mockResolvedValue(members)
  const shown = projectItem({ sharing: true, shared: true, ...project })
  useProjectsStore().projects = [shown]
  api.get.mockResolvedValue(shown)
  const wrapper = mount(ProjectPeopleTab, {
    attachTo,
    props: { project: shown },
    global: {
      plugins: [englishI18n()],
      stubs: { ShareDialog: true, RouterLink: { template: '<a><slot /></a>' } },
    },
  })
  await flushPromises()
  return wrapper
}
const row = (wrapper: Awaited<ReturnType<typeof open>>, id: number) =>
  wrapper.get(`[data-testid="item-project-person-${id}"]`)

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  confirm.mockResolvedValue(true)
  iam.listShares.mockResolvedValue({ shares: [] })
  iam.revokeShare.mockResolvedValue(undefined)
  api.listChats.mockResolvedValue([])
})

describe('the owner', () => {
  it('sees an invitation in the middle while nobody else is in the project', async () => {
    const wrapper = await open([{ ...OWNER, isYou: true }], { shared: false })
    expect(wrapper.get('[data-testid="text-project-people-empty"]').text()).toContain(
      'Only you so far'
    )
    expect(wrapper.findAll('[data-testid="btn-project-invite"]')).toHaveLength(1)
  })

  it('is not asked to invite before it is known who is in the project', async () => {
    let answer: (members: ProjectMemberItem[]) => void = () => undefined
    const wrapper = await open([OWNER])
    api.members.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    await wrapper.setProps({ project: projectItem({ id: 'other', sharing: true }) })
    expect(wrapper.find('[data-testid="btn-project-invite"]').exists()).toBe(false)
    answer([{ ...OWNER, isYou: true }])
    await flushPromises()
    expect(wrapper.findAll('[data-testid="btn-project-invite"]')).toHaveLength(1)
  })

  it('reads the open chat again once others write in it, not while an answer is written', async () => {
    const wrapper = await open([{ ...OWNER, isYou: true }])
    const read = vi.spyOn(useHistoryStore(), 'loadMessages').mockResolvedValue(undefined)
    const writing = vi.spyOn(useHistoryStore(), 'hasLiveStream').mockReturnValue(true)
    useChatsStore().activeChatId = 5
    api.listChats.mockResolvedValue([{ id: 5, title: 'Plan', shared: true }])
    const invite = wrapper.getComponent({ name: 'ShareDialog' })
    invite.vm.$emit('changed')
    await flushPromises()
    expect(read).not.toHaveBeenCalled()

    writing.mockReturnValue(false)
    invite.vm.$emit('changed')
    await flushPromises()
    expect(read).toHaveBeenCalledExactlyOnceWith(5, 0, 50, true)
  })

  it('does not speak of a board the project does not have', async () => {
    const people = [{ ...OWNER, isYou: true }, person({ userId: 2, name: 'Ben' })]
    expect((await open(people, { board: true })).text()).toContain('files and board')
    const without = (await open(people, { board: false })).text()
    expect(without).toContain('Everyone here sees the project’s files.')
    expect(without).not.toContain('board')
  })

  it('removes a person after reading what happens to their chats and files', async () => {
    const wrapper = await open([{ ...OWNER, isYou: true }, person({ userId: 2, name: 'Ben' })])
    expect(row(wrapper, 1).find('button').exists()).toBe(false)
    await row(wrapper, 2).get('[data-testid="btn-project-person-remove"]').trigger('click')
    await flushPromises()
    const { message } = confirm.mock.calls[0][0]
    expect(message).toMatch(/private chats go along/)
    expect(message).toMatch(/stay and pass to you/)
    expect(message).toMatch(/own library/)
    expect(iam.revokeShare).toHaveBeenCalledWith('project', projectItem().id, 'user', 2)
    expect(api.members).toHaveBeenCalledTimes(2)
  })

  it('keeps the keyboard in the tab when the row it was on is gone', async () => {
    const me = { ...OWNER, isYou: true }
    const wrapper = await open([me, person({ userId: 2, name: 'Ben' })], {}, document.body)
    const remove = wrapper.get<HTMLElement>('[data-testid="btn-project-person-remove"]')
    remove.element.focus()
    api.members.mockResolvedValue([me, person({ userId: 3, name: 'Cem' })])
    await remove.trigger('click')
    await flushPromises()
    expect(document.activeElement?.getAttribute('data-testid')).toBe('btn-project-invite')
    wrapper.unmount()
  })

  it('does nothing on a no', async () => {
    confirm.mockResolvedValue(false)
    const wrapper = await open([{ ...OWNER, isYou: true }, person({ userId: 2, name: 'Ben' })])
    await wrapper.get('[data-testid="btn-project-person-remove"]').trigger('click')
    await flushPromises()
    expect(iam.revokeShare).not.toHaveBeenCalled()
  })

  it('says that somebody a group brings in as well stays', async () => {
    const both = person({ userId: 2, name: 'Ben', groups: [TEAM] })
    const wrapper = await open([{ ...OWNER, isYou: true }, both])
    expect(row(wrapper, 2).text()).toContain('through group Family')
    await wrapper.get('[data-testid="btn-project-person-remove"]').trigger('click')
    expect(confirm.mock.calls[0][0].message).toContain('stays in it until that group is removed')
  })

  it('removes a group as a whole, not one of its people', async () => {
    iam.listShares.mockResolvedValue({
      shares: [{ subjectType: 'group', subjectId: 4, name: 'Family' }],
    })
    const wrapper = await open([
      { ...OWNER, isYou: true },
      person({ userId: 2, name: 'Ben', invited: false, groups: [TEAM] }),
    ])
    expect(row(wrapper, 2).find('button').exists()).toBe(false)
    await wrapper.get('[data-testid="btn-project-group-remove"]').trigger('click')
    await flushPromises()
    expect(iam.revokeShare).toHaveBeenCalledWith('project', projectItem().id, 'group', 4)
  })

  it('says so when the removal fails', async () => {
    iam.revokeShare.mockRejectedValue(new Error('down'))
    const wrapper = await open([{ ...OWNER, isYou: true }, person({ userId: 2, name: 'Ben' })])
    await wrapper.get('[data-testid="btn-project-person-remove"]').trigger('click')
    await flushPromises()
    expect(notify.error).toHaveBeenCalledWith('Ben could not be removed.')
  })
})

describe('a member', () => {
  const MEMBER = { role: 'member' as const, owner: { id: 1, name: 'Ana' } }

  it('can leave and has no button for anybody else', async () => {
    const wrapper = await open(
      [OWNER, person({ userId: 2, name: 'Ben', isYou: true }), person({ userId: 3, name: 'Cem' })],
      MEMBER
    )
    expect(wrapper.find('[data-testid="btn-project-invite"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-project-person-remove"]').exists()).toBe(false)
    expect(iam.listShares).not.toHaveBeenCalled()
    await row(wrapper, 2).get('[data-testid="btn-project-leave"]').trigger('click')
    expect(leaveProject).toHaveBeenCalled()
  })

  it('reads which group brings them in instead of a button that would fail', async () => {
    const wrapper = await open(
      [OWNER, person({ userId: 2, name: 'Ben', isYou: true, invited: false, groups: [TEAM] })],
      MEMBER
    )
    expect(wrapper.find('[data-testid="btn-project-leave"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="text-project-by-group"]').text()).toContain('Family')
  })
})

it('offers another try when the people cannot be read', async () => {
  const wrapper = await open([OWNER])
  api.members.mockRejectedValue(new Error('down'))
  await wrapper.setProps({ project: projectItem({ id: 'other', sharing: true }) })
  await flushPromises()
  api.members.mockReset().mockResolvedValue([{ ...OWNER, isYou: true }, person({ userId: 2 })])

  await wrapper.get('[data-testid="btn-project-people-retry"]').trigger('click')
  await flushPromises()
  expect(wrapper.find('[data-testid="list-project-people"]').exists()).toBe(true)
})
