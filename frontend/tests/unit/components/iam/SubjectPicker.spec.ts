import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SubjectPicker from '@/components/iam/SubjectPicker.vue'
import { iamApi } from '@/services/api/iamApi'

vi.mock('@/services/api/iamApi', () => ({
  iamApi: {
    searchSubjects: vi.fn().mockResolvedValue({ subjects: [], personScope: 'shared-group' }),
  },
}))

const mountPicker = () =>
  mount(SubjectPicker, {
    props: { modelValue: null, active: true },
  })

describe('SubjectPicker', () => {
  it('says when no person or group matches', async () => {
    vi.mocked(iamApi.searchSubjects).mockResolvedValueOnce({
      subjects: [],
      personScope: 'shared-group',
    })
    vi.useFakeTimers()
    try {
      const wrapper = mountPicker()
      await wrapper.get('[data-testid="input-iam-subject-search"]').setValue('zzz')
      await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
      await vi.advanceTimersByTimeAsync(250)
      await flushPromises()

      expect(wrapper.get('[data-testid="text-iam-no-matches"]').text()).toBe(
        'No one in a group you share, and no group, matches that name.'
      )
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('names every account when user search is on', async () => {
    vi.mocked(iamApi.searchSubjects).mockResolvedValueOnce({
      subjects: [],
      personScope: 'everyone',
    })
    vi.useFakeTimers()
    try {
      const wrapper = mountPicker()
      await wrapper.get('[data-testid="input-iam-subject-search"]').setValue('zzz')
      await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
      await vi.advanceTimersByTimeAsync(250)
      await flushPromises()

      expect(
        wrapper.get('[data-testid="input-iam-subject-search"]').attributes('placeholder')
      ).toBe('Search a user or group…')
      expect(wrapper.get('[data-testid="text-iam-no-matches"]').text()).toBe(
        'No user or group matches.'
      )
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('shows try again when search fails', async () => {
    vi.mocked(iamApi.searchSubjects).mockRejectedValueOnce(new Error('network'))
    vi.useFakeTimers()
    try {
      const wrapper = mountPicker()
      await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
      await vi.advanceTimersByTimeAsync(250)
      await flushPromises()

      expect(wrapper.get('[data-testid="text-iam-search-failed"]').text()).toContain(
        "Couldn't search users or groups."
      )
      vi.mocked(iamApi.searchSubjects).mockResolvedValueOnce({
        subjects: [{ type: 'group', id: 2, name: 'Sales', pinned: true }],
        personScope: 'shared-group',
      })
      await wrapper.get('[data-testid="btn-iam-search-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="btn-iam-subject-group-2"]').exists()).toBe(true)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps focus on the field, with the list closed, after a suggestion is picked', async () => {
    vi.mocked(iamApi.searchSubjects).mockResolvedValue({
      subjects: [{ type: 'group', id: 3, name: 'Finance', pinned: false }],
      personScope: 'shared-group',
    })
    vi.useFakeTimers()
    try {
      const wrapper = mount(SubjectPicker, {
        attachTo: document.body,
        props: { modelValue: null, active: true },
      })
      await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
      await vi.advanceTimersByTimeAsync(250)
      await flushPromises()

      const suggestion = wrapper.get('[data-testid="btn-iam-subject-group-3"]')
      ;(suggestion.element as HTMLElement).focus()
      await suggestion.trigger('click')

      expect(document.activeElement).toBe(
        wrapper.get('[data-testid="input-iam-subject-search"]').element
      )
      expect(wrapper.find('[data-testid="list-iam-subjects"]').exists()).toBe(false)
      expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
        { type: 'group', id: 3, name: 'Finance', pinned: false },
      ])
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
      vi.mocked(iamApi.searchSubjects).mockResolvedValue({
        subjects: [],
        personScope: 'shared-group',
      })
    }
  })

  describe('with the keyboard', () => {
    async function openList() {
      vi.mocked(iamApi.searchSubjects).mockResolvedValueOnce({
        subjects: [
          { type: 'user', id: 1, name: 'Ben' },
          { type: 'user', id: 2, name: 'Cem' },
        ],
        personScope: 'everyone',
      } as never)
      const after = document.createElement('button')
      const wrapper = mount(SubjectPicker, {
        props: { modelValue: null, active: true },
        attachTo: document.body,
      })
      document.body.append(after)
      const field = wrapper.get<HTMLInputElement>('[data-testid="input-iam-subject-search"]')
      field.element.focus()
      await vi.waitFor(() =>
        expect(wrapper.find('[data-testid="btn-iam-subject-user-2"]').exists()).toBe(true)
      )
      const isOpen = () => wrapper.find('[data-testid="list-iam-subjects"]').exists()
      return { wrapper, field, after, isOpen }
    }

    it('closes the list on Tab past the last suggestion and goes on from the field', async () => {
      const { wrapper, field, after, isOpen } = await openList()
      const first = wrapper.get<HTMLElement>('[data-testid="btn-iam-subject-user-1"]')
      const last = wrapper.get<HTMLElement>('[data-testid="btn-iam-subject-user-2"]')
      first.element.focus()
      await first.trigger('keydown', { key: 'Tab' })
      expect(isOpen()).toBe(true)
      last.element.focus()
      await last.trigger('keydown', { key: 'Tab', shiftKey: true })
      expect(isOpen()).toBe(true)
      await last.trigger('keydown', { key: 'Tab' })
      expect(isOpen()).toBe(false)
      expect(document.activeElement).toBe(field.element)
      wrapper.unmount()
      after.remove()
    })

    it('goes back to the field when a new list takes the suggestion away', async () => {
      const { wrapper, field, after, isOpen } = await openList()
      vi.mocked(iamApi.searchSubjects).mockResolvedValueOnce({
        subjects: [{ type: 'user', id: 3, name: 'Dora' }],
        personScope: 'everyone',
      } as never)
      await field.setValue('do')
      wrapper.get<HTMLElement>('[data-testid="btn-iam-subject-user-1"]').element.focus()
      await vi.waitFor(() =>
        expect(wrapper.find('[data-testid="btn-iam-subject-user-3"]').exists()).toBe(true)
      )
      await flushPromises()
      expect(document.activeElement).toBe(field.element)
      expect(isOpen()).toBe(true)
      wrapper.unmount()
      after.remove()
    })

    it('closes the list when the focus goes to something else', async () => {
      const { wrapper, after, isOpen } = await openList()
      after.focus()
      await flushPromises()
      expect(isOpen()).toBe(false)
      wrapper.unmount()
      after.remove()
    })
  })
})
