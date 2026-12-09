import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { useProjectFileActions } from '@/composables/useProjectFileActions'
import type { ProjectFiles } from '@/composables/useProjectFiles'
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

vi.mock('vue-router', () => ({ useRouter: () => ({ push: routerPush }) }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ setActiveChat }) }))
vi.mock('@/stores/projectChats', () => ({ useProjectChatsStore: () => ({ create }) }))
vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm, choose }),
}))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error }) }))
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
