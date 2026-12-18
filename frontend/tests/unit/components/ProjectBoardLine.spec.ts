import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import ProjectBoardLine from '@/components/projects/ProjectBoardLine.vue'
import { ApiError } from '@/services/api/httpClient'
import { projectBoardApi, type BoardChange, type BoardItem } from '@/services/api/projectBoardApi'
import type { ProjectChatItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useProjectBoardStore } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'
import en from '@/i18n/locales/en/chat.json'
import de from '@/i18n/locales/de/chat.json'

vi.mock('@/services/api/projectBoardApi', () => ({
  projectBoardApi: { changes: vi.fn(), undo: vi.fn(), decide: vi.fn() },
}))

const api = vi.mocked(projectBoardApi)
const PROJECT = 'b1cc6fb1'

function item(with_: Partial<BoardItem>): BoardItem {
  return {
    id: 'i1',
    kind: 'task',
    state: 'open',
    title: 'Order tiles',
    proposedChange: null,
    ...with_,
  } as BoardItem
}

function change(action: BoardChange['action'], with_: Partial<BoardItem> = {}): BoardChange {
  return {
    action,
    stage: action === 'added' || action === 'updated' ? 1 : 2,
    undone: false,
    canUndo: true,
    item: item(with_),
  }
}

async function mountLine(changes: BoardChange[], locale: 'en' | 'de' = 'en') {
  api.changes.mockResolvedValue(changes.length ? [{ messageId: 7, changes }] : [])
  const line = mount(ProjectBoardLine, {
    props: { messageId: 7, streaming: false },
    global: { plugins: [createI18n({ legacy: false, locale, messages: { en, de } })] },
  })
  await flushPromises()
  return line
}

describe('ProjectBoardLine', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setActivePinia(createPinia())
    useChatsStore().activeChatId = 31
    useProjectChatsStore().set(PROJECT, [{ id: 31 } as ProjectChatItem])
  })

  it('names what was added and changed, with one Undo', async () => {
    const line = await mountLine([
      change('added'),
      change('updated', { id: 'i2', title: 'Deposit' }),
    ])

    expect(api.changes).toHaveBeenCalledWith(PROJECT, [7])
    const written = line.get('[data-testid="project-board-written"]')
    expect(written.text()).toContain('Added to the project: Order tiles')
    expect(written.text()).toContain('Updated in the project: Deposit')
    expect(line.findAll('[data-testid="btn-project-board-undo"]')).toHaveLength(1)
  })

  it('shows nothing when the answer wrote nothing, and asks nothing outside a project', async () => {
    expect((await mountLine([])).find('[data-testid="project-board-line"]').exists()).toBe(false)

    useProjectChatsStore().set(PROJECT, [])
    api.changes.mockClear()
    await mountLine([change('added')])
    expect(api.changes).not.toHaveBeenCalled()
  })

  it('takes everything back on Undo and says what stayed', async () => {
    const line = await mountLine([change('added')])
    api.undo.mockResolvedValue({
      restored: 1,
      kept: 0,
      answers: [
        { messageId: 7, changes: [{ ...change('added', { state: 'dropped' }), undone: true }] },
      ],
    })

    await line.get('[data-testid="btn-project-board-undo"]').trigger('click')
    await flushPromises()

    expect(api.undo).toHaveBeenCalledWith(PROJECT, 7)
    expect(line.find('[data-testid="project-board-written"]').exists()).toBe(false)
    expect(line.get('[data-testid="project-board-undone"]').text()).toContain('Taken back')
  })

  it('asks before a new item is added and sends the yes', async () => {
    const line = await mountLine([change('proposed', { state: 'proposed', title: 'New sink' })])
    api.decide.mockResolvedValue(item({ state: 'open', title: 'New sink' }))

    const proposal = line.get('[data-testid="project-board-proposal"]')
    expect(proposal.text()).toContain('Add “New sink” to the project?')
    expect(line.find('[data-testid="project-board-written"]').exists()).toBe(false)
    await proposal.get('[data-testid="btn-project-board-yes"]').trigger('click')
    await flushPromises()

    expect(api.decide).toHaveBeenCalledWith(PROJECT, 'i1', { state: 'open' })
    expect(line.find('[data-testid="project-board-proposal"]').exists()).toBe(false)
    expect(line.get('[data-testid="project-board-written"]').text()).toContain('New sink')
    expect(line.find('[data-testid="btn-project-board-undo"]').exists()).toBe(false)
  })

  it('asks before an item is changed or closed and sends the no', async () => {
    const line = await mountLine([
      change('suggested', { proposedChange: { dueAt: '2027-01-15' } }),
      change('suggested', { id: 'i2', title: 'Call Vogt', proposedChange: { state: 'done' } }),
    ])
    api.decide.mockResolvedValue(item({ proposedChange: null }))

    const proposals = line.findAll('[data-testid="project-board-proposal"]')
    expect(proposals[0].text()).toContain('Change “Order tiles” to Jan 15, 2027?')
    expect(proposals[1].text()).toContain('Mark “Call Vogt” as done?')
    await proposals[0].get('[data-testid="btn-project-board-no"]').trigger('click')
    await flushPromises()

    expect(api.decide).toHaveBeenCalledWith(PROJECT, 'i1', { proposedChange: 'reject' })
    expect(line.findAll('[data-testid="project-board-proposal"]')).toHaveLength(1)
    expect(line.find('[data-testid="project-board-written"]').exists()).toBe(false)

    api.decide.mockResolvedValue(item({ id: 'i2', title: 'Call Vogt', state: 'done' }))
    await line.get('[data-testid="btn-project-board-yes"]').trigger('click')
    await flushPromises()

    expect(api.decide).toHaveBeenLastCalledWith(PROJECT, 'i2', { proposedChange: 'accept' })
    expect(line.get('[data-testid="project-board-written"]').text()).toContain(
      'Updated in the project: Call Vogt'
    )
  })

  it('speaks the language of the person', async () => {
    const line = await mountLine([change('added')], 'de')

    expect(line.text()).toContain('Zum Projekt hinzugefügt: Order tiles')
    expect(line.get('[data-testid="btn-project-board-undo"]').text()).toBe('Rückgängig')
  })

  it('stops asking once the board is off for the person', async () => {
    api.changes.mockRejectedValue(
      new ApiError(404, 'feature_not_configured', 'feature_not_configured')
    )
    const line = mount(ProjectBoardLine, {
      props: { messageId: 7, streaming: false },
      global: { plugins: [createI18n({ legacy: false, locale: 'en', messages: { en } })] },
    })
    await flushPromises()

    expect(useProjectBoardStore().off).toBe(true)
    expect(line.find('[data-testid="project-board-line"]').exists()).toBe(false)
    useProjectBoardStore().load(PROJECT, 8)
    await flushPromises()
    expect(api.changes).toHaveBeenCalledTimes(1)
  })

  it('keeps asking when only one project is gone', async () => {
    api.changes.mockRejectedValue(new ApiError(404, 'Project not found'))
    await mountLine([])
    api.changes.mockRejectedValue(new ApiError(404, 'Project not found'))
    useProjectBoardStore().load(PROJECT, 8)
    await flushPromises()

    expect(useProjectBoardStore().off).toBe(false)
    expect(api.changes).toHaveBeenCalledTimes(2)
  })

  it('looks again after a fresh answer until the board was read', async () => {
    vi.useFakeTimers()
    api.changes.mockResolvedValue([])
    const line = mount(ProjectBoardLine, {
      props: { messageId: undefined, streaming: true },
      global: { plugins: [createI18n({ legacy: false, locale: 'en', messages: { en } })] },
    })
    await line.setProps({ messageId: 7, streaming: false })
    await flushPromises()
    expect(api.changes).toHaveBeenCalledTimes(1)

    api.changes.mockResolvedValue([{ messageId: 7, changes: [change('added')] }])
    await vi.advanceTimersByTimeAsync(3000)
    expect(api.changes).toHaveBeenCalledTimes(2)
    expect(line.get('[data-testid="project-board-written"]').text()).toContain('Order tiles')

    await vi.advanceTimersByTimeAsync(30000)
    expect(api.changes).toHaveBeenCalledTimes(2)
    vi.useRealTimers()
  })
})
