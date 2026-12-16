import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import PlanCards from '@/components/auth/PlanCards.vue'
import type { PlanCard } from '@/composables/usePlanCards'

const PLANS: PlanCard[] = [
  { id: 'EDU', name: 'EDU', price: '€10.00 / month', lines: [] },
  { id: 'CORE', name: 'CORE', price: '€30.00 / month', lines: [] },
  { id: 'PRO', name: 'PRO', price: '€50.00 / month', lines: [] },
]

let cards: VueWrapper | null = null

function mountCards(modelValue: string | null): VueWrapper {
  cards = mount(PlanCards, {
    props: { plans: PLANS, modelValue, label: 'Plans' },
    attachTo: document.body,
  })
  return cards
}

function tabIndexes(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[role="radio"]').map((card) => card.attributes('tabindex') ?? '')
}

describe('PlanCards', () => {
  afterEach(() => {
    cards?.unmount()
    cards = null
  })

  it('lets Tab stop at the picked card only, or at the first while none is picked', () => {
    expect(tabIndexes(mountCards(null))).toEqual(['0', '-1', '-1'])
    cards?.unmount()
    expect(tabIndexes(mountCards('CORE'))).toEqual(['-1', '0', '-1'])
  })

  it('moves the choice with the arrow keys, Home and End', async () => {
    const wrapper = mountCards('CORE')
    const card = (id: string) => wrapper.get(`[data-testid="plan-${id}"]`)

    await card('CORE').trigger('keydown', { key: 'ArrowDown' })
    expect(document.activeElement).toBe(card('PRO').element)
    await card('PRO').trigger('keydown', { key: 'ArrowRight' })
    await card('EDU').trigger('keydown', { key: 'ArrowUp' })
    await card('PRO').trigger('keydown', { key: 'Home' })
    await card('EDU').trigger('keydown', { key: 'End' })
    await card('PRO').trigger('keydown', { key: 'a' })

    expect(wrapper.emitted('update:modelValue')).toEqual([
      ['PRO'],
      ['EDU'],
      ['PRO'],
      ['EDU'],
      ['PRO'],
    ])
  })
})
