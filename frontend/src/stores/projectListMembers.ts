import { ref, type Ref } from 'vue'
import { isProjectSharingEnabled } from '@/composables/useIamFeature'
import { ApiError } from '@/services/api/httpClient'
import { projectsApi, type DeleteChatsMode, type ProjectItem } from '@/services/api/projectsApi'
import { useProjectChatsStore } from '@/stores/projectChats'
import { isSharedProject, ownsProject } from '@/utils/projectAccess'

/** The answer for a project that is gone, or that the person may no longer open. */
const isGone = (error: unknown): boolean => error instanceof ApiError && error.status === 404

/**
 * Compares a new list with the one before: a project of somebody else that
 * is missing was lost, and one that is there again opens as before.
 */
function lostSince(
  before: ProjectItem[],
  now: ProjectItem[],
  lost: Record<string, string>
): Record<string, string> {
  const here = new Set(now.map((p) => p.id))
  const missed = before.filter((p) => !ownsProject(p)).map((p) => [p.id, p.name])
  return Object.fromEntries([...Object.entries(lost), ...missed].filter(([id]) => !here.has(id)))
}

/**
 * The part of the projects store about single projects of the list and how
 * they leave it: deleted, left, or closed to the person by somebody else.
 */
export function projectListMembers(projects: Ref<ProjectItem[]>, onItsWay: () => boolean) {
  const chats = useProjectChatsStore()
  /** Projects of others that were open to the person and no longer are, by id: how they were called. */
  const lost = ref<Record<string, string>>({})
  const looking = new Map<string, Promise<boolean>>()

  const projectById = (projectId: string): ProjectItem | undefined =>
    projects.value.find((p) => p.id === projectId)

  function projectOfChat(chatId: number | null | undefined): ProjectItem | undefined {
    const projectId = chatId == null ? undefined : chats.projectIdOfChat.get(chatId)
    return projectId ? projectById(projectId) : undefined
  }

  /**
   * Whether a chat that is not among the person's own can be one of a
   * project they are in with others. While the list is on its way, or could
   * not be read, nobody knows, and the chat stays on screen.
   */
  function mayHoldChat(chatId: number): boolean {
    const project = projectOfChat(chatId)
    if (project) return isSharedProject(project)
    return isProjectSharingEnabled() && onItsWay()
  }

  function forget(projectId: string): void {
    projects.value = projects.value.filter((p) => p.id !== projectId)
    chats.forget(projectId)
  }

  async function remove(projectId: string, mode: DeleteChatsMode): Promise<void> {
    await projectsApi.remove(projectId, mode)
    forget(projectId)
  }

  /** Leaves the project of somebody else. */
  async function leave(projectId: string): Promise<void> {
    await projectsApi.leave(projectId)
    forget(projectId)
  }

  function noteLost(now: ProjectItem[]): void {
    lost.value = lostSince(projects.value, now, lost.value)
  }

  async function lookAt(project: ProjectItem): Promise<boolean> {
    try {
      const now = await projectsApi.get(project.id)
      projects.value = projects.value.map((p) => (p.id === now.id ? now : p))
      return true
    } catch (error) {
      if (!isGone(error) || ownsProject(project)) return true
      if (projectById(project.id)) {
        lost.value = { ...lost.value, [project.id]: project.name }
        forget(project.id)
      }
      return false
    } finally {
      looking.delete(project.id)
    }
  }

  /** Reads one project of the list again; false when it is one the person can no longer open. */
  function refresh(projectId: string): Promise<boolean> {
    if (projectId in lost.value) return Promise.resolve(false)
    const project = projectById(projectId)
    if (!project) return Promise.resolve(true)
    const running = looking.get(projectId)
    if (running) return running
    const look = lookAt(project)
    looking.set(projectId, look)
    return look
  }

  /**
   * Whether the person can still open a project others are in. A member who
   * was taken out learns it from the next thing that fails, or from the look
   * the page takes now and then: the project leaves the list, and `lost`
   * names it for the page that shows it. An own project nobody else is in is
   * not asked about.
   */
  function stillThere(projectId: string): Promise<boolean> {
    const project = projectById(projectId)
    if (project && !isSharedProject(project)) return Promise.resolve(true)
    return refresh(projectId)
  }

  return {
    lost,
    noteLost,
    remove,
    projectById,
    projectOfChat,
    mayHoldChat,
    leave,
    refresh,
    stillThere,
  }
}
