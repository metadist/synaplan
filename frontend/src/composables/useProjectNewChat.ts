import { nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { newChatOpening, openNewChat } from '@/composables/useNewChatOpening'
import { useNotification } from '@/composables/useNotification'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'

export interface ProjectNewChatOptions {
  projectId: () => string
  /** The page start opens a chat of its own: the new one comes after it. */
  booted: () => Promise<void>
  /** Puts a chat on screen in place of the one before. */
  show: (chatId: number) => void
}

/**
 * New chat on a project page. The server makes the chat, and that can take a
 * while. Until it is there the page says so, the chat before is out of sight,
 * and the composer keeps what is typed for the new one (`newChatOpening`).
 * Another chat picked meanwhile stays on screen; the new one waits in the list.
 */
export function useProjectNewChat(options: ProjectNewChatOptions) {
  const { t } = useI18n()
  const { error: showError } = useNotification()
  const history = useHistoryStore()
  const projectChats = useProjectChatsStore()

  /** The person waits for the new chat. */
  const starting = ref(false)
  /** The server is making it, whether someone waits for it or not. */
  let making = false
  let releaseComposer = () => {}

  async function make(): Promise<void> {
    making = true
    try {
      await options.booted()
      if (!starting.value) return
      const chat = await projectChats.create(options.projectId())
      if (!starting.value) return
      options.show(chat.id)
      // Only after the chat area has let go of the chat before. A new chat has
      // no messages, so there are none to wait for.
      await nextTick()
      history.clear()
    } catch {
      showError(t('projects.chats.createFailed'))
    } finally {
      making = false
      starting.value = false
      releaseComposer()
    }
  }

  /** Pressed again, it waits for the chat the server is already making. */
  function start(): void {
    // The New Chat of the side panel is about to leave this page.
    if (newChatOpening.value && !making) return
    starting.value = true
    void openNewChat(() => new Promise<void>((resolve) => (releaseComposer = resolve)))
    if (!making) void make()
  }

  /**
   * Another chat was asked for, or the page is left. The composer is free for
   * it once it is `onScreen`: what was typed must not go to the chat before.
   */
  function giveWay(onScreen: Promise<unknown> = nextTick()): void {
    starting.value = false
    const release = () => {
      if (!starting.value) releaseComposer()
    }
    void onScreen.then(release, release)
  }

  return { starting, start, giveWay }
}
