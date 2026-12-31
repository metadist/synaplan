import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick, ref } from 'vue'
import { useProjectQuickAdd } from '@/composables/useProjectQuickAdd'
import { ApiError } from '@/services/api/httpClient'
import { browserTimezone } from '@/utils/zonedDay'
import { boardItem } from './fixtures'

const api = vi.hoisted(() => ({ quick: vi.fn() }))
vi.mock('@/services/api/projectBoardApi', () => ({ projectBoardApi: api }))

const KITCHEN = '11111111-1111-1111-1111-111111111111'
const GARDEN = '22222222-2222-2222-2222-222222222222'
const milk = boardItem({ id: 'milk', title: 'Buy milk' })

describe('the lines to add a task or a date', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    api.quick.mockReset()
    api.quick.mockResolvedValue({ items: [milk], asTyped: false })
  })

  it('sends the trimmed text with the zone of the screen, and clears the line', async () => {
    const onAdded = vi.fn()
    const quick = useProjectQuickAdd(ref(KITCHEN), onAdded)
    quick.lines.value.task.text = '  Buy milk '

    expect(await quick.submit('task')).toEqual([milk])

    expect(api.quick).toHaveBeenCalledExactlyOnceWith(
      KITCHEN,
      'task',
      'Buy milk',
      browserTimezone()
    )
    expect(onAdded).toHaveBeenCalledExactlyOnceWith([milk])
    expect(quick.lines.value.task).toMatchObject({ text: '', adding: false, added: [milk] })
  })

  it('sends nothing for an empty line, and a line only once', async () => {
    const quick = useProjectQuickAdd(ref(KITCHEN), vi.fn())
    quick.lines.value.task.text = '   '
    await quick.submit('task')
    expect(api.quick).not.toHaveBeenCalled()

    quick.lines.value.task.text = 'Buy milk'
    await Promise.all([quick.submit('task'), quick.submit('task')])
    expect(api.quick).toHaveBeenCalledOnce()
  })

  it.each([
    [new ApiError(422, 'no day', 'day_missing'), 'dayMissing'],
    [new ApiError(422, 'not read', 'not_read'), 'notRead'],
    [new ApiError(422, 'full', 'project_full'), 'projectFull'],
    [new ApiError(500, 'broken'), 'failed'],
    [new Error('offline'), 'failed'],
  ])('keeps what was typed when it could not be added (%s)', async (error, problem) => {
    api.quick.mockRejectedValue(error)
    const onAdded = vi.fn()
    const quick = useProjectQuickAdd(ref(KITCHEN), onAdded)
    quick.lines.value.date.text = 'Notary'

    expect(await quick.submit('date')).toEqual([])

    expect(quick.lines.value.date).toMatchObject({ text: 'Notary', adding: false, problem })
    expect(quick.lines.value.task.problem).toBeNull()
    expect(onAdded).not.toHaveBeenCalled()
  })

  it('leaves the other project alone when the answer comes late', async () => {
    let answer: (result: unknown) => void = () => undefined
    api.quick.mockImplementation(() => new Promise((resolve) => (answer = resolve)))
    const project = ref(KITCHEN)
    const onAdded = vi.fn()
    const quick = useProjectQuickAdd(project, onAdded)
    quick.lines.value.task.text = 'Buy milk'
    const sent = quick.submit('task')

    project.value = GARDEN
    await nextTick()
    quick.lines.value.task.text = 'Buy a rake'
    answer({ items: [milk], asTyped: false })
    await sent

    expect(onAdded).not.toHaveBeenCalled()
    expect(quick.lines.value.task).toMatchObject({ text: 'Buy a rake', added: [] })
    project.value = KITCHEN
    await nextTick()
    expect(quick.lines.value.task.text).toBe('')
  })
})
