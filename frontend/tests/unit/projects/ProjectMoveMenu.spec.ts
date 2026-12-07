import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ProjectMoveMenu from '@/components/projects/ProjectMoveMenu.vue'
import { englishI18n } from './fixtures'

const prompt = vi.fn()

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ prompt }),
}))

function mountMenu(props: Record<string, unknown>) {
  return mount(ProjectMoveMenu, {
    props: { groups: ['Bank', 'Tax'], ...props },
    attachTo: document.body,
    global: { plugins: [englishI18n()], stubs: { teleport: true } },
  })
}

type Menu = ReturnType<typeof mountMenu>

const entries = (wrapper: Menu) => wrapper.findAll('[role^="menuitem"]')

async function openRowMenu(wrapper: Menu): Promise<void> {
  const button = document.createElement('button')
  document.body.appendChild(button)
  ;(wrapper.vm as unknown as { openAt: (el: HTMLElement) => void }).openAt(button)
  await flushPromises()
}

describe('ProjectMoveMenu', () => {
  beforeEach(() => {
    prompt.mockReset()
  })

  it('lists the groups, "Other" and "New group …" for one file and marks where it stands', async () => {
    const wrapper = mountMenu({ current: 'Tax' })
    expect(entries(wrapper)).toHaveLength(0)
    await openRowMenu(wrapper)

    expect(entries(wrapper).map((entry) => entry.text())).toEqual([
      'Bank',
      'Tax',
      'Other',
      'New group …',
    ])
    const checked = entries(wrapper).map((entry) => entry.attributes('aria-checked'))
    expect(checked).toEqual(['false', 'true', 'false', undefined])
    wrapper.unmount()
  })

  it('moves the file to the group that is pressed and closes', async () => {
    const wrapper = mountMenu({ current: null })
    await openRowMenu(wrapper)
    await entries(wrapper)[0].trigger('click')

    expect(wrapper.emitted('move')).toEqual([['Bank']])
    expect(entries(wrapper)).toHaveLength(0)
    wrapper.unmount()
  })

  it('moves a file out of its group with "Other"', async () => {
    const wrapper = mountMenu({ current: 'Bank' })
    await openRowMenu(wrapper)
    await wrapper.find('[data-testid="btn-project-file-move-other"]').trigger('click')
    expect(wrapper.emitted('move')).toEqual([[null]])
    wrapper.unmount()
  })

  it('opens from its own button for several files and marks no group', async () => {
    const wrapper = mountMenu({ variant: 'bar' })
    const button = wrapper.find('[data-testid="btn-project-files-move-selected"]')
    expect(button.text()).toBe('Move to …')
    expect(button.attributes('aria-expanded')).toBe('false')

    await button.trigger('click')
    await flushPromises()
    expect(button.attributes('aria-expanded')).toBe('true')
    const checked = entries(wrapper)
      .slice(0, 3)
      .map((entry) => entry.attributes('aria-checked'))
    expect(checked).toEqual(['false', 'false', 'false'])

    await entries(wrapper)[1].trigger('click')
    expect(wrapper.emitted('move')).toEqual([['Tax']])
    wrapper.unmount()
  })

  it('asks for a name and moves to the new group', async () => {
    prompt.mockResolvedValue('  Insurance \n 2026 ')
    const wrapper = mountMenu({ current: null })
    await openRowMenu(wrapper)
    await wrapper.find('[data-testid="btn-project-file-move-new"]').trigger('click')
    await flushPromises()

    expect(prompt).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('move')).toEqual([['Insurance 2026']])
    wrapper.unmount()
  })

  it('moves nothing when the name is left empty or the dialog is closed', async () => {
    prompt.mockResolvedValue(null)
    const wrapper = mountMenu({ current: null })
    await openRowMenu(wrapper)
    await wrapper.find('[data-testid="btn-project-file-move-new"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('move')).toBeUndefined()
    wrapper.unmount()
  })

  it('closes on Escape and walks its entries with the arrows', async () => {
    const wrapper = mountMenu({ current: null })
    await openRowMenu(wrapper)
    expect(document.activeElement).toBe(entries(wrapper)[0].element)

    await wrapper.find('[role="menu"]').trigger('keydown', { key: 'ArrowDown' })
    expect(document.activeElement).toBe(entries(wrapper)[1].element)
    await wrapper.find('[role="menu"]').trigger('keydown', { key: 'ArrowUp' })
    await wrapper.find('[role="menu"]').trigger('keydown', { key: 'ArrowUp' })
    expect(document.activeElement).toBe(entries(wrapper)[3].element)

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(entries(wrapper)).toHaveLength(0)
    wrapper.unmount()
  })
})
