import { defineStore } from 'pinia'
import { ref, watch } from 'vue'
import {
  projectsApi,
  type DeleteChatsMode,
  type ProjectItem,
  type ProjectPatch,
} from '@/services/api/projectsApi'
import { featureNotConfigured } from '@/services/api/featureNotConfigured'
import { useAuthStore } from '@/stores/auth'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectExportStore } from '@/stores/projectExport'
import { useProjectChatsStore } from '@/stores/projectChats'

/** Pinned projects first, then the most recently changed. */
const newestFirst = (list: ProjectItem[]): ProjectItem[] =>
  [...list].sort(
    (a, b) =>
      Number(b.pinned) - Number(a.pinned) || Date.parse(b.updatedAt) - Date.parse(a.updatedAt)
  )

/**
 * Asks for the list again when the signed-in account changes its level. A
 * purchase or a restore in the app keeps the account and changes its level,
 * and with it whether the account has projects and the board: what the list
 * answered for the level before no longer holds, and neither does a call
 * that failed. A store nobody asked stays unasked. Another account is not
 * this watcher's business: signing in or out resets the store.
 */
function onPlanChange(askedBefore: () => boolean, load: () => Promise<void>): void {
  const auth = useAuthStore()
  watch([() => auth.user?.id ?? null, () => auth.user?.level ?? null], ([id], [idBefore]) => {
    if (id !== null && id === idBefore && askedBefore()) void load()
  })
}

/** The list with this project put in, or put in again as it is now. */
const withProject = (list: ProjectItem[], project: ProjectItem): ProjectItem[] =>
  newestFirst([project, ...list.filter((p) => p.id !== project.id)])

/**
 * Projects of the signed-in person. `available` is false when the module is
 * off, or off for this account: the project routes answer 404
 * `feature_not_configured`, and the UI treats that as "no projects here",
 * not as an error.
 *
 * `loaded` says that the list call has answered: with the list, or with
 * that 404. A call that failed has not answered, so nothing that waits for
 * `loaded` shows projects to an account that may have none, and
 * `loadOnce()` asks again. A refresh that fails keeps the answer the list
 * gave before.
 */
export const useProjectsStore = defineStore('projects', () => {
  const chats = useProjectChatsStore()
  const projects = ref<ProjectItem[]>([])
  const available = ref(true)
  const loaded = ref(false)
  const loading = ref(false)
  const loadFailed = ref(false)
  let loadSeq = 0

  function projectById(projectId: string): ProjectItem | undefined {
    return projects.value.find((p) => p.id === projectId)
  }

  function projectOfChat(chatId: number | null | undefined): ProjectItem | undefined {
    const projectId = chatId == null ? undefined : chats.projectIdOfChat.get(chatId)
    return projectId ? projectById(projectId) : undefined
  }

  async function load(): Promise<void> {
    const seq = ++loadSeq
    loading.value = true
    loadFailed.value = false
    try {
      const answer = await projectsApi.list()
      const byProject = await chats.loadAll(answer.projects.map((p) => p.id))
      if (seq !== loadSeq) return
      projects.value = newestFirst(answer.projects)
      chats.replaceAll(byProject)
      // Only the newest call says what is on for this person.
      useProjectBoardSwitch().take(answer)
      useProjectExportStore().on = answer.export
      available.value = true
    } catch (error) {
      if (seq !== loadSeq) return
      if (featureNotConfigured(error)) {
        available.value = false
        projects.value = []
        chats.replaceAll({})
      } else {
        loadFailed.value = true
      }
    } finally {
      if (seq === loadSeq) {
        loading.value = false
        loaded.value = loaded.value || !loadFailed.value
      }
    }
  }

  async function loadOnce(): Promise<void> {
    if (!loaded.value && !loading.value) await load()
  }

  async function create(name: string, description?: string): Promise<ProjectItem> {
    const project = await projectsApi.create(name, description)
    projects.value = withProject(projects.value, project)
    chats.set(project.id, [])
    return project
  }

  async function update(projectId: string, patch: ProjectPatch): Promise<ProjectItem> {
    const project = await projectsApi.update(projectId, patch)
    projects.value = withProject(projects.value, project)
    return project
  }

  /**
   * Reads one project again: what the server changed by itself, such as the
   * currency a first cost gave it. A project that left the list meanwhile
   * stays out, and a read that fails keeps what is there.
   */
  async function refresh(projectId: string): Promise<void> {
    try {
      const project = await projectsApi.get(projectId)
      if (projectById(project.id)) projects.value = withProject(projects.value, project)
    } catch {
      // The next read of the list brings it.
    }
  }

  async function remove(projectId: string, mode: DeleteChatsMode): Promise<void> {
    await projectsApi.remove(projectId, mode)
    projects.value = projects.value.filter((p) => p.id !== projectId)
    chats.forget(projectId)
  }

  onPlanChange(() => loaded.value || loading.value || loadFailed.value, load)

  function reset(): void {
    loadSeq++
    projects.value = []
    chats.reset()
    available.value = true
    loaded.value = false
    loading.value = false
    loadFailed.value = false
  }

  return {
    projects,
    available,
    loaded,
    loading,
    loadFailed,
    projectById,
    projectOfChat,
    load,
    loadOnce,
    create,
    update,
    refresh,
    remove,
    reset,
  }
})
