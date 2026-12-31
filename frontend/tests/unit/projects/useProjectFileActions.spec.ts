import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { useProjectFileActions } from '@/composables/useProjectFileActions'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { ApiError } from '@/services/api/httpClient'
import { englishI18n, projectFile } from './fixtures'

const calls: string[] = []
const routerPush = vi.fn(async () => {
  calls.push('push')
})
const setActiveChat = vi.fn(() => {
  calls.push('open')
})
const create = vi.fn()
const error = vi.fn()
const { confirm, choose } = vi.hoisted(() => ({ confirm: vi.fn(), choose: vi.fn() }))
const { showSource, board, refreshProject, success, info } = vi.hoisted(() => ({
  showSource: vi.fn(),
  board: { revision: 0, on: true },
  refreshProject: vi.fn(),
  success: vi.fn(),
  info: vi.fn(),
}))

vi.mock('vue-router', () => ({ useRouter: () => ({ push: routerPush }) }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ setActiveChat }) }))
vi.mock('@/stores/projectChats', () => ({ useProjectChatsStore: () => ({ create }) }))
vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm, choose }),
}))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error, success, info }),
}))
vi.mock('@/stores/projectBoard', () => ({
  useProjectBoardStore: () => board,
  useProjectBoardSwitch: () => ({ onIn: () => board.on }),
}))
vi.mock('@/stores/projects', () => ({
  useProjectsStore: () => ({ refresh: refreshProject, projectById: (id: string) => ({ id }) }),
}))
vi.mock('@/services/api/projectsApi', () => ({ projectsApi: { showSource } }))
vi.mock('@/services/filesService', () => ({ downloadFile: vi.fn() }))

function actions(files = {} as ProjectFiles): ReturnType<typeof useProjectFileActions> {
  let api!: ReturnType<typeof useProjectFileActions>
  const Host = defineComponent({
    setup() {
      api = useProjectFileActions(() => 'p-1', files)
      return () => h('div')
    },
  })
  mount(Host, { global: { plugins: [englishI18n()] } })
  return api
}

describe('useProjectFileActions: create with AI', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    calls.length = 0
  })

  it('opens the new project chat first, then starts the sentence in the composer', async () => {
    create.mockResolvedValue({ id: 42 })

    await actions().createWithAi('slides')

    expect(create).toHaveBeenCalledWith('p-1')
    expect(setActiveChat).toHaveBeenCalledWith(42)
    expect(routerPush).toHaveBeenCalledWith({
      path: '/',
      query: { prefill: 'Create slides about ' },
    })
    // A chat that opens after the sentence would empty the composer.
    expect(calls).toEqual(['open', 'push'])
  })

  it('says so and stays on the page when the chat cannot be made', async () => {
    create.mockRejectedValue(new Error('no'))

    await actions().createWithAi('document')

    expect(routerPush).not.toHaveBeenCalled()
    expect(error).toHaveBeenCalledTimes(1)
  })
})

describe('useProjectFileActions: delete a selection', () => {
  const remove = vi.fn()
  const projectFiles = () =>
    ({
      files: ref([
        projectFile({ id: 1, name: 'mail.eml' }),
        projectFile({ id: 2, name: 'b.pdf' }),
        projectFile({ id: 3, name: 'scan.pdf', origin: 'mail', parentId: 1 }),
      ]),
      remove,
    }) as unknown as ProjectFiles

  beforeEach(() => {
    vi.clearAllMocks()
    remove.mockResolvedValue(true)
  })

  it('asks once and deletes the picked files; an attachment that was not picked stays', async () => {
    confirm.mockResolvedValue(true)

    await actions(projectFiles()).removeMany([1, 2])

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm.mock.calls[0][0]).toMatchObject({
      title: 'Delete 2 files?',
      message: '2 files will be deleted. The chats in this project can no longer use them.',
      confirmText: 'Delete',
      danger: true,
    })
    expect(remove).toHaveBeenCalledWith([1, 2])
  })

  it('deletes nothing when the question is cancelled', async () => {
    confirm.mockResolvedValue(false)

    await actions(projectFiles()).removeMany([1, 2])

    expect(remove).not.toHaveBeenCalled()
  })

  it('asks about the attachments of a single picked mail, as its row does', async () => {
    choose.mockResolvedValue('extra')

    await actions(projectFiles()).removeMany([1])

    expect(confirm).not.toHaveBeenCalled()
    expect(choose).toHaveBeenCalledTimes(1)
    expect(remove).toHaveBeenCalledWith([3, 1])
  })
})

describe('useProjectFileActions: a file somebody else added', () => {
  const remove = vi.fn()
  const addedBy = { id: 2, name: 'Ben Maler' }
  const filesOf = (...list: ReturnType<typeof projectFile>[]) =>
    ({ files: ref(list), remove }) as unknown as ProjectFiles

  beforeEach(() => {
    vi.clearAllMocks()
    confirm.mockResolvedValue(true)
  })

  it('leaves the project and is not deleted: the question says so', async () => {
    await actions(filesOf(projectFile({ id: 1, name: 'a.pdf', addedBy }))).remove(1)
    expect(confirm.mock.calls[0][0]).toMatchObject({
      title: 'Remove file from the project?',
      message:
        '“a.pdf” leaves the project and stays in the files of Ben Maler. The chats in this project can no longer use it.',
      confirmText: 'Remove from project',
    })
    expect(remove).toHaveBeenCalledWith([1])
  })

  it('says for a mixed selection what is deleted and what only leaves', async () => {
    const list = [1, 2, 3].map((id) => projectFile({ id, addedBy: id > 1 ? addedBy : null }))
    await actions(filesOf(...list)).removeMany([1, 2, 3])
    const { title, message } = confirm.mock.calls[0][0]
    expect(title).toBe('Remove 3 files from the project?')
    expect(message).toContain('will be deleted')
    expect(message).toContain('2 files were added by others.')
    expect(remove).toHaveBeenCalledWith([1, 2, 3])
  })

  it('asks about the attachments of a mail in the same words', async () => {
    choose.mockResolvedValue('confirm')
    const list = [
      projectFile({ id: 1, addedBy }),
      projectFile({ id: 3, parentId: 1, origin: 'mail', addedBy }),
    ]
    await actions(filesOf(...list)).remove(1)
    expect(choose.mock.calls[0][0]).toMatchObject({
      confirmText: 'Remove the mail only',
      extraText: 'Remove attachments too',
    })
    expect(choose.mock.calls[0][0].message).toContain('stays in the files of Ben Maler')
    expect(remove).toHaveBeenCalledWith([1])
  })
})

describe('useProjectFileActions: show a file to everyone', () => {
  const load = vi.fn()
  const filesOf = (attachments = 0) =>
    ({
      files: ref([projectFile({ id: 1, name: 'a.pdf', visibility: 'private', attachments })]),
      load,
    }) as unknown as ProjectFiles

  beforeEach(() => {
    vi.clearAllMocks()
    board.revision = 0
    confirm.mockResolvedValue(true)
    refreshProject.mockResolvedValue(true)
  })

  it('asks first, then reads the files and the board again', async () => {
    showSource.mockResolvedValue(projectFile({ id: 1 }))
    await actions(filesOf()).showToAll(1)
    expect(confirm.mock.calls[0][0].message).toContain('This cannot be undone.')
    expect(showSource).toHaveBeenCalledWith('p-1', 1)
    expect(success).toHaveBeenCalledWith('Everyone in the project sees this now.')
    expect(load).toHaveBeenCalledOnce()
    expect(board.revision).toBe(1)
  })

  it('says that the attachments of a mail go along', async () => {
    confirm.mockResolvedValue(false)
    await actions(filesOf(2)).showToAll(1)
    expect(confirm.mock.calls[0][0].message).toContain('its attachments')
    expect(showSource).not.toHaveBeenCalled()
    expect(board.revision).toBe(0)
  })

  it.each([true, false])('names the board only where there is one (%s)', async (on) => {
    board.on = on
    confirm.mockResolvedValue(false)
    await actions(filesOf()).showToAll(1)
    await actions(filesOf(2)).showToAll(1)
    for (const [asked] of confirm.mock.calls) expect(asked.message.includes('board')).toBe(on)
    board.on = true
  })

  it.each([
    ['nobody else is there any more', new ApiError(422, '', 'project_not_shared'), info],
    ['it did not work', new ApiError(500, ''), error],
  ])('says so when %s', async (_name, problem, says) => {
    showSource.mockRejectedValue(problem)
    await actions(filesOf()).showToAll(1)
    expect(says).toHaveBeenCalledOnce()
    expect(success).not.toHaveBeenCalled()
    expect(refreshProject).toHaveBeenCalledWith('p-1')
  })
})
