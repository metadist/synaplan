/**
 * Which account gets a seat's budget on the usage and the plan page: only
 * one the server says reloads, and never at the price of an error on a page
 * that worked without it.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useSeatBudget } from '@/composables/useSeatBudget'

const api = vi.hoisted(() => ({ getReload: vi.fn(), getBudget: vi.fn() }))
const billing = vi.hoisted(() => ({ enabled: true }))

vi.mock('@/services/api/subscriptionApi', () => ({ subscriptionApi: api }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing }) }))

describe('useSeatBudget', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    billing.enabled = true
    api.getReload.mockResolvedValue({ seat_budget: true, replaces_topup: true, auto: false })
    api.getBudget.mockResolvedValue({ remaining: '3.00' })
  })

  it('holds the budget and the reload settings of an account on a seat', async () => {
    const seat = useSeatBudget()

    await seat.load()

    expect(seat.budget.value).toEqual({ remaining: '3.00' })
    expect(seat.reload.value).toEqual({ seat_budget: true, replaces_topup: true, auto: false })
    expect(seat.settled.value).toBe(true)
  })

  it('holds the budget of a seat that somebody else bills, which is offered no reload', async () => {
    api.getReload.mockResolvedValue({ seat_budget: true, replaces_topup: false })
    const seat = useSeatBudget()

    await seat.load()

    expect(seat.budget.value).toEqual({ remaining: '3.00' })
  })

  it('stays empty for an account that is not on a seat', async () => {
    api.getReload.mockResolvedValue({ seat_budget: false, replaces_topup: false })
    const seat = useSeatBudget()

    await seat.load()

    expect(seat.budget.value).toBeNull()
    expect(seat.reload.value).toBeNull()
    expect(seat.settled.value).toBe(true)
  })

  it('asks the server nothing on an install without billing', async () => {
    billing.enabled = false
    const seat = useSeatBudget()

    await seat.load()

    expect(api.getReload).not.toHaveBeenCalled()
    expect(seat.budget.value).toBeNull()
    expect(seat.settled.value).toBe(true)
  })

  it('stays empty and settles when the read fails', async () => {
    api.getBudget.mockRejectedValue(new Error('offline'))
    const seat = useSeatBudget()

    await expect(seat.load()).resolves.toBeUndefined()

    expect(seat.budget.value).toBeNull()
    expect(seat.reload.value).toBeNull()
    expect(seat.settled.value).toBe(true)
  })
})
