import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, defineComponent, h, nextTick, ref } from 'vue'
import ProjectNotes from '@/components/projects/ProjectNotes.vue'
import { provideBoardSpot } from '@/composables/useBoardSpot'
import type { ItemsRest } from '@/composables/useProjectItemList'
import type { ProjectItems } from '@/composables/useProjectItems'
import { ApiError } from '@/services/api/httpClient'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { useProjectsStore } from '@/stores/projects'
import { boardItem, englishI18n, projectItem } from './fixtures'

const addNote = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/projectBoardApi', async (original) => ({
  ...(await original<typeof import('@/services/api/projectBoardApi')>()),
  projectBoardApi: { addNote },
}))

const KITCHEN = '11111111-1111-1111-1111-111111111111'
const GARDEN = '22222222-2222-2222-2222-222222222222'

function note(overrides: Partial<BoardItem> = {}): BoardItem {
  return boardItem({ id: 'budget', kind: 'note', title: 'The budget is 420,000 €', ...overrides })
}

function boardOf(
  items: BoardItem[],
  state: { loading?: boolean; failed?: boolean; rest?: ItemsRest } = {}
) {
  const list = ref(items)
  return {
    items: list,
    loading: ref(state.loading ?? false),
    failed: ref(state.failed ?? false),
    rest: ref<ItemsRest>(state.rest ?? null),
    busy: ref(new Set<string>()),
    openTasks: computed(() => 0),
    load: vi.fn(async () => undefined),
    arrived: vi.fn(async () => undefined),
    add: vi.fn((created: BoardItem[]) => {
      list.value = [...list.value, ...created]
    }),
    setDone: vi.fn<ProjectItems['setDone']>(async () => undefined),
    answer: vi.fn<ProjectItems['answer']>(async () => undefined),
    answerAll: vi.fn<ProjectItems['answerAll']>(async () => undefined),
    remove: vi.fn<ProjectItems['remove']>(async (item) => {
      list.value = list.value.filter((other) => other.id !== item.id)
    }),
    edit: vi.fn<ProjectItems['edit']>(async (item, fields) => {
      list.value = list.value.map((other) =>
        other.id === item.id ? { ...other, ...fields } : other
      )
      return true
    }),
    savesDates: computed(() => false),
    saveDate: vi.fn(async () => undefined),
    onlyMine: vi.fn<ProjectItems['onlyMine']>(() => false),
    showToAll: vi.fn<ProjectItems['showToAll']>(async () => undefined),
  } satisfies ProjectItems
}

function mountNotes(board: ProjectItems) {
  return mount(ProjectNotes, {
    attachTo: document.body,
    props: { projectId: KITCHEN, board },
    global: { plugins: [englishI18n()] },
  })
}

const id = (name: string) => `[data-testid="${name}"]`
const row = (name: string) => id(`item-project-board-${name}`)
const focused = () => document.activeElement?.getAttribute('data-testid')

describe('the notes of a project', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    document.body.innerHTML = ''
    addNote.mockReset()
  })

  it('lists the notes only, the newest first', () => {
    const w = mountNotes(
      boardOf([
        note({ id: 'old', createdAt: '2026-12-01T09:00:00+00:00' }),
        note({ id: 'new', title: 'No gas', createdAt: '2026-12-03T09:00:00+00:00' }),
        boardItem({ id: 'task' }),
        note({ id: 'gone', state: 'dropped' }),
      ])
    )

    const rows = w.findAll('[data-testid^="item-project-board-"]')
    expect(rows.map((el) => el.attributes('data-testid'))).toEqual([
      'item-project-board-new',
      'item-project-board-old',
    ])
  })

  it('names who said it, when and in which chat, and opens that chat', async () => {
    const w = mountNotes(boardOf([note({ sourceChat: { id: 12, title: 'Offers' } })]))

    expect(w.get(id('text-project-note-source')).text()).toMatch(/^You · .*1.*“Offers”$/s)
    await w.get(id('btn-project-note-chat')).trigger('click')
    expect(w.emitted('openChat')).toEqual([[12]])
  })

  it('does not call a line of a pasted text the words of the person', () => {
    const w = mountNotes(boardOf([note({ sourceKind: 'file' })]))

    expect(w.get(id('text-project-note-source')).text()).toContain('From a pasted text or a file')
    expect(w.find(id('btn-project-note-chat')).exists()).toBe(false)
  })

  it('names the file a note was read from and opens it', async () => {
    const w = mountNotes(
      boardOf([note({ sourceKind: 'file', sourceFile: { id: 7, name: 'Offer.pdf' } })])
    )

    expect(w.get(id('text-project-note-source')).text()).toMatch(/^From a file · .*“Offer.pdf”$/s)
    await w.get(id('btn-project-note-file')).trigger('click')
    expect(w.emitted('openFile')).toEqual([[7]])
  })

  it('says so when nothing is noted, while loading and when the list failed', async () => {
    expect(mountNotes(boardOf([])).get(id('text-project-notes-empty')).text()).toContain(
      'Nothing noted yet'
    )
    const loading = mountNotes(boardOf([], { loading: true }))
    expect(loading.text()).toContain('Loading')
    expect(loading.find(id('text-project-notes-empty')).exists()).toBe(false)

    const board = boardOf([], { failed: true })
    const failed = mountNotes(board)
    expect(failed.find(id('input-project-note')).exists()).toBe(false)
    await failed.get(id('btn-project-notes-retry')).trigger('click')
    expect(board.load).toHaveBeenCalledOnce()
  })

  it('does not count the notes, or say there are none, before all of them are there', async () => {
    const board = boardOf([note(), note({ id: 'asks', state: 'proposed' })], { rest: 'loading' })
    const w = mountNotes(board)
    const heads = () => w.findAll('h3').map((head) => head.text())
    expect(heads()).toEqual(['To confirm · 1', 'Notes'])
    expect(w.get(id('text-project-items-rest')).text()).toBe('Loading more entries …')

    board.rest.value = null
    await flushPromises()
    expect(heads()).toEqual(['To confirm · 1', 'Notes · 1'])

    const none = mountNotes(boardOf([], { rest: 'loading' }))
    expect(none.find(id('text-project-notes-empty')).exists()).toBe(false)

    const failed = boardOf([], { rest: 'failed' })
    await mountNotes(failed).get(id('btn-project-items-rest-retry')).trigger('click')
    expect(failed.load).toHaveBeenCalledOnce()
  })

  const many = Array.from({ length: 120 }, (_, i) =>
    note({
      id: `n${i}`,
      createdAt: `2026-12-01T${String(23 - Math.floor(i / 60))}:${String(59 - (i % 60)).padStart(2, '0')}:00+00:00`,
    })
  )

  it('names no number of kept notes before all of them are there', () => {
    const all = (board: ProjectItems) => mountNotes(board).get(id('btn-project-rows-all')).text()
    expect(all(boardOf(many, { rest: 'loading' }))).toBe('Show all')
    expect(all(boardOf(many))).toBe('Show all 120')
  })

  it('opens a long list for a note that got its yes, and the keyboard goes with it', async () => {
    const old = note({ id: 'old', state: 'proposed', createdAt: '2026-11-01T09:00:00+00:00' })
    const board = boardOf([...many, old])
    board.answer.mockImplementation(async () => {
      board.items.value = [...many, { ...old, state: 'open' }]
    })
    const w = mountNotes(board)
    const add = w.get(`${row('old')} ${id('btn-project-item-add')}`)

    ;(add.element as HTMLElement).focus()
    await add.trigger('click')
    await flushPromises()

    const there = w.get(`${id('group-project-notes-kept')} ${row('old')}`)
    expect(there.element.contains(document.activeElement)).toBe(true)
  })

  it('opens a long list for a note that was asked for', async () => {
    let spot: ReturnType<typeof provideBoardSpot> | undefined
    const w = mount(
      defineComponent({
        setup() {
          spot = provideBoardSpot()
          return () => h(ProjectNotes, { projectId: KITCHEN, board: boardOf(many) })
        },
      }),
      { global: { plugins: [englishI18n()] } }
    )
    expect(w.findAll('[data-testid^="item-project-board-"]')).toHaveLength(100)

    if (spot) spot.value = many[110]
    await nextTick()
    expect(w.find(row('n110')).exists()).toBe(true)
  })

  it('adds a note as typed, empties the line and keeps the keyboard in it', async () => {
    addNote.mockResolvedValue(note({ id: 'new', title: 'No gas' }))
    const board = boardOf([])
    const w = mountNotes(board)

    await w.get(id('input-project-note')).setValue('  No gas ')
    await w.get(id('form-project-note')).trigger('submit')
    await flushPromises()

    expect(addNote).toHaveBeenCalledExactlyOnceWith(KITCHEN, 'No gas')
    expect(w.find(row('new')).exists()).toBe(true)
    expect((w.get(id('input-project-note')).element as HTMLInputElement).value).toBe('')
    expect(w.get(id('text-project-note-status')).text()).toBe('Added: No gas')
    expect(focused()).toBe('input-project-note')
  })

  it('does not cut a correction that is too long, and says how long it is', async () => {
    const board = boardOf([note()])
    const w = mountNotes(board)
    await w.get(id('btn-project-note-edit')).trigger('click')
    const detail = w.get(id('input-project-note-detail'))

    await detail.setValue('😀'.repeat(1000))
    expect(w.find(id('text-project-note-detail-problem')).exists()).toBe(false)

    await detail.setValue('x'.repeat(1001))
    expect((detail.element as HTMLTextAreaElement).value).toHaveLength(1001)
    expect(w.get(id('text-project-note-detail-problem')).text()).toBe(
      'At most 1000 characters, this is 1001.'
    )
    expect(w.get(id('btn-project-note-save')).attributes('disabled')).toBeDefined()
    await w.get(id('form-project-note-edit')).trigger('submit')
    expect(board.edit).not.toHaveBeenCalled()

    await detail.setValue('Kitchen only')
    await w.get(id('input-project-note-title')).setValue('x'.repeat(201))
    expect(w.get(id('text-project-note-title-problem')).text()).toContain('201')
    await w.get(id('input-project-note-title')).setValue('The budget')
    await w.get(id('form-project-note-edit')).trigger('submit')
    expect(board.edit).toHaveBeenCalledOnce()
  })

  it('keeps what was typed when it could not be added, and says why', async () => {
    addNote.mockRejectedValueOnce(new ApiError(422, 'full', 'project_full'))
    const w = mountNotes(boardOf([]))
    const field = w.get(id('input-project-note'))
    const submit = async () => {
      await w.get(id('form-project-note')).trigger('submit')
      await flushPromises()
    }

    await field.setValue('No gas')
    await submit()
    expect(w.get(id('text-project-note-problem')).text()).toContain('This project is full')
    expect((field.element as HTMLInputElement).value).toBe('No gas')

    addNote.mockRejectedValueOnce(new Error('offline'))
    await submit()
    expect(w.get(id('text-project-note-problem')).text()).toContain('Could not add')

    addNote.mockClear()
    await field.setValue('x'.repeat(201))
    await submit()
    expect(w.get(id('text-project-note-problem')).text()).toContain('at most 200 characters')
    expect(addNote).not.toHaveBeenCalled()
  })

  it('keeps the line of each project to itself', async () => {
    const w = mountNotes(boardOf([]))
    await w.get(id('input-project-note')).setValue('Kitchen words')

    await w.setProps({ projectId: GARDEN })
    expect((w.get(id('input-project-note')).element as HTMLInputElement).value).toBe('')
    await w.setProps({ projectId: KITCHEN })
    expect((w.get(id('input-project-note')).element as HTMLInputElement).value).toBe(
      'Kitchen words'
    )
  })

  it('corrects a note in place and gives the keyboard back', async () => {
    const board = boardOf([note()])
    const w = mountNotes(board)

    await w.get(id('btn-project-note-edit')).trigger('click')
    await flushPromises()
    expect(focused()).toBe('input-project-note-title')
    await w.get(id('input-project-note-title')).setValue('The budget is 380,000 €')
    await w.get(id('input-project-note-detail')).setValue(' with the notary ')
    await w.get(id('form-project-note-edit')).trigger('submit')
    await flushPromises()

    expect(board.edit).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ id: 'budget' }), {
      title: 'The budget is 380,000 €',
      detail: 'with the notary',
    })
    expect(w.get(row('budget')).text()).toContain('380,000 €')
    expect(focused()).toBe('btn-project-note-edit')
  })

  it('asks the server for nothing when a correction changes nothing or is cancelled', async () => {
    const board = boardOf([note()])
    const w = mountNotes(board)

    await w.get(id('btn-project-note-edit')).trigger('click')
    await w.get(id('form-project-note-edit')).trigger('submit')
    await flushPromises()
    await w.get(id('btn-project-note-edit')).trigger('click')
    await w.get(id('input-project-note-title')).setValue('Other')
    await w.get(id('form-project-note-edit')).trigger('keydown', { key: 'Escape' })
    await flushPromises()

    expect(board.edit).not.toHaveBeenCalled()
    expect(w.get(row('budget')).text()).toContain('420,000 €')
  })

  it('keeps the correction in the form when it was not stored', async () => {
    const board = boardOf([note()])
    board.edit.mockResolvedValue(false)
    const w = mountNotes(board)

    await w.get(id('btn-project-note-edit')).trigger('click')
    await w.get(id('input-project-note-title')).setValue('Other')
    await w.get(id('form-project-note-edit')).trigger('submit')
    await flushPromises()

    expect((w.get(id('input-project-note-title')).element as HTMLInputElement).value).toBe('Other')
  })

  it('removes a note and moves the keyboard to the next one, at last to the line', async () => {
    const w = mountNotes(boardOf([note({ id: 'a' }), note({ id: 'b' })]))
    const cross = (name: string) => w.get(`${row(name)} ${id('btn-project-item-remove')}`)

    ;(cross('a').element as HTMLElement).focus()
    await cross('a').trigger('click')
    await flushPromises()
    expect(w.get(row('b')).element.contains(document.activeElement)).toBe(true)

    ;(cross('b').element as HTMLElement).focus()
    await cross('b').trigger('click')
    await flushPromises()
    expect(focused()).toBe('input-project-note')
  })

  it('asks about a note the AI proposed and about a change it proposed', async () => {
    const board = boardOf([
      note({ id: 'maybe', title: 'Maybe no gas', state: 'proposed' }),
      note({ proposedChange: { title: 'The budget is 400,000 €' } }),
    ])
    const w = mountNotes(board)

    expect(w.get(id('group-project-notes-proposed')).text()).toContain('To confirm · 1')
    expect(w.find(`${row('maybe')} ${id('btn-project-note-edit')}`).exists()).toBe(false)
    await w.get(`${row('maybe')} ${id('btn-project-item-add')}`).trigger('click')
    await w.get(`${row('maybe')} ${id('btn-project-item-remove')}`).trigger('click')
    expect(w.get(`${row('budget')} ${id('text-project-item-proposal')}`).text()).toContain(
      'Proposed change: The budget is 400,000 €.'
    )
    await w.get(`${row('budget')} ${id('btn-project-item-no')}`).trigger('click')
    await flushPromises()

    expect(board.answer.mock.calls.map(([item, yes]) => [item.id, yes])).toEqual([
      ['maybe', true],
      ['maybe', false],
      ['budget', false],
    ])
  })

  it('has no remove button on the note of somebody else in a project of somebody else', () => {
    useProjectsStore().projects = [projectItem({ id: KITCHEN, role: 'member' })]
    const mine = boardItem({ id: 'mine', kind: 'note', mine: true })
    const theirs = boardItem({ id: 'theirs', kind: 'note', mine: false })
    const wrapper = mountNotes(boardOf([mine, theirs]))

    expect(wrapper.get(row('mine')).find(id('btn-project-item-remove')).exists()).toBe(true)
    expect(wrapper.get(row('theirs')).find(id('btn-project-item-remove')).exists()).toBe(false)
    expect(wrapper.get(row('theirs')).get(id('text-project-note-source')).text()).not.toContain(
      'You'
    )
    wrapper.unmount()
  })

  it('names who else wrote a note, also when that account is gone', () => {
    const by = (name: string | null) => ({ mine: false, addedBy: { id: 2, name } })
    const wrapper = mountNotes(
      boardOf([note({ id: 'ben', ...by('Ben Maler') }), note({ id: 'gone', ...by(null) })])
    )
    const line = (name: string) => wrapper.get(row(name)).get(id('text-project-note-source')).text()
    expect(line('ben')).toContain('Ben Maler · ')
    expect(line('gone')).toContain('Former member · ')
    wrapper.unmount()
  })

  it('names nobody else while sharing is switched off', () => {
    useProjectsStore().projects = [projectItem({ id: KITCHEN, shared: true, sharing: false })]
    const theirs = note({ id: 'ben', mine: false, addedBy: { id: 2, name: 'Ben Maler' } })
    const wrapper = mountNotes(boardOf([theirs]))
    const line = wrapper.get(row('ben')).get(id('text-project-note-source')).text()
    expect(line).not.toContain('Ben Maler')
    expect(line).not.toContain('You')
    wrapper.unmount()
  })

  it('says which note only the person sees, and shows it to everyone', async () => {
    const board = boardOf([note({ id: 'private' }), note({ id: 'open' })])
    board.onlyMine.mockImplementation((item) => item.id === 'private')
    const wrapper = mountNotes(board)
    expect(wrapper.get(row('open')).find(id('text-project-only-you')).exists()).toBe(false)
    await wrapper.get(row('private')).get(id('btn-project-show-to-all')).trigger('click')
    expect(board.showToAll.mock.calls[0][0].id).toBe('private')
    wrapper.unmount()
  })
})
