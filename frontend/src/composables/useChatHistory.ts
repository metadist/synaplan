import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import { useChatsStore, isDefaultChatTitle, type Chat as StoreChat } from '../stores/chats'
import { useChatArchiveStore } from '../stores/chatArchive'
import { useIncomingStore } from '../stores/incoming'
import { useProjectChatsStore } from '../stores/projectChats'
import { useDialog } from './useDialog'
import { useNotification } from './useNotification'
import { useDateFormat } from './useDateFormat'
import { isIamSharingEnabled } from './useIamFeature'
import { goToFreshChat } from './usePinnedAssistant'
import { newChatOpening, openNewChat } from './useNewChatOpening'
import { displaySessionTitle } from '@/utils/displaySessionTitle'
import { kindOfSharedItem, type ChatKind } from '@/utils/chatKind'

/**
 * One row of the history list: my own chat (`private`) or a conversation
 * someone shared with me (`incoming`). Incoming rows are read-only.
 */
export type HistoryChat = StoreChat & {
  kind: ChatKind
  kindLabel: string | null
  isNew: boolean
  incoming: boolean
  /** Who shared an incoming chat. Null for my own chats. */
  ownerName: string | null
  /** What I may do with an incoming chat (IAM permission). Null for my own chats. */
  permission: string | null
}

/**
 * Pinned chats leave the collapsible list. Newest pin first.
 * Unpinned chats keep the order they were given.
 */
export function splitPinnedChats<T extends { pinned?: boolean; pinnedAt?: string | null }>(
  chats: readonly T[]
): { pinned: T[]; unpinned: T[] } {
  const pinned = chats
    .filter((chat) => chat.pinned === true)
    .sort((a, b) => (Date.parse(b.pinnedAt ?? '') || 0) - (Date.parse(a.pinnedAt ?? '') || 0))
  const unpinned = chats.filter((chat) => chat.pinned !== true)
  return { pinned, unpinned }
}

/**
 * A chat in a project lives in that project, not in the chat history.
 * It comes back once it leaves the project.
 */
export function withoutProjectChats<T extends { id: number }>(
  chats: readonly T[],
  projectIdOfChat: ReadonlyMap<number, string>
): T[] {
  return chats.filter((chat) => !projectIdOfChat.has(chat.id))
}

/** The archive keeps every archived chat, project chats included. */
function visibleInHistory<T extends { id: number }>(chats: readonly T[]): T[] {
  if (useChatArchiveStore().viewingArchived) return [...chats]
  return withoutProjectChats(chats, useProjectChatsStore().projectIdOfChat)
}

const shareModalOpen = ref(false)
const shareModalChatId = ref<number | null>(null)
const shareModalChatTitle = ref('')
const iamShareOpen = ref(false)
const iamShareResourceId = ref('')

function channelIcon(chat: StoreChat): string | null {
  switch (chat.source) {
    case 'whatsapp':
      return 'mdi:whatsapp'
    case 'telegram':
      return 'mdi:telegram'
    case 'email':
      return 'mdi:email-outline'
    case 'widget':
      return 'mdi:widgets-outline'
    case 'api':
      return 'mdi:console'
    default:
      return null
  }
}

function channelIconClass(chat: StoreChat): string {
  switch (chat.source) {
    case 'whatsapp':
      return 'text-green-500'
    case 'telegram':
      return 'text-[var(--channel-telegram)]'
    case 'email':
      return 'text-blue-500'
    case 'widget':
      return 'text-purple-500'
    case 'api':
      return 'text-orange-500'
    default:
      return ''
  }
}

/**
 * Opens the share dialog that SidebarV2 renders for one chat: sharing with
 * people where that is on, else the public link.
 */
export function openChatShare(chatId: number, title: string): void {
  shareModalChatId.value = chatId
  shareModalChatTitle.value = title
  if (isIamSharingEnabled()) {
    iamShareResourceId.value = String(chatId)
    iamShareOpen.value = true
    return
  }
  shareModalOpen.value = true
}

/** Share dialogs render once in SidebarV2; every chat row opens the same pair. */
export function useChatShareDialog() {
  return {
    shareModalOpen,
    shareModalChatId,
    shareModalChatTitle,
    iamShareOpen,
    iamShareResourceId,
  }
}

/**
 * Chat list behind the desktop chats panel.
 * The create lock is module-scoped so a second click on New chat is ignored.
 */
export function useChatHistory() {
  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()
  const dialog = useDialog()
  const { formatRelativeTime } = useDateFormat()
  const authStore = useAuthStore()
  const chatsStore = useChatsStore()
  const archiveStore = useChatArchiveStore()
  const incomingStore = useIncomingStore()

  const iamSharingEnabled = computed(() => isIamSharingEnabled())
  const shareOwnerName = computed(
    () => authStore.user?.firstName?.trim() || authStore.user?.email || ''
  )

  const chatActivityTimestamp = (chat: StoreChat): number =>
    Date.parse(chat.updatedAt ?? '') || Date.parse(chat.createdAt ?? '') || 0

  const sidebarChats = computed(() => {
    if (archiveStore.viewingArchived) return archiveStore.chats
    const byId = new Map(chatsStore.chats.map((chat) => [chat.id, chat]))
    const railIds = new Set<number>()
    const rail = chatsStore.railChats.map((chat) => {
      railIds.add(chat.id)
      return byId.get(chat.id) ?? chat
    })
    // A chat created here, the one open now, or a pin already in the store
    // stays visible even when it is not on the pages loaded so far.
    const extra = chatsStore.chats.filter((chat) => {
      if (railIds.has(chat.id)) return false
      if (chatsStore.isLocallyCreated(chat.id)) return true
      if (chat.id === chatsStore.activeChatId) return true
      return chat.pinned === true
    })
    return [...extra, ...rail]
  })

  const ownChatList = computed<HistoryChat[]>(() => {
    return visibleInHistory(sidebarChats.value)
      .filter((chat) => {
        if (chat.widgetSession) return false
        // New Chat stays out of the list until the user has written something,
        // including while that empty chat is the one open now.
        const isEmpty =
          (!chat.messageCount || chat.messageCount === 0) &&
          !chat.firstMessagePreview &&
          isDefaultChatTitle(chat.title, t('chat.newChat'))
        return !isEmpty
      })
      .map((chat) => ({
        ...chat,
        kind: 'private' as const,
        kindLabel: null,
        isNew: false,
        incoming: false,
        ownerName: null,
        permission: null,
      }))
  })

  const incomingChatList = computed<HistoryChat[]>(() => {
    if (!iamSharingEnabled.value) return []
    const ownIds = new Set(chatsStore.chats.map((chat) => chat.id))
    return incomingStore.chats
      .filter((item) => !ownIds.has(Number(item.id)))
      .map((item) => {
        const { kind, label } = kindOfSharedItem(item)
        const sharedAt = new Date((item.sharedAt ?? 0) * 1000).toISOString()
        return {
          id: Number(item.id),
          title: item.name,
          createdAt: sharedAt,
          updatedAt: sharedAt,
          messageCount: Number(item.meta?.messageCount ?? 0) || undefined,
          source: 'web' as const,
          access: item.permission as StoreChat['access'],
          kind,
          kindLabel: label,
          isNew: item.isNew === true,
          incoming: true,
          ownerName: item.ownerName ?? null,
          permission: item.permission ?? null,
        }
      })
  })

  const sortedOwnChats = computed(() =>
    [...ownChatList.value].sort((a, b) => chatActivityTimestamp(b) - chatActivityTimestamp(a))
  )

  const splitOwn = computed(() => splitPinnedChats(sortedOwnChats.value))
  const pinnedChats = computed(() => splitOwn.value.pinned)
  const unpinnedChats = computed(() => splitOwn.value.unpinned)

  const displayTitle = (chat: StoreChat): string => {
    const raw = !isDefaultChatTitle(chat.title, t('chat.newChat'))
      ? chat.title
      : chat.firstMessagePreview || t('chat.newChat')
    return displaySessionTitle(raw)
  }

  const formatTimestamp = (dateStr: string): string => formatRelativeTime(new Date(dateStr))

  const isGenerating = (chat: StoreChat): boolean => chatsStore.activeRunChatIds.has(chat.id)
  const isAnswerReady = (chat: StoreChat): boolean => chatsStore.readyChatIds.has(chat.id)

  const findOwnChat = (chatId: number): StoreChat | undefined =>
    chatsStore.chats.find((row) => row.id === chatId) ??
    chatsStore.railChats.find((row) => row.id === chatId) ??
    archiveStore.chats.find((row) => row.id === chatId)

  const createChat = () =>
    openNewChat(async () => {
      archiveStore.showOpenChats()
      await chatsStore.findOrCreateEmptyChat()
      await goToFreshChat(router, route)
    })

  const selectChat = (chatId: number) => {
    const chat = incomingChatList.value.find((row) => row.id === chatId)
    if (chat?.isNew) void incomingStore.markChatOpened(chatId)
    chatsStore.setActiveChat(chatId)
    if (route.path !== '/') router.push('/')
  }

  const renameChat = async (chatId: number) => {
    const chat = findOwnChat(chatId)
    const newTitle = await dialog.prompt({
      title: t('chat.rename'),
      message: t('chat.enterNewName'),
      placeholder: t('chat.namePlaceholder'),
      defaultValue: chat?.title || '',
      confirmText: t('common.rename'),
      cancelText: t('common.cancel'),
    })
    if (newTitle && newTitle.trim()) {
      await chatsStore.updateChatTitle(chatId, newTitle.trim())
    }
  }

  const deleteChat = async (chatId: number) => {
    const confirmed = await dialog.confirm({
      title: t('chat.delete'),
      message: t('chat.deleteConfirm'),
      confirmText: t('common.delete'),
      cancelText: t('common.cancel'),
      danger: true,
    })
    if (confirmed) {
      await chatsStore.deleteChat(chatId)
    }
  }

  const toggleChatPin = (chatId: number) => {
    void chatsStore.toggleChatPin(chatId)
  }

  const toggleArchivedChats = () => {
    void archiveStore.toggleViewingArchived()
  }

  const archiveChat = async (chatId: number) => {
    const chat = findOwnChat(chatId)
    const archived = chat?.archived === true
    try {
      const saved = await chatsStore.setChatArchived(chatId, !archived)
      if (!saved) return
      useNotification().success(archived ? t('chat.unarchivedDone') : t('chat.archivedDone'))
    } catch (err: unknown) {
      console.error('Updating the archive failed', err)
      useNotification().error(archived ? t('chat.unarchiveFailed') : t('chat.archiveFailed'))
    }
  }

  const exportChat = (chatId: number) => {
    void chatsStore.downloadChatExport(chatId, 'md')
  }

  const shareChat = (chatId: number) => {
    const chat = findOwnChat(chatId)
    openChatShare(chatId, chat ? displayTitle(chat) : t('chat.newChat'))
  }

  const openPublicLinkFromIam = () => {
    iamShareOpen.value = false
    shareModalOpen.value = true
  }

  return {
    isCreatingChat: newChatOpening,
    iamSharingEnabled,
    shareOwnerName,
    ownChatList: sortedOwnChats,
    pinnedChats,
    unpinnedChats,
    incomingChatList,
    displayTitle,
    formatTimestamp,
    isGenerating,
    isAnswerReady,
    channelIcon,
    channelIconClass,
    createChat,
    selectChat,
    renameChat,
    toggleChatPin,
    deleteChat,
    archiveChat,
    toggleArchivedChats,
    exportChat,
    shareChat,
    openPublicLinkFromIam,
    chatsStore,
    incomingStore,
  }
}
