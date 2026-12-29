import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useProjectCostCurrency } from '@/composables/useProjectCostCurrency'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { projectsApi } from '@/services/api/projectsApi'
import { useProjectBoardStore } from '@/stores/projectBoard'
import { useProjectsStore } from '@/stores/projects'
import { boardItem, projectItem } from './fixtures'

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
  const project = projectItem({ currency: 'USD' })
  const other = projectItem({ id: '00000000-0000-4000-8000-0000000000bb', name: 'Garden' })
  const get = vi.spyOn(projectsApi, 'get')
  let scope = effectScope()

  function watching(items: BoardItem[]) {
    const list = ref(items)
    scope.run(() =>
      useProjectCostCurrency(ref(project.id), { items: list } as unknown as ProjectItems)
    )
    return list
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    useProjectsStore().projects = [other, project]
    get.mockReset().mockResolvedValue({ ...project, currency: 'EUR' })
    scope = effectScope()
  })

  afterEach(() => scope.stop())

  it('reads the project again when a cost came, changed its amount or its currency, or left', async () => {
    const list = watching([])
    expect(get).not.toHaveBeenCalled()

    const steps = [[cost(1, '500.00')], [cost(1, '650.00')], [cost(1, '650.00', 'USD')], []]
    for (const [index, items] of steps.entries()) {
      list.value = items
      await nextTick()
      expect(get).toHaveBeenCalledTimes(index + 1)
      expect(get).toHaveBeenLastCalledWith(project.id)
    }
  })

  it('shows the currency the server has now, and leaves the list in its order', async () => {
    const list = watching([])

    list.value = [cost(1, '500.00')]
    await flushPromises()

    const store = useProjectsStore()
    expect(store.projectById(project.id)?.currency).toBe('EUR')
    expect(store.projects.map((one) => one.id)).toEqual([other.id, project.id])
  })

  it('leaves the project alone when something else on the board changed', async () => {
    const list = watching([cost(1, '500.00')])

    list.value = [cost(1, '500.00'), boardItem({ kind: 'task', title: 'Order tiles' })]
    await nextTick()
    list.value = [{ ...cost(1, '500.00'), title: 'Tiles' }]
    await nextTick()

    expect(get).not.toHaveBeenCalled()
  })

  it('reads the project again when an answer, a file or an undo wrote on a board with costs, even where the costs look the same', async () => {
    const list = watching([cost(1, '500.00', 'USD')])
    const board = useProjectBoardStore()

    // "500" became "500 USD" in a project whose costs read in USD already: the project has a currency now.
    board.revision++
    list.value = [cost(1, '500.00', 'USD')]
    await nextTick()
    expect(get).toHaveBeenCalledTimes(1)

    // The same list once more, and nothing was written since.
    list.value = [cost(1, '500.00', 'USD')]
    await nextTick()
    expect(get).toHaveBeenCalledTimes(1)
  })

  it('does not read the project for a board without costs', async () => {
    const list = watching([boardItem({ kind: 'task', title: 'Order tiles' })])

    useProjectBoardStore().revision++
    list.value = [boardItem({ kind: 'task', title: 'Order tiles' })]
    await nextTick()

    expect(get).not.toHaveBeenCalled()
  })

  it('counts only the read that began last when two are under way', async () => {
    const list = watching([])
    const store = useProjectsStore()
    const answers: ((currency: string) => void)[] = []
    get.mockImplementation(
      () => new Promise((resolve) => answers.push((currency) => resolve({ ...project, currency })))
    )

    list.value = [cost(1, '500.00', 'CHF')]
    await nextTick()
    list.value = []
    await nextTick()
    expect(answers).toHaveLength(2)

    // The undo is answered first, the read from before it last.
    answers[1]('USD')
    await flushPromises()
    answers[0]('CHF')
    await flushPromises()

    expect(store.projectById(project.id)?.currency).toBe('USD')
  })

  it('leaves a currency the person picked while the read was under way', async () => {
    const list = watching([])
    const store = useProjectsStore()
    let answer: (currency: string) => void = () => {}
    get.mockImplementation(
      () => new Promise((resolve) => (answer = (currency) => resolve({ ...project, currency })))
    )

    list.value = [cost(1, '500.00')]
    await nextTick()
    store.projects = store.projects.map((one) =>
      one.id === project.id ? { ...one, currency: 'GBP' } : one
    )
    answer('USD')
    await flushPromises()

    expect(store.projectById(project.id)?.currency).toBe('GBP')
  })

  it('keeps what is there when the read fails or the project left the list meanwhile', async () => {
    const list = watching([])
    const store = useProjectsStore()

    get.mockRejectedValueOnce(new Error('offline'))
    list.value = [cost(1, '500.00')]
    await flushPromises()
    expect(store.projectById(project.id)?.currency).toBe('USD')

    store.projects = [other]
    list.value = [cost(1, '650.00')]
    await flushPromises()
    expect(store.projects.map((one) => one.id)).toEqual([other.id])
  })
})
