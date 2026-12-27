import { describe, it, expect, vi, beforeEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import LimitReachedModal from '@/components/common/LimitReachedModal.vue'

/**
 * Without billing there is nothing to buy, so the modal must not tell a person
 * to upgrade. It points them at whoever runs the server instead, and a plan
 * with none of an action must not claim they used it up.
 *
 * Where the budget can be raised, a seat is offered a reload and every other
 * level the top-up, never both. Which of the two is the server's answer.
 */

const billing = vi.hoisted(() => ({ enabled: false }))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ billing }),
}))

const router = vi.hoisted(() => ({ push: vi.fn() }))

vi.mock('vue-router', () => ({
  useRouter: () => router,
}))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => false,
}))

vi.mock('@/services/api/nativeServer', () => ({
  isPurchaseAllowed: () => true,
}))

// The reload offer reads the error class of the HTTP client; the client itself is not needed here.
const runtime = vi.hoisted((): { managedBy?: unknown } => ({}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: true }) }))

vi.mock('@/services/api/httpClient', () => ({
  ApiError: class ApiError extends Error {},
  getConfigSync: () => runtime,
}))

const reload = vi.hoisted(() => ({ getReload: vi.fn(), getBudget: vi.fn() }))

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: {
    createTopupSession: vi.fn(),
    getReload: reload.getReload,
    getBudget: reload.getBudget,
  },
}))

/** What the reload API answers for an account, as far as the dialog reads it. */
function reloadSettings(replacesTopup: boolean, planRenews = true) {
  return {
    amount_eur: 10,
    state: 'none',
    hosted_invoice_url: null,
    replaces_topup: replacesTopup,
    plan_renews: planRenews,
  }
}

function mountModal(props: Record<string, unknown>) {
  return mount(LimitReachedModal, {
    props: { isOpen: true, actionType: 'MESSAGES', ...props },
    global: { stubs: { Teleport: true, Transition: false, Icon: true } },
  })
}

describe('LimitReachedModal', () => {
  beforeEach(() => {
    billing.enabled = false
    delete runtime.managedBy
    router.push.mockClear()
    reload.getBudget.mockReset()
    reload.getBudget.mockRejectedValue(new Error('not asked in this test'))
  })

  it('says the plan includes none when the server gives the Free plan no usage', () => {
    const wrapper = mountModal({ limitType: 'lifetime', used: 0, currentLimit: 0 })

    expect(wrapper.text()).toContain('Not included in your plan')
    expect(wrapper.text()).toContain('Ask the person who runs this Synaplan')
    expect(wrapper.text()).not.toContain('Upgrade')
  })

  it('says the usage is used up and who to ask when the plan had some', () => {
    const wrapper = mountModal({ limitType: 'lifetime', used: 5, currentLimit: 5 })

    expect(wrapper.text()).toContain('Limit reached')
    expect(wrapper.text()).toContain('includes 5')
    expect(wrapper.text()).not.toContain('Upgrade')
  })

  it('keeps the upgrade copy where billing sells plans', () => {
    billing.enabled = true
    const wrapper = mountModal({ limitType: 'lifetime', used: 50, currentLimit: 50 })

    expect(wrapper.text()).toContain('Free limit reached')
    expect(wrapper.text()).toContain('Upgrade')
  })

  it('keeps the hourly copy, which resets on its own', () => {
    const wrapper = mountModal({ limitType: 'hourly', used: 100, currentLimit: 100 })

    expect(wrapper.text()).toContain('Hourly limit reached')
  })

  it('speaks of the usage budget, not of messages, when the budget is used up', () => {
    billing.enabled = true
    reload.getReload.mockReturnValue(new Promise(() => {}))

    const wrapper = mountModal({
      limitType: 'monthly',
      userLevel: 'EDU',
      used: 3.02,
      currentLimit: 3,
      topupAvailable: true,
    })

    expect(wrapper.get('h2').text()).toBe('Usage budget used up')
    expect(wrapper.text()).toContain('Your usage budget of €3.00 is used up.')
    expect(wrapper.text()).not.toMatch(/messages/i)
  })

  it('counts a used-up budget in euros and says when the plan adds its amount again', async () => {
    billing.enabled = true
    reload.getReload.mockResolvedValue(reloadSettings(true))
    // The next billing month starts on 13 January 2027 at noon UTC: the 13th in every time zone.
    reload.getBudget.mockResolvedValue({ included_budget: '3.00', period_end: 1799841599 })

    const wrapper = mountModal({
      limitType: 'monthly',
      userLevel: 'EDU',
      used: 3.02,
      currentLimit: 3,
      topupAvailable: true,
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="text-limit-usage"]').text()).toBe('€3.02 / €3.00')
    expect(wrapper.get('[data-testid="section-usage"]').text()).toContain('Remaining: €0.00')
    expect(wrapper.get('[data-testid="text-budget-renews"]').text()).toMatch(
      /^Your plan adds €3\.00 again on .*\b13\b.*\b2027\b.*\.$/
    )
    expect(wrapper.text()).not.toContain('No automatic reset')
  })

  it('promises no new amount when the subscription ends with this billing month', async () => {
    billing.enabled = true
    reload.getReload.mockResolvedValue(reloadSettings(true, false))
    reload.getBudget.mockResolvedValue({ included_budget: '3.00', period_end: 1799841599 })

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'EDU', topupAvailable: true })
    await flushPromises()

    expect(wrapper.find('[data-testid="text-budget-renews"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('No automatic reset')
  })

  it('says nothing about a reset of a budget when the budget cannot be read', async () => {
    billing.enabled = true
    reload.getReload.mockResolvedValue(reloadSettings(true))

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'EDU', topupAvailable: true })
    await flushPromises()

    expect(wrapper.find('[data-testid="text-budget-renews"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('No automatic reset')
  })

  it('keeps counts without a currency for a limit that counts an action', () => {
    billing.enabled = true

    const wrapper = mountModal({ limitType: 'lifetime', used: 50, currentLimit: 50 })

    expect(wrapper.get('[data-testid="text-limit-usage"]').text()).toBe('50 / 50')
    expect(wrapper.get('[data-testid="section-usage"]').text()).toContain('Remaining: 0')
    expect(wrapper.text()).toContain('No automatic reset')
  })

  it('closes and goes to the billing page from the link under the reload', async () => {
    billing.enabled = true
    reload.getReload.mockResolvedValue({ ...reloadSettings(true), payer: 'stripe' })

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'EDU', topupAvailable: true })
    await flushPromises()
    await wrapper.get('[data-testid="link-reload-settings"]').trigger('click')

    expect(wrapper.emitted('close')).toHaveLength(1)
    expect(router.push).toHaveBeenCalledWith('/settings/billing')
  })

  it('keeps the sentence about an action for a limit that counts one', () => {
    billing.enabled = true

    const wrapper = mountModal({ limitType: 'monthly', used: 200, currentLimit: 200 })

    expect(wrapper.get('h2').text()).toBe('Monthly limit reached')
    expect(wrapper.text()).toContain("You've used all 200")
    expect(wrapper.text()).not.toContain('usage budget')
  })

  it('offers a seat the reload in place of the top-up', async () => {
    billing.enabled = true
    reload.getReload.mockResolvedValue(reloadSettings(true))

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'EDU', topupAvailable: true })
    await flushPromises()

    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €10')
    expect(wrapper.find('[data-testid="btn-topup"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('You pay that on the next page')
  })

  it('keeps the top-up for a level that is no seat', async () => {
    billing.enabled = true
    reload.getReload.mockResolvedValue(reloadSettings(false))

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'TEAM', topupAvailable: true })
    await flushPromises()

    expect(wrapper.get('[data-testid="btn-topup"]').text()).toBe('Add €100')
    expect(wrapper.find('[data-testid="btn-reload"]').exists()).toBe(false)
  })

  it('sells more usage but no plan to an account whose partner pays', async () => {
    billing.enabled = true
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: null }
    reload.getReload.mockResolvedValue(reloadSettings(false))

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'TEAM', topupAvailable: true })
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-topup"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-upgrade"]').exists()).toBe(false)
  })

  it('offers neither before the server has said which one applies', () => {
    billing.enabled = true
    reload.getReload.mockReturnValue(new Promise(() => {}))

    const wrapper = mountModal({ limitType: 'monthly', userLevel: 'EDU', topupAvailable: true })

    expect(wrapper.find('[data-testid="btn-topup"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-reload"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-upgrade"]').exists()).toBe(true)
  })

  it('asks for no reload where nothing can be paid', () => {
    reload.getReload.mockClear()

    mountModal({ limitType: 'monthly', userLevel: 'EDU', topupAvailable: true })

    expect(reload.getReload).not.toHaveBeenCalled()
  })
})
