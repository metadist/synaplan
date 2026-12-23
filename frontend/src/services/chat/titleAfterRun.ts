import { ref } from 'vue'
import { httpClient } from '@/services/api/httpClient'
import { isDefaultChatTitle, useChatsStore } from '@/stores/chats'

/**
 * A run that posts its answer after its stream has closed names the chat on
 * the server (a chat whose first answer began with a question card), and no
 * `complete` event brings that title. The page reads it here.
 *
 * The title is written a moment after the answer, so an unnamed chat is read
 * again twice before the page leaves it to the next load.
 */
const WAITS_MS = [0, 2000, 5000]

/** Counts the titles read, so a list that keeps its own copy of the chats reads them again. */
export const titlesReadAfterRun = ref(0)

const reading = new Set<number>()

const wait = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms))

export async function readTitleAfterRun(chatId: number): Promise<void> {
  const chats = useChatsStore()
  const known = chats.chats.find((chat) => chat.id === chatId)
  if ((known && !isDefaultChatTitle(known.title)) || reading.has(chatId)) return
  reading.add(chatId)
  try {
    for (const ms of WAITS_MS) {
      if (ms > 0) await wait(ms)
      const data = await httpClient<{ chat?: { title?: unknown } }>(`/api/v1/chats/${chatId}`)
      const title = data.chat?.title
      if (typeof title === 'string' && title !== '' && !isDefaultChatTitle(title)) {
        chats.applyChatTitle(chatId, title)
        titlesReadAfterRun.value++
        return
      }
    }
  } catch {
    // The title shows with the next load of the chats.
  } finally {
    reading.delete(chatId)
  }
}
