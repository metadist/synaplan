import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import AdminProjectBoardUsage from '@/components/admin/usage/AdminProjectBoardUsage.vue'
import {
  adminUsageApi,
  type ProjectBoardUsage,
  type UsagePeriod,
} from '@/services/api/adminUsageApi'
import admin from '@/i18n/locales/en/admin.json'

function usage(over: Partial<ProjectBoardUsage> = {}): ProjectBoardUsage {
  return {
    success: true,
    period: '7d',
    enabled: true,
    changes: { written: 40, undone: 3, removed: 2 },
    proposals: { accepted: 12, rejected: 8, waiting: 5 },
    opens: { times: 1234, projects: 5 },
    thirdWeek: { withBoard: { projects: 30, used: 21 }, withoutBoard: { projects: 25, used: 5 } },
    goals: { undoneBelow: 10, acceptedAbove: 60 },
    ...over,
  }
}

describe('AdminProjectBoardUsage', () => {
  const read = vi.spyOn(adminUsageApi, 'projectBoard')

  async function panel(period: UsagePeriod = '7d') {
    const i18n = createI18n({
      legacy: false,
      locale: 'en',
      messages: { en: { ...admin, common: { loading: 'Loading', retry: 'Retry' } } },
    })
    const wrapper = mount(AdminProjectBoardUsage, {
      props: { period },
      global: { plugins: [i18n] },
    })
    await flushPromises()
    const text = (id: string) =>
      wrapper.get(`[data-testid="item-admin-project-board-${id}"]`).text()
    return { wrapper, text }
  }

  beforeEach(() => {
    read.mockReset()
  })

  it('shows each number with its goal', async () => {
    read.mockResolvedValue(usage())
    const { wrapper, text } = await panel()

    expect(text('undone')).toContain('7.5%')
    expect(text('undone')).toContain('3 of 40 changes')
    expect(text('undone')).toContain('Goal: under 10%')
    expect(text('undone')).toContain('Goal met')
    expect(text('undone')).toContain('2 more removed later by hand')
    // Exactly 60 % is not over 60 %.
    expect(text('accepted')).toContain('Goal missed')
    expect(text('accepted')).toContain('5 still waiting')
    expect(text('opens')).toContain('1,234')
    expect(text('opens')).toContain('in 5 projects')
    expect(text('withBoard')).toContain('70%')
    expect(text('withoutBoard')).toContain('5 of 25 projects')
    expect(wrapper.find('[data-testid="text-admin-project-board-few"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="state-admin-project-board-off"]').exists()).toBe(false)
  })

  it('gives no verdict on a handful', async () => {
    read.mockResolvedValue(
      usage({
        changes: { written: 4, undone: 1, removed: 0 },
        proposals: { accepted: 0, rejected: 0, waiting: 0 },
        thirdWeek: { withBoard: { projects: 2, used: 2 }, withoutBoard: { projects: 0, used: 0 } },
      })
    )
    const { wrapper, text } = await panel()

    expect(text('undone')).toContain('Too few to judge')
    expect(text('accepted')).toContain('Nothing yet')
    expect(text('withoutBoard')).toContain('Nothing yet')
    expect(wrapper.get('[data-testid="text-admin-project-board-few"]').text()).toContain('20')
  })

  it('says that the board is off', async () => {
    read.mockResolvedValue(usage({ enabled: false }))
    const { wrapper } = await panel()

    expect(wrapper.find('[data-testid="state-admin-project-board-off"]').exists()).toBe(true)
  })

  it('follows the period, and a late answer for the old one is dropped', async () => {
    let late: (value: ProjectBoardUsage) => void = () => undefined
    read.mockReturnValueOnce(new Promise((resolve) => (late = resolve)))
    read.mockResolvedValueOnce(usage({ opens: { times: 77, projects: 1 } }))
    const { wrapper, text } = await panel('24h')
    await wrapper.setProps({ period: 'all' })
    await flushPromises()
    late(usage())
    await flushPromises()

    expect(read.mock.calls).toEqual([['24h'], ['all']])
    expect(text('opens')).toContain('77')
    expect(text('opens')).toContain('in one project')
  })

  it('offers to try again when the numbers cannot be read', async () => {
    read.mockRejectedValueOnce(new Error('down')).mockResolvedValueOnce(usage())
    const { wrapper, text } = await panel()
    expect(wrapper.get('[role="alert"]').text()).toContain('could not be loaded')

    await wrapper.get('[data-testid="btn-admin-project-board-retry"]').trigger('click')
    await flushPromises()
    expect(text('opens')).toContain('1,234')
  })
})
