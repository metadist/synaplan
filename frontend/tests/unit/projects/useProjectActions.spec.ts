import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { useProjectActions } from '@/composables/useProjectActions'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import type { SupportedLanguage } from '@/i18n/shared'
import { ApiError } from '@/services/api/httpClient'
import type { ProjectItem } from '@/services/api/projectsApi'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'

const api = vi.hoisted(() => ({ remove: vi.fn(), members: vi.fn(), leave: vi.fn(), get: vi.fn() }))
const dialog = vi.hoisted(() => ({
  alert: vi.fn(),
  confirm: vi.fn(),
  choose: vi.fn(),
  prompt: vi.fn(),
}))
const loadChats = vi.hoisted(() => vi.fn())
const error = vi.hoisted(() => vi.fn())
const success = vi.hoisted(() => vi.fn())

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: api }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ loadChats }) }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => dialog }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error, success }) }))
vi.mock('vue-router', () => ({
  useRouter: () => ({ currentRoute: { value: { params: {} } }, push: vi.fn() }),
}))

const project = { id: 'p1', name: 'House' } as ProjectItem

function actionsIn(locale: SupportedLanguage, chats: number) {
  useProjectChatsStore().set(
    project.id,
    Array.from({ length: chats }, (_, i) => ({ id: i + 1, title: `Chat ${i}`, updatedAt: '' }))
  )
  let actions!: ReturnType<typeof useProjectActions>
  mount(
    defineComponent({
      setup() {
        actions = useProjectActions()
        return () => h('div')
      },
    }),
    {
      global: {
        plugins: [
          createI18n({
            legacy: false,
            locale,
            messages: asI18nSchema({ [locale]: loadAllMessages(locale) }),
          }),
        ],
      },
    }
  )
  return actions
}

/** What the person reads before the project is deleted. */
async function question(locale: SupportedLanguage, chats: number): Promise<string> {
  await actionsIn(locale, chats).deleteProject(project)
  const asked = chats === 0 ? dialog.confirm : dialog.choose
  return asked.mock.calls[0][0].message
}

const LANGUAGES = ['en', 'de', 'es', 'fr', 'tr'] as const

/** The words no version of the question may lose. */
const FILES = { en: 'files', de: 'Dateien', es: 'archivos', fr: 'fichiers', tr: 'dosya' }
const FOR_GOOD = {
  en: 'cannot be undone',
  de: 'nicht rückgängig',
  es: 'No se puede deshacer',
  fr: 'irréversible',
  tr: 'geri alınamaz',
}
const BOARD = {
  en: ['tasks', 'dates', 'notes'],
  de: ['Aufgaben', 'Terminen', 'Notizen'],
  es: ['tareas', 'fechas', 'notas'],
  fr: ['tâches', 'dates', 'notes'],
  tr: ['görev', 'tarih', 'not'],
}

describe('deleting a project', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    dialog.confirm.mockResolvedValue(false)
    dialog.choose.mockResolvedValue(null)
    api.remove.mockResolvedValue(undefined)
  })

  describe.each(LANGUAGES)('says in %s', (locale) => {
    it.each([0, 1, 2, 40])('that the files go for good, with %i chats', async (chats) => {
      const message = await question(locale, chats)
      expect(message).toContain(FILES[locale])
      expect(message).toContain(FOR_GOOD[locale])
      expect(message).not.toMatch(/[{}|]/)
    })

    it.each([0, 3])(
      'that tasks, dates and notes go with them on a board, with %i chats',
      async (n) => {
        useProjectBoardSwitch().on = true
        const message = await question(locale, n)
        for (const word of [FILES[locale], ...BOARD[locale]]) expect(message).toContain(word)
      }
    )
  })

  it('names no board where there is none', async () => {
    expect(await question('en', 0)).toBe(
      'The project and its files will be deleted. This cannot be undone.'
    )
  })

  it('asks what happens to the chats, one or several', async () => {
    expect(await question('en', 1)).toBe(
      'The project and its files will be deleted. This cannot be undone. What happens to its chat?'
    )
    dialog.choose.mockClear()
    expect(await question('en', 3)).toBe(
      'The project and its files will be deleted. This cannot be undone. What happens to its 3 chats?'
    )
  })

  it('keeps the chats, deletes them too, or does nothing, as the person says', async () => {
    const { deleteProject } = actionsIn('en', 2)

    await deleteProject(project)
    expect(api.remove).not.toHaveBeenCalled()

    dialog.choose.mockResolvedValueOnce('confirm')
    await deleteProject(project)
    expect(api.remove).toHaveBeenLastCalledWith('p1', 'keep')
    expect(loadChats).not.toHaveBeenCalled()

    useProjectChatsStore().set(project.id, [{ id: 1, title: 'Chat', updatedAt: '' }])
    dialog.choose.mockResolvedValueOnce('extra')
    await deleteProject(project)
    expect(api.remove).toHaveBeenLastCalledWith('p1', 'delete')
    expect(loadChats).toHaveBeenCalledOnce()
  })

  it('says so when the project could not be deleted', async () => {
    dialog.confirm.mockResolvedValue(true)
    api.remove.mockRejectedValue(new Error('no'))
    await actionsIn('en', 0).deleteProject(project)
    expect(error).toHaveBeenCalledWith('The project could not be deleted.')
  })
})

describe('leaving a project of somebody else', () => {
  const anas = { id: 'p1', name: 'House', role: 'member' } as ProjectItem
  const me = (groups: { id: number; name: string }[]) => [{ isYou: true, groups }]

  beforeEach(() => {
    dialog.confirm.mockResolvedValue(true)
    api.leave.mockReset().mockResolvedValue(undefined)
    api.members.mockReset().mockResolvedValue(me([]))
  })

  it('says what goes along and what stays, then leaves and reads the chats again', async () => {
    await actionsIn('en', 0).leaveProject(anas)
    const { message } = dialog.confirm.mock.calls.at(-1)?.[0] ?? {}
    expect(message).toMatch(/private chats go along/)
    expect(message).toMatch(/pass to the owner/)
    expect(message).toMatch(/own library/)
    expect(api.leave).toHaveBeenCalledWith('p1')
    expect(loadChats).toHaveBeenCalled()
  })

  it('names the group that brings the person in, and does not try', async () => {
    api.members.mockResolvedValue(me([{ id: 4, name: 'Family' }]))
    await actionsIn('en', 0).leaveProject(anas)
    expect(dialog.alert.mock.calls.at(-1)?.[0].message).toContain('Family')
    expect(api.leave).not.toHaveBeenCalled()
  })

  it('names it also when the group came between the question and the answer', async () => {
    api.members.mockResolvedValueOnce(me([])).mockResolvedValue(me([{ id: 4, name: 'Work' }]))
    api.leave.mockRejectedValue(new ApiError(409, 'x', 'member_by_group'))
    await actionsIn('en', 0).leaveProject(anas)
    expect(dialog.alert.mock.calls.at(-1)?.[0].message).toContain('Work')
  })
})
