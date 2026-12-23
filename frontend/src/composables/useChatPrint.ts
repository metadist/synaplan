import { nextTick, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import { useNotification } from '@/composables/useNotification'
import { setPrintTheme } from '@/composables/useTheme'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'

/** How long the chat may take to open before the print gives up. */
const OPEN_TIMEOUT_MS = 15_000
/** How long the print waits for fonts and pictures before it goes ahead. */
const MEDIA_TIMEOUT_MS = 5_000
/** 200 pages of 50 messages: a runaway paging loop stops here. */
const MAX_PAGES = 200
const POLL_MS = 100

/** The chat the menu asked to print; the chat page takes it and prints. */
const request = ref<number | null>(null)

/** Print one chat whole: the chat page opens it, loads every page, then prints. */
export function requestChatPrint(chatId: number): void {
  request.value = chatId
}

const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms))

/** Resolves true once `ready` holds, false once `timeoutMs` passed first. */
async function until(ready: () => boolean, timeoutMs: number): Promise<boolean> {
  const end = Date.now() + timeoutMs
  while (!ready()) {
    if (Date.now() >= end) return false
    await sleep(POLL_MS)
  }
  return true
}

function frame(): Promise<void> {
  return new Promise((resolve) => requestAnimationFrame(() => resolve()))
}

/** Fonts and every picture in the printed column have loaded, or failed. */
function mediaSettled(): Promise<void> {
  const root = document.querySelector('[data-print-root]')
  const images = root ? Array.from(root.querySelectorAll('img')) : []
  const pending = images
    .filter((image) => !image.complete)
    .map(
      (image) =>
        new Promise<void>((resolve) => {
          image.addEventListener('load', () => resolve(), { once: true })
          image.addEventListener('error', () => resolve(), { once: true })
        })
    )
  return Promise.all([document.fonts?.ready, ...pending]).then(() => undefined)
}

function isPrintShortcut(event: KeyboardEvent): boolean {
  return (
    (event.ctrlKey || event.metaKey) &&
    !event.altKey &&
    !event.shiftKey &&
    event.key.toLowerCase() === 'p'
  )
}

/**
 * Prints the open chat whole. The menu's Print and the print shortcut both
 * come here: older messages load page by page first, because the chat only
 * holds the latest page until the person scrolls up. A load that stops
 * adding messages ends the print with an error instead of a cut transcript.
 */
export function useChatPrint(options: { loads: ChatHistoryLoads }) {
  const history = useHistoryStore()
  const chats = useChatsStore()
  const notification = useNotification()
  const { t } = useI18n()
  let busy = false

  const opened = (chatId: number) =>
    chats.activeChatId === chatId &&
    options.loads.loadedChat.get() === chatId &&
    !history.isLoadingMessages

  async function loadAll(chatId: number): Promise<boolean> {
    for (let page = 0; history.hasMoreMessages && page < MAX_PAGES; page++) {
      if (!(await until(() => !history.isLoadingMessages, OPEN_TIMEOUT_MS))) return false
      if (chats.activeChatId !== chatId) return false
      const before = history.messages.length
      await history.loadMoreMessages(chatId)
      if (history.messages.length === before) return false
    }
    return !history.hasMoreMessages
  }

  async function printPage(): Promise<void> {
    setPrintTheme(true)
    try {
      await nextTick()
      await Promise.race([mediaSettled(), sleep(MEDIA_TIMEOUT_MS)])
      await frame()
      await frame()
      window.print()
    } finally {
      setPrintTheme(false)
    }
  }

  async function printChat(chatId: number): Promise<void> {
    if (busy) return
    busy = true
    try {
      if (!(await until(() => opened(chatId), OPEN_TIMEOUT_MS))) {
        notification.error(t('chat.print.failed'))
        return
      }
      if (history.hasMoreMessages) notification.info(t('chat.print.loading'))
      if (!(await loadAll(chatId))) {
        notification.error(t('chat.print.failed'))
        return
      }
      await printPage()
    } finally {
      busy = false
    }
  }

  watch(
    request,
    (chatId) => {
      if (chatId === null) return
      request.value = null
      void printChat(chatId)
    },
    { immediate: true }
  )

  // The browser's own print would only see the loaded page of a long chat.
  function onKeydown(event: KeyboardEvent): void {
    if (!isPrintShortcut(event)) return
    const chatId = chats.activeChatId
    if (chatId === null || !history.hasMoreMessages) return
    event.preventDefault()
    void printChat(chatId)
  }

  window.addEventListener('keydown', onKeydown)
  onUnmounted(() => window.removeEventListener('keydown', onKeydown))

  return { printChat }
}
