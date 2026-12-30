import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useWidgetDeletion } from '@/composables/useWidgetDeletion'

const mocks = vi.hoisted(() => ({
  confirm: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  deleteWidget: vi.fn(),
  removeDeletedChat: vi.fn(),
  chats: [] as { id: number; widgetSession?: { widgetId: string } | null }[],
  pagedChats: [] as { id: number; widgetSession?: { widgetId: string } | null }[],
  archivedChats: [] as { id: number; widgetSession?: { widgetId: string } | null }[],
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, values?: { name?: string }) => (values?.name ? `${key}:${values.name}` : key),
  }),
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: mocks.confirm }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: mocks.success, error: mocks.error }),
}))
vi.mock('@/services/api/widgetsApi', () => ({ deleteWidget: mocks.deleteWidget }))
vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({
    chats: mocks.chats,
    railChats: [],
    historyChats: mocks.pagedChats,
    removeDeletedChat: mocks.removeDeletedChat,
  }),
}))
vi.mock('@/stores/chatArchive', () => ({
  useChatArchiveStore: () => ({ chats: mocks.archivedChats }),
}))

const widget = { widgetId: 'wdg_1', name: 'Shop' }

describe('useWidgetDeletion', () => {
  const reload = vi.fn().mockResolvedValue(undefined)

  beforeEach(() => {
    vi.clearAllMocks()
    mocks.confirm.mockResolvedValue(true)
    mocks.deleteWidget.mockResolvedValue(undefined)
    mocks.chats = [
      { id: 1, widgetSession: { widgetId: 'wdg_1' } },
      { id: 2, widgetSession: { widgetId: 'wdg_2' } },
      { id: 3, widgetSession: null },
      { id: 4, widgetSession: { widgetId: 'wdg_1' } },
    ]
    mocks.pagedChats = [
      { id: 4, widgetSession: { widgetId: 'wdg_1' } },
      { id: 5, widgetSession: { widgetId: 'wdg_1' } },
    ]
    mocks.archivedChats = [
      { id: 6, widgetSession: { widgetId: 'wdg_1' } },
      { id: 7, widgetSession: { widgetId: 'wdg_2' } },
    ]
  })

  it('says what goes along before it deletes', async () => {
    mocks.confirm.mockResolvedValue(false)
    await useWidgetDeletion(reload).confirmDelete(widget)

    expect(mocks.confirm).toHaveBeenCalledWith(
      expect.objectContaining({ message: 'widgets.deleteDescription:Shop', danger: true })
    )
    expect(mocks.deleteWidget).not.toHaveBeenCalled()
    expect(mocks.removeDeletedChat).not.toHaveBeenCalled()
  })

  it('takes the chats of this widget out of the chat lists, and no other', async () => {
    await useWidgetDeletion(reload).confirmDelete(widget)

    expect(mocks.deleteWidget).toHaveBeenCalledWith('wdg_1')
    expect(mocks.removeDeletedChat.mock.calls).toEqual([[1], [4], [5], [6]])
    expect(mocks.success).toHaveBeenCalledWith('widgets.deleteSuccess')
    expect(reload).toHaveBeenCalledOnce()
  })

  it('keeps the chats and says so when the widget was not deleted', async () => {
    mocks.deleteWidget.mockRejectedValue(new Error('Failed to delete widget'))
    await useWidgetDeletion(reload).confirmDelete(widget)

    expect(mocks.error).toHaveBeenCalledWith('widgets.deleteFailed')
    expect(mocks.success).not.toHaveBeenCalled()
    expect(mocks.removeDeletedChat).not.toHaveBeenCalled()
    expect(reload).not.toHaveBeenCalled()
  })
})
