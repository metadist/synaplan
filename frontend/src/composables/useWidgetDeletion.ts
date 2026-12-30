import { useI18n } from 'vue-i18n'
import { deleteWidget } from '@/services/api/widgetsApi'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { useChatsStore } from '@/stores/chats'

/**
 * Deletes a widget after a clear question: its visitor chats and uploads go
 * with it.
 *
 * The server deletes the chats in the background. The chat lists of this page
 * forget them at once, so none is left there that no longer opens.
 */
export function useWidgetDeletion(reload: () => Promise<void>) {
  const { t } = useI18n()
  const { confirm } = useDialog()
  const { success, error } = useNotification()
  const chatsStore = useChatsStore()

  async function forgetChatsOf(widgetId: string) {
    const gone = chatsStore.chats.filter((chat) => chat.widgetSession?.widgetId === widgetId)
    for (const chat of gone) {
      await chatsStore.removeDeletedChat(chat.id)
    }
  }

  async function confirmDelete(widget: { widgetId: string; name: string }) {
    const confirmed = await confirm({
      title: t('widgets.deleteTitle'),
      message: t('widgets.deleteDescription', { name: widget.name }),
      confirmText: t('widgets.deleteConfirm'),
      cancelText: t('common.cancel'),
      danger: true,
    })
    if (!confirmed) return

    try {
      await deleteWidget(widget.widgetId)
    } catch {
      error(t('widgets.deleteFailed'))
      return
    }
    success(t('widgets.deleteSuccess'))
    await Promise.all([reload(), forgetChatsOf(widget.widgetId)])
  }

  return { confirmDelete }
}
