import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import LockedModelOptions from '@/components/LockedModelOptions.vue'
import type { LockedChatModel } from '@/services/api/configApi'
import { cutModelNames } from './cutModelNames'

const shop = vi.hoisted(() => ({ billing: true, purchase: true }))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, values?: Record<string, string>) =>
      values ? `${key}|${values.model}|${values.plan}` : key,
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    billing: {
      get enabled() {
        return shop.billing
      },
    },
  }),
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: true }) }))

vi.mock('@/services/api/nativeServer', () => ({
  isPurchaseAllowed: () => shop.purchase,
}))

const LOCKED: LockedChatModel[] = [
  {
    id: 180,
    name: 'GPT-6.2 Sol',
    service: 'OpenAI',
    providerId: 'gpt-6.2-sol',
    availableOn: 'PRO',
    purchasable: true,
  },
  {
    id: 181,
    name: 'Claude Sonnet 5',
    service: 'Anthropic',
    providerId: 'claude-sonnet-5',
    availableOn: 'CORE',
    purchasable: true,
  },
]

const mountLocked = async (models: LockedChatModel[] = LOCKED) => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/subscription', name: 'subscription', component: { template: '<div />' } },
    ],
  })
  await router.push('/')
  const wrapper = mount(LockedModelOptions, {
    props: { models },
    global: {
      plugins: [router],
      mocks: { $t: (key: string) => key },
      stubs: { ServiceIcon: true },
    },
  })
  return { wrapper, router }
}

describe('LockedModelOptions', () => {
  beforeEach(() => {
    shop.billing = true
    shop.purchase = true
  })

  it('names each locked model with the plan that includes it', async () => {
    const { wrapper } = await mountLocked()

    expect(
      cutModelNames(
        wrapper.element,
        LOCKED.map((model) => model.name)
      )
    ).toEqual([])
    const rows = wrapper.findAll('[data-testid^="locked-model-1"]')
    expect(rows.map((row) => row.get('[data-testid="locked-model-plan"]').text())).toEqual([
      'PRO',
      'CORE',
    ])
    expect(rows[0]?.text()).toContain('GPT-6.2 Sol')
    expect(wrapper.text()).toContain('chatInput.modelDropdown.lockedHeading')
  })

  it('links the heading and every row to the plans page and says so to a screen reader', async () => {
    const { wrapper, router } = await mountLocked()

    expect(wrapper.get('[data-testid="link-model-locked-plans"]').attributes('href')).toBe(
      '/subscription'
    )
    const row = wrapper.get('[data-testid="locked-model-180"]')
    expect(row.element.tagName).toBe('A')
    expect(row.attributes('href')).toBe('/subscription')
    expect(row.attributes('aria-label')).toBe(
      'chatInput.modelDropdown.lockedOption|GPT-6.2 Sol|PRO'
    )

    await row.trigger('click')
    await flushPromises()

    expect(wrapper.emitted('navigate')).toHaveLength(1)
    expect(router.currentRoute.value.path).toBe('/subscription')
  })

  it.each([
    ['billing is off', { billing: false, purchase: true }],
    ['the app cannot sell a plan on this server', { billing: true, purchase: false }],
  ])('only informs when %s', async (_case, state) => {
    shop.billing = state.billing
    shop.purchase = state.purchase
    const { wrapper } = await mountLocked()

    expect(wrapper.find('[data-testid="link-model-locked-plans"]').exists()).toBe(false)
    const row = wrapper.get('[data-testid="locked-model-180"]')
    expect(row.element.tagName).toBe('DIV')
    expect(row.attributes('href')).toBeUndefined()
    expect(row.attributes('title')).toBe('chatInput.modelDropdown.lockedInfo|GPT-6.2 Sol|PRO')

    await row.trigger('click')
    expect(wrapper.emitted('navigate')).toBeUndefined()
  })

  it('links only the rows whose plan the plans page of this client sells', async () => {
    const [sol, sonnet] = LOCKED as [LockedChatModel, LockedChatModel]
    const { wrapper } = await mountLocked([sol, { ...sonnet, purchasable: false }])

    expect(wrapper.get('[data-testid="locked-model-180"]').element.tagName).toBe('A')
    const sold = wrapper.get('[data-testid="locked-model-181"]')
    expect(sold.element.tagName).toBe('DIV')
    expect(sold.attributes('title')).toBe('chatInput.modelDropdown.lockedInfo|Claude Sonnet 5|CORE')
    expect(wrapper.find('[data-testid="link-model-locked-plans"]').exists()).toBe(true)
  })

  it('only informs when the plans page of this client sells none of the plans', async () => {
    const { wrapper } = await mountLocked(LOCKED.map((model) => ({ ...model, purchasable: false })))

    expect(wrapper.find('[data-testid="link-model-locked-plans"]').exists()).toBe(false)
    expect(wrapper.findAll('a[data-testid^="locked-model-"]')).toHaveLength(0)
    expect(wrapper.get('[data-testid="locked-model-180"]').attributes('title')).toBe(
      'chatInput.modelDropdown.lockedInfo|GPT-6.2 Sol|PRO'
    )
  })
})
