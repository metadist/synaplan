import { describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { useSteadyRows } from '@/composables/useSteadyRows'
import { projectFile } from './fixtures'

const placement = (rows: { id: number; group: string | null }[]) =>
  rows.map((row) => `${row.id}:${row.group ?? '-'}`)

describe('useSteadyRows', () => {
  it('follows the server while nobody is on the list', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const steady = useSteadyRows(files)

    files.value = [projectFile({ id: 1, group: 'Photos' }), projectFile({ id: 2 })]

    expect(placement(steady.rows.value)).toEqual(['1:Photos', '2:-'])
  })

  it('keeps every row in its place while the pointer is on the list', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 }), projectFile({ id: 3 })])
    const steady = useSteadyRows(files)
    steady.onPointerEnter()

    // The server sorted two files and answers in another order.
    files.value = [
      projectFile({ id: 3, group: 'Photos' }),
      projectFile({ id: 1, group: 'Contracts', state: 'ready', summary: 'A lease' }),
      projectFile({ id: 2 }),
    ]

    expect(placement(steady.rows.value)).toEqual(['1:-', '2:-', '3:-'])
    expect(steady.rows.value[0].summary).toBe('A lease')
  })

  it('lets the rows go where they belong once the pointer leaves', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const steady = useSteadyRows(files)
    steady.onPointerEnter()
    files.value = [projectFile({ id: 2, group: 'Photos' }), projectFile({ id: 1 })]

    steady.onPointerLeave()

    expect(placement(steady.rows.value)).toEqual(['2:Photos', '1:-'])
  })

  it('shows a file that arrives meanwhile at the end, outside the groups', () => {
    const files = ref([projectFile({ id: 1, group: 'Photos' })])
    const steady = useSteadyRows(files)
    steady.onPointerEnter()

    files.value = [projectFile({ id: 9, group: 'Photos' }), projectFile({ id: 1, group: 'Photos' })]

    expect(placement(steady.rows.value)).toEqual(['1:Photos', '9:-'])
  })

  it('drops a file that left the project', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const steady = useSteadyRows(files)
    steady.onPointerEnter()

    files.value = [projectFile({ id: 2 })]

    expect(placement(steady.rows.value)).toEqual(['2:-'])
  })

  it('shows what the person moved themself at once', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const steady = useSteadyRows(files)
    steady.onPointerEnter()
    files.value = [projectFile({ id: 1, group: 'Contracts' }), projectFile({ id: 2 })]

    steady.settle()

    expect(placement(steady.rows.value)).toEqual(['1:Contracts', '2:-'])
  })

  it('holds the rows while the menu of a row is open, though it takes the pointer and the focus', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const steady = useSteadyRows(files)
    steady.onPointerEnter()
    steady.onRowMenu(true)
    steady.onPointerLeave()

    files.value = [
      projectFile({ id: 9 }),
      projectFile({ id: 2, group: 'Photos' }),
      projectFile({ id: 1 }),
    ]
    expect(placement(steady.rows.value)).toEqual(['1:-', '2:-', '9:-'])

    steady.onRowMenu(false)
    expect(placement(steady.rows.value)).toEqual(['9:-', '2:Photos', '1:-'])
  })

  it('holds the rows for the keyboard too, until the focus leaves the list', () => {
    const files = ref([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const steady = useSteadyRows(files)
    const list = document.createElement('div')
    const inside = document.createElement('button')
    list.append(inside)
    steady.onFocusIn()
    files.value = [projectFile({ id: 2, group: 'Photos' }), projectFile({ id: 1 })]

    steady.onFocusOut({ currentTarget: list, relatedTarget: inside } as unknown as FocusEvent)
    expect(placement(steady.rows.value)).toEqual(['1:-', '2:-'])

    steady.onFocusOut({ currentTarget: list, relatedTarget: null } as unknown as FocusEvent)
    expect(placement(steady.rows.value)).toEqual(['2:Photos', '1:-'])
  })
})
