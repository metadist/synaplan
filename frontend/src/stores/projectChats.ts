import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { ApiError } from '@/services/api/httpClient'
import { projectsApi, type ProjectChatItem } from '@/services/api/projectsApi'

/** The chats of one project of a list; none when the project went away since the list was read. */
async function chatsInList(projectId: string): Promise<ProjectChatItem[]> {
  try {
    return await projectsApi.listChats(projectId)
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) return []
    throw error
  }
}

async function loadAll(projectIds: string[]): Promise<Record<string, ProjectChatItem[]>> {
  const entries = await Promise.all(
    projectIds.map(async (id) => [id, await chatsInList(id)] as const)
  )
  return Object.fromEntries(entries)
}

/** The project of each chat, by the chat's id. */
function indexOf(byProject: Record<string, ProjectChatItem[]>): Map<number, string> {
  return new Map(
    Object.entries(byProject).flatMap(([projectId, chats]) =>
      chats.map((chat) => [chat.id, projectId] as const)
    )
  )
}

/** The project of a chat its list no longer named: a list can know before the open chat does. */
function lostChats() {
  const wasIn = new Map<number, string>()

  function note(projectId: string, before: ProjectChatItem[], now: ProjectChatItem[]): void {
    const there = new Set(now.map((chat) => chat.id))
    for (const { id } of before) if (!there.has(id)) wasIn.set(id, projectId)
  }

  function take(chatId: number): string | undefined {
    const projectId = wasIn.get(chatId)
    wasIn.delete(chatId)
    return projectId
  }

  return { note, take, clear: () => wasIn.clear() }
}

/** The chats of each project, and which project a chat is in. */
export const useProjectChatsStore = defineStore('projectChats', () => {
  const byProject = ref<Record<string, ProjectChatItem[]>>({})
  const createdHere = new Set<number>()
  const lost = lostChats()
  /** The chat of a project that was closed last: the person may no longer read it. */
  const dropped = ref<{ chatId: number; projectId: string } | null>(null)

  const projectIdOfChat = computed(() => indexOf(byProject.value))

  function chatsOf(projectId: string): ProjectChatItem[] {
    return byProject.value[projectId] ?? []
  }

  function set(projectId: string, chats: ProjectChatItem[]): void {
    byProject.value = { ...byProject.value, [projectId]: chats }
  }

  function without(projectId: string, chatId: number): void {
    set(
      projectId,
      chatsOf(projectId).filter((chat) => chat.id !== chatId)
    )
  }

  function replaceAll(next: Record<string, ProjectChatItem[]>): void {
    byProject.value = next
  }

  function forget(projectId: string): void {
    byProject.value = Object.fromEntries(
      Object.entries(byProject.value).filter(([id]) => id !== projectId)
    )
  }

  /** The person can no longer open this chat: it leaves its project's list. */
  function drop(chatId: number): void {
    const projectId = projectIdOfChat.value.get(chatId) ?? lost.take(chatId)
    if (projectId === undefined) return
    without(projectId, chatId)
    dropped.value = { chatId, projectId }
  }

  /** Re-read one project's chats: titles change after the first answer, chats get deleted elsewhere. */
  async function refresh(projectId: string): Promise<void> {
    const now = await projectsApi.listChats(projectId)
    lost.note(projectId, chatsOf(projectId), now)
    set(projectId, now)
  }

  async function create(projectId: string, title?: string): Promise<ProjectChatItem> {
    const chat = await projectsApi.createChat(projectId, title)
    createdHere.add(chat.id)
    set(projectId, [chat, ...chatsOf(projectId)])
    return chat
  }

  /** The person made this chat since signing in, so it is their own. */
  function isCreatedHere(chatId: number): boolean {
    return createdHere.has(chatId)
  }

  /** Move a chat into a project. A chat is in one project at a time. */
  async function move(projectId: string, chatId: number): Promise<void> {
    await projectsApi.joinChat(projectId, chatId)
    const touched = Object.keys(byProject.value).filter(
      (id) => id === projectId || chatsOf(id).some((c) => c.id === chatId)
    )
    await Promise.all(touched.map(refresh))
  }

  async function remove(projectId: string, chatId: number): Promise<void> {
    await projectsApi.leaveChat(projectId, chatId)
    without(projectId, chatId)
  }

  function reset(): void {
    byProject.value = {}
    dropped.value = null
    createdHere.clear()
    lost.clear()
  }

  return {
    byProject,
    dropped,
    drop,
    projectIdOfChat,
    chatsOf,
    set,
    loadAll,
    replaceAll,
    forget,
    refresh,
    create,
    isCreatedHere,
    move,
    remove,
    reset,
  }
})
