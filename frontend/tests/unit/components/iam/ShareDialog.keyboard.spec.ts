import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ShareDialog from '@/components/iam/ShareDialog.vue'
import { iamApi, type IamShare } from '@/services/api/iamApi'

const { confirm } = vi.hoisted(() => ({ confirm: vi.fn() }))

vi.mock('@/services/api/iamApi', () => ({
  iamApi: {
    listShares: vi.fn().mockResolvedValue({ shares: [], shareBlocked: false, writing: null }),
    searchSubjects: vi.fn().mockResolvedValue({ subjects: [], personScope: 'shared-group' }),
    grantShare: vi.fn(),
    revokeShare: vi.fn(),
  },
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: vi.fn(), success: vi.fn() }),
}))

const share: IamShare = {
  id: 7,
  subjectType: 'user',
  subjectId: 42,
  name: 'Grace',
  email: 'grace@example.com',
  permission: 'read',
} as IamShare

let wrapper: VueWrapper
let opener: HTMLButtonElement

/** Mounts the dialog closed, focuses the opener, then opens it, as a row button does. */
const openFromButton = async () => {
  wrapper = mount(ShareDialog, {
    attachTo: document.body,
    props: {
      isOpen: false,
      kind: 'conversation',
      resourceId: '1',
      resourceName: 'Q3 playbook',
      ownerName: 'Ada',
    },
    global: { stubs: { Teleport: true, Transition: false } },
  })
  opener.focus()
  await wrapper.setProps({ isOpen: true })
  await flushPromises()
}

const press = (key: string, init: KeyboardEventInit = {}) => {
  const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init })
  ;(document.activeElement ?? document.body).dispatchEvent(event)
  return event
}

const testId = (id: string) => `[data-testid="${id}"]`

describe('ShareDialog keyboard', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    confirm.mockReset().mockResolvedValue(false)
    vi.mocked(iamApi.listShares).mockResolvedValue({
      shares: [],
      shareBlocked: false,
      writing: null,
    })
    opener = document.createElement('button')
    document.body.appendChild(opener)
  })

  afterEach(() => {
    wrapper.unmount()
    opener.remove()
  })

  it('moves focus into the dialog when it opens', async () => {
    await openFromButton()

    expect(document.activeElement).toBe(wrapper.get(testId('btn-iam-share-close')).element)
  })

  it('names the dialog by its title', async () => {
    await openFromButton()

    const panel = wrapper.get('[role="dialog"]')
    const title = wrapper.get('h2')
    expect(title.attributes('id')).toBeTruthy()
    expect(panel.attributes('aria-labelledby')).toBe(title.attributes('id'))
  })

  it('closes on Escape', async () => {
    await openFromButton()

    press('Escape')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('gives focus back to the button that opened it', async () => {
    await openFromButton()

    await wrapper.setProps({ isOpen: false })
    await flushPromises()

    expect(document.activeElement).toBe(opener)
  })

  it('does not listen for Escape after it closed', async () => {
    await openFromButton()
    await wrapper.setProps({ isOpen: false })

    press('Escape')

    expect(wrapper.emitted('close')).toBeUndefined()
  })

  it('closes the suggestion list first, then the dialog', async () => {
    await openFromButton()
    const input = wrapper.get(testId('input-iam-subject-search'))
    ;(input.element as HTMLInputElement).focus()
    await input.trigger('focus')
    expect(wrapper.find(testId('list-iam-subjects')).exists()).toBe(true)

    press('Escape')
    await wrapper.vm.$nextTick()

    expect(wrapper.find(testId('list-iam-subjects')).exists()).toBe(false)
    expect(wrapper.emitted('close')).toBeUndefined()

    press('Escape')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('opens the suggestion list again when the person keeps typing', async () => {
    await openFromButton()
    const input = wrapper.get(testId('input-iam-subject-search'))
    await input.trigger('focus')
    press('Escape')
    await wrapper.vm.$nextTick()

    await input.setValue('gr')

    expect(wrapper.find(testId('list-iam-subjects')).exists()).toBe(true)
  })

  it('closes the permission menu first and puts focus on its button', async () => {
    await openFromButton()
    const trigger = wrapper.get(testId('btn-iam-permission'))
    await trigger.trigger('click')
    expect(wrapper.find(testId('list-iam-permission')).exists()).toBe(true)

    press('Escape')
    await wrapper.vm.$nextTick()

    expect(wrapper.find(testId('list-iam-permission')).exists()).toBe(false)
    expect(document.activeElement).toBe(trigger.element)
    expect(wrapper.emitted('close')).toBeUndefined()

    press('Escape')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('leaves the keyboard to the remove confirmation while it is open', async () => {
    vi.mocked(iamApi.listShares).mockResolvedValue({
      shares: [share],
      shareBlocked: false,
      writing: null,
    })
    let answer: (ok: boolean) => void = () => {}
    confirm.mockReturnValue(new Promise<boolean>((resolve) => (answer = resolve)))
    await openFromButton()

    await wrapper.get(testId('btn-iam-share-remove-7')).trigger('click')
    opener.focus()
    const tab = press('Tab')
    press('Escape')

    expect(tab.defaultPrevented).toBe(false)
    expect(document.activeElement).toBe(opener)
    expect(wrapper.emitted('close')).toBeUndefined()

    answer(false)
    await flushPromises()
    press('Escape')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('ignores an Escape that another layer already handled', async () => {
    await openFromButton()
    const handled = (event: KeyboardEvent) => event.preventDefault()
    document.addEventListener('keydown', handled, true)

    press('Escape')
    document.removeEventListener('keydown', handled, true)

    expect(wrapper.emitted('close')).toBeUndefined()
  })

  it('keeps Tab and Shift+Tab inside the panel', async () => {
    await openFromButton()
    const first = wrapper.get(testId('btn-iam-share-close')).element
    const last = wrapper.get(testId('btn-iam-public-link')).element as HTMLElement

    const back = press('Tab', { shiftKey: true })
    expect(back.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(last)

    const forward = press('Tab')
    expect(forward.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(first)
  })
})
