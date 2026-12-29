import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ShareDialog from '@/components/iam/ShareDialog.vue'
import { i18n } from '@/i18n'
import { ApiError } from '@/services/api/httpClient'
import { iamApi, type IamShare } from '@/services/api/iamApi'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import type { WritingOffer } from '@/utils/shareCopy'

const { showError, confirm } = vi.hoisted(() => ({ showError: vi.fn(), confirm: vi.fn() }))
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
  useNotification: () => ({ error: showError, success: vi.fn() }),
}))

const share = (over: Partial<IamShare> = {}): IamShare => ({
  id: 9,
  kind: 'conversation',
  resourceId: '5',
  subjectType: 'user',
  subjectId: 2,
  permission: 'edit',
  name: 'Ben',
  ...over,
})

async function open(writing: WritingOffer, shares: IamShare[] = [], kind = 'conversation') {
  vi.mocked(iamApi.listShares).mockResolvedValue({ shares, shareBlocked: false, writing })
  const wrapper = mount(ShareDialog, {
    props: { isOpen: true, kind: kind as never, resourceId: '5', resourceName: 'Kitchen' },
    global: { plugins: [i18n], stubs: { Teleport: true, Transition: false } },
  })
  await new Promise((resolve) => setTimeout(resolve, 260))
  await flushPromises()
  return wrapper
}
const levels = (wrapper: Awaited<ReturnType<typeof open>>) =>
  wrapper
    .findAllComponents({ name: 'PermissionSelect' })
    .map((select) => select.props('allowed') as string[])

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  confirm.mockResolvedValue(true)
  vi.mocked(iamApi.searchSubjects).mockResolvedValue({
    subjects: [
      { type: 'user', id: 2, name: 'Ben', pinned: false },
      { type: 'everyone', id: 0, name: 'Everyone', pinned: false },
    ],
    personScope: 'shared-group',
  } as never)
})

describe('Can write in the share dialog', () => {
  it('is offered only where the server says it is possible', async () => {
    expect(levels(await open(null, [share({ permission: 'read' })]))).toEqual([
      ['read', 'use'],
      ['read', 'use'],
    ])
    expect(
      levels(await open({ possible: false, hasMessages: true }, [share({ permission: 'read' })]))[0]
    ).not.toContain('edit')
    expect(levels(await open({ possible: true, hasMessages: true }))[0]).toEqual([
      'read',
      'use',
      'edit',
    ])
  })

  it('is never offered for everyone at once', async () => {
    const everyone = share({ subjectType: 'everyone', subjectId: 0, permission: 'read' })
    const rows = levels(await open({ possible: true, hasMessages: false }, [everyone]))
    expect(rows).toContainEqual(['read', 'use'])
  })

  it('still names a right that was given before', async () => {
    const wrapper = await open({ possible: false, hasMessages: true }, [share()])
    expect(wrapper.text()).toContain('Can write')
  })

  it('says what it means, and warns when there is something to see', async () => {
    const wrapper = await open({ possible: true, hasMessages: true })
    const select = wrapper.findComponent({ name: 'PermissionSelect' })
    expect(wrapper.find('[data-testid="iam-share-sees-all"]').exists()).toBe(false)
    select.vm.$emit('update:modelValue', 'edit')
    await flushPromises()
    expect(wrapper.text()).toContain('Your memories and apps are not used here.')
    expect(wrapper.get('[data-testid="iam-share-sees-all"]').text()).toBe(
      'They will see everything written in this chat so far.'
    )
    const empty = await open({ possible: true, hasMessages: false })
    empty.findComponent({ name: 'PermissionSelect' }).vm.$emit('update:modelValue', 'edit')
    await flushPromises()
    expect(empty.find('[data-testid="iam-share-sees-all"]').exists()).toBe(false)
  })

  it('reads the open chat again, so it becomes one several people write in', async () => {
    useChatsStore().activeChatId = 5
    const load = vi.spyOn(useHistoryStore(), 'loadMessages').mockResolvedValue(undefined)
    vi.mocked(iamApi.grantShare).mockResolvedValue(share())
    const wrapper = await open({ possible: true, hasMessages: true }, [
      share({ permission: 'read' }),
    ])
    wrapper
      .findAllComponents({ name: 'PermissionSelect' })
      .at(-1)
      ?.vm.$emit('update:modelValue', 'edit')
    await flushPromises()
    expect(iamApi.grantShare).toHaveBeenCalledWith(
      expect.objectContaining({ subjectId: 2, permission: 'edit' })
    )
    expect(load).toHaveBeenCalledWith(5, 0, 50, true)
  })

  it('says plainly when the chat left its project meanwhile, and shows the old right', async () => {
    vi.mocked(iamApi.grantShare).mockRejectedValue(new ApiError(422, 'refused'))
    const wrapper = await open({ possible: true, hasMessages: true }, [
      share({ permission: 'read' }),
    ])
    wrapper
      .findAllComponents({ name: 'PermissionSelect' })
      .at(-1)
      ?.vm.$emit('update:modelValue', 'edit')
    await flushPromises()
    expect(showError).toHaveBeenCalledWith(
      'Only a chat in a project can be written in together. Nothing was changed.'
    )
    expect(
      wrapper.findAllComponents({ name: 'PermissionSelect' }).at(-1)?.props('modelValue')
    ).toBe('read')
  })

  it('asks before a writer is removed and says what stays', async () => {
    const wrapper = await open({ possible: true, hasMessages: true }, [share()])
    const remove = wrapper
      .findAll('button')
      .find((one) => /Remove/.test(one.attributes('aria-label') ?? one.text()))
    await remove?.trigger('click')
    await flushPromises()
    expect(JSON.stringify(confirm.mock.calls[0])).toContain('What they wrote stays in it.')
    expect(iamApi.revokeShare).toHaveBeenCalled()
  })
})
