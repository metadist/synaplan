import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useProjectFileActions } from '@/composables/useProjectFileActions'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { englishI18n } from './fixtures'

const calls: string[] = []
const routerPush = vi.fn(async () => {
  calls.push('push')
})
const setActiveChat = vi.fn(() => {
  calls.push('open')
})
const create = vi.fn()
const error = vi.fn()

vi.mock('vue-router', () => ({ useRouter: () => ({ push: routerPush }) }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ setActiveChat }) }))
vi.mock('@/stores/projectChats', () => ({ useProjectChatsStore: () => ({ create }) }))
vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: vi.fn(), choose: vi.fn() }),
}))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error }) }))
vi.mock('@/services/filesService', () => ({ downloadFile: vi.fn() }))

function actions(): ReturnType<typeof useProjectFileActions> {
  let api!: ReturnType<typeof useProjectFileActions>
  const Host = defineComponent({
    setup() {
      api = useProjectFileActions(() => 'p-1', {} as ProjectFiles)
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

    await actions().createWithAi('page')

    expect(create).toHaveBeenCalledWith('p-1')
    expect(setActiveChat).toHaveBeenCalledWith(42)
    expect(routerPush).toHaveBeenCalledWith({
      path: '/',
      query: { prefill: 'Create a web page about ' },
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
