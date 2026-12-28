import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { h } from 'vue'
import ProjectRows from '@/components/projects/ProjectRows.vue'
import { englishI18n } from './fixtures'

const ALL = '[data-testid="btn-project-rows-all"]'

const rowsOf = (count: number) => Array.from({ length: count }, (_, i) => ({ id: i + 1 }))

function mountRows(count: number, wanted?: number[]) {
  return mount(ProjectRows, {
    props: { rows: rowsOf(count), wanted },
    slots: {
      default: ({ row }: { row: { id: string | number } }) =>
        h('li', { class: 'row' }, `${row.id}`),
    },
    attachTo: document.body,
    global: { plugins: [englishI18n()] },
  })
}

describe('the rows of a group', () => {
  it('are all there up to a hundred', () => {
    const w = mountRows(100)
    expect(w.findAll('.row')).toHaveLength(100)
    expect(w.find(ALL).exists()).toBe(false)
    w.unmount()
  })

  it('start with a hundred of more, and a button brings the others', async () => {
    const w = mountRows(103)
    expect(w.findAll('.row')).toHaveLength(100)
    expect(w.get(ALL).text()).toBe('Show all 103')

    await w.get(ALL).trigger('click')

    expect(w.findAll('.row')).toHaveLength(103)
    expect(w.find(ALL).exists()).toBe(false)
    // The button is gone: the keyboard goes on where the new rows begin.
    expect(document.activeElement?.textContent).toBe('101')
    w.unmount()
  })

  it('name no number while more of them may come', async () => {
    const w = mountRows(103)
    await w.setProps({ partial: true })
    expect(w.get(ALL).text()).toBe('Show all')
    w.unmount()
  })

  it('stay open when the list changes', async () => {
    const w = mountRows(103)
    await w.get(ALL).trigger('click')
    await w.setProps({ rows: rowsOf(120) })
    expect(w.findAll('.row')).toHaveLength(120)
    w.unmount()
  })

  it('open for a wanted row behind the button, also one that comes later', async () => {
    const w = mountRows(150, [140])
    expect(w.findAll('.row')).toHaveLength(150)
    w.unmount()

    const later = mountRows(150, [3])
    expect(later.findAll('.row')).toHaveLength(100)
    await later.setProps({ rows: rowsOf(151), wanted: [151] })
    expect(later.findAll('.row')).toHaveLength(151)
    later.unmount()
  })
})
