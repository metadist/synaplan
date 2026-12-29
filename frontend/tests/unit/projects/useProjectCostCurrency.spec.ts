import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useProjectCostCurrency } from '@/composables/useProjectCostCurrency'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { useProjectsStore } from '@/stores/projects'
import { boardItem } from './fixtures'

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isAuthenticated: true, user: { id: 7 } }),
}))

const cost = (n: number, amount: string, currency: string | null = null): BoardItem =>
  boardItem({
    id: `00000000-0000-4000-8000-00000000000${n}`,
    kind: 'cost',
    title: `Cost ${n}`,
    amount: amount as never,
    currency,
  })

describe('the currency of a project, read again with its costs', () => {
  let scope = effectScope()
  let refresh = vi.fn()

  function watching(items: BoardItem[]) {
    const list = ref(items)
    scope.run(() => useProjectCostCurrency(ref('p1'), { items: list } as unknown as ProjectItems))
    return list
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    refresh = vi.spyOn(useProjectsStore(), 'refresh').mockResolvedValue(undefined)
    scope = effectScope()
  })

  afterEach(() => scope.stop())

  it('reads the project again when a cost came, changed its amount or its currency, or left', async () => {
    const list = watching([])
    expect(refresh).not.toHaveBeenCalled()

    const steps = [[cost(1, '500.00')], [cost(1, '650.00')], [cost(1, '650.00', 'USD')], []]
    for (const [index, items] of steps.entries()) {
      list.value = items
      await nextTick()
      expect(refresh).toHaveBeenCalledTimes(index + 1)
      expect(refresh).toHaveBeenLastCalledWith('p1')
    }
  })

  it('leaves the project alone when something else on the board changed', async () => {
    const list = watching([cost(1, '500.00')])

    list.value = [cost(1, '500.00'), boardItem({ kind: 'task', title: 'Order tiles' })]
    await nextTick()
    list.value = [{ ...cost(1, '500.00'), title: 'Tiles' }]
    await nextTick()

    expect(refresh).not.toHaveBeenCalled()
  })
})
