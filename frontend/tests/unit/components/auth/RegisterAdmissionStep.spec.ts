import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { start, config } = vi.hoisted(() => ({
  start: vi.fn(),
  config: { payFirst: true },
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ replace: vi.fn(), resolve: (path: string) => ({ href: path }) }),
}))

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ auth: { payFirst: config.payFirst } }),
  ApiError: class ApiError extends Error {
    constructor(
      public status: number,
      message: string,
      public code?: string
    ) {
      super(message)
    }
  },
}))

vi.mock('@/services/api/checkoutApi', () => ({
  checkoutApi: { start },
}))

vi.mock('@/composables/useSignupChallenge', () => ({
  useSignupChallenge: () => ({ getToken: vi.fn().mockResolvedValue('challenge') }),
}))

import RegisterAdmissionStep from '@/components/auth/RegisterAdmissionStep.vue'
import type { PlanCard } from '@/composables/usePlanCards'
import { ApiError } from '@/services/api/httpClient'

const PLANS: PlanCard[] = [
  {
    id: 'EDU',
    name: 'EDU',
    price: '€10.00 / month',
    lines: ['€3.00 of usage', 'Frontier models: GPT-6 Luna'],
  },
  { id: 'CORE', name: 'CORE', price: '€30.00 / month', lines: ['€10.00 of usage'] },
]

function mountStep(props: Partial<{ native: boolean; initialPlan: string | null }> = {}) {
  return mount(RegisterAdmissionStep, {
    props: { plans: PLANS, native: false, initialPlan: null, ...props },
  })
}

describe('RegisterAdmissionStep', () => {
  beforeEach(() => {
    config.payFirst = true
    start.mockReset()
  })

  it('says on each card what the plan includes', () => {
    const step = mountStep()

    const edu = step.get('[data-testid="plan-EDU"]')
    expect(edu.text()).toContain('€10.00 / month')
    expect(edu.findAll('[data-testid="plan-line"]').map((line) => line.text())).toEqual([
      '€3.00 of usage',
      'Frontier models: GPT-6 Luna',
    ])
  })

  it('goes from a picked plan straight to the payment page where pay first is on', async () => {
    start.mockResolvedValue({ success: true, checkoutUrl: 'https://checkout.stripe.test/s/2' })
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const step = mountStep()
    expect(step.find('[data-testid="start-email"]').exists()).toBe(false)

    await step.get('[data-testid="plan-CORE"]').trigger('click')

    // No register form in between: the address, then the payment page.
    expect(step.find('[data-testid="btn-admission-continue"]').exists()).toBe(false)
    await step.get('[data-testid="start-email"]').setValue('ada@example.com')
    await step.get('[data-testid="start-form"]').trigger('submit')
    await flushPromises()

    expect(start).toHaveBeenCalledWith('ada@example.com', 'CORE', 'challenge')
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/s/2')
    expect(step.emitted('continue')).toBeUndefined()
    vi.unstubAllGlobals()
  })

  it('drops a payment page still under way when another plan is picked', async () => {
    let answer: (value: { success: boolean; checkoutUrl: string }) => void = () => undefined
    start.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const step = mountStep()

    await step.get('[data-testid="plan-CORE"]').trigger('click')
    await step.get('[data-testid="start-email"]').setValue('ada@example.com')
    await step.get('[data-testid="start-form"]').trigger('submit')
    await flushPromises()
    await step.get('[data-testid="plan-EDU"]').trigger('click')
    answer({ success: true, checkoutUrl: 'https://checkout.stripe.test/core' })
    await flushPromises()

    expect(start).toHaveBeenCalledWith('ada@example.com', 'CORE', 'challenge')
    expect(assign).not.toHaveBeenCalled()
    expect(step.get('[data-testid="start-continue"]').attributes('disabled')).toBeUndefined()
    vi.unstubAllGlobals()
  })

  it('asks for the next payment page only after the one before has its answer', async () => {
    const answers: Array<(value: { success: boolean; checkoutUrl: string }) => void> = []
    start.mockImplementation(() => new Promise((resolve) => answers.push(resolve)))
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const step = mountStep()

    await step.get('[data-testid="plan-CORE"]').trigger('click')
    await step.get('[data-testid="start-email"]').setValue('ada@example.com')
    await step.get('[data-testid="start-form"]').trigger('submit')
    await flushPromises()
    await step.get('[data-testid="plan-EDU"]').trigger('click')
    await step.get('[data-testid="start-form"]').trigger('submit')
    await flushPromises()

    // Each answer sets the nonce cookie the welcome page signs in with, so
    // the request for EDU waits until the one for CORE has its answer.
    expect(start).toHaveBeenCalledTimes(1)
    answers[0]?.({ success: true, checkoutUrl: 'https://checkout.stripe.test/core' })
    await flushPromises()
    expect(start).toHaveBeenCalledTimes(2)
    expect(start).toHaveBeenLastCalledWith('ada@example.com', 'EDU', 'challenge')
    answers[1]?.({ success: true, checkoutUrl: 'https://checkout.stripe.test/edu' })
    await flushPromises()

    expect(assign).toHaveBeenCalledTimes(1)
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/edu')
    vi.unstubAllGlobals()
  })

  it('does not take a plan to the register form while the cards are still loading', async () => {
    const step = mount(RegisterAdmissionStep, {
      props: { plans: [], native: false, initialPlan: 'CORE' },
    })

    const next = step.get('[data-testid="btn-admission-continue"]')
    expect(next.attributes('disabled')).toBeDefined()
    await step.setProps({ plans: PLANS })

    expect(step.get('[data-testid="plan-CORE"]').attributes('aria-checked')).toBe('true')
    expect(step.find('[data-testid="start-email"]').exists()).toBe(true)
    expect(step.find('[data-testid="btn-admission-continue"]').exists()).toBe(false)
  })

  it('drops it too when an invitation code takes the form away', async () => {
    let answer: (value: { success: boolean; checkoutUrl: string }) => void = () => undefined
    start.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const step = mountStep({ initialPlan: 'CORE' })

    await step.get('[data-testid="start-email"]').setValue('ada@example.com')
    await step.get('[data-testid="start-form"]').trigger('submit')
    await flushPromises()
    await step.get('[data-testid="input-invitation-code"]').setValue('FRIENDS-2026')
    answer({ success: true, checkoutUrl: 'https://checkout.stripe.test/core' })
    await flushPromises()

    expect(assign).not.toHaveBeenCalled()
    vi.unstubAllGlobals()
  })

  it('loads the register page afresh when pay first was switched off meanwhile', async () => {
    start.mockRejectedValue(new ApiError(409, 'Pay first is off', 'PAY_FIRST_OFF'))
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const step = mountStep({ initialPlan: 'EDU' })

    await step.get('[data-testid="start-email"]').setValue('ada@example.com')
    await step.get('[data-testid="start-form"]').trigger('submit')
    await flushPromises()

    expect(assign).toHaveBeenCalledWith('/register')
    vi.unstubAllGlobals()
  })

  it('takes an invitation code to the register form instead', async () => {
    const step = mountStep({ initialPlan: 'EDU' })
    expect(step.find('[data-testid="start-email"]').exists()).toBe(true)

    await step.get('[data-testid="input-invitation-code"]').setValue('FRIENDS-2026')

    expect(step.find('[data-testid="start-email"]').exists()).toBe(false)
    expect(step.find('[role="radio"][aria-checked="true"]').exists()).toBe(false)
    await step.get('[data-testid="btn-admission-continue"]').trigger('click')
    expect(step.emitted('continue')).toEqual([[{ plan: null, code: 'FRIENDS-2026' }]])
  })

  it('keeps the register form after a plan where pay first is off', async () => {
    config.payFirst = false
    const step = mountStep()

    await step.get('[data-testid="plan-EDU"]').trigger('click')

    expect(step.find('[data-testid="start-email"]').exists()).toBe(false)
    await step.get('[data-testid="btn-admission-continue"]').trigger('click')
    expect(step.emitted('continue')).toEqual([[{ plan: 'EDU', code: '' }]])
    expect(start).not.toHaveBeenCalled()
  })

  it('asks the app for a code only', () => {
    const step = mountStep({ native: true })

    expect(step.find('[role="radio"]').exists()).toBe(false)
    expect(step.find('[data-testid="input-invitation-code"]').exists()).toBe(true)
  })
})
