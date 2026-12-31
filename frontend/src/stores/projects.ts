import { defineStore } from 'pinia'
import { ref, watch } from 'vue'
import { projectsApi, type ProjectItem, type ProjectPatch } from '@/services/api/projectsApi'
import { featureNotConfigured } from '@/services/api/featureNotConfigured'
import { useAuthStore } from '@/stores/auth'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectExportStore } from '@/stores/projectExport'
import { useProjectChatsStore } from '@/stores/projectChats'
import { projectListMembers } from '@/stores/projectListMembers'
import { useProjectNewsStore } from '@/stores/projectNews'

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
 * Projects of the signed-in person, and those others shared with them.
 * `available` is false when the module is off, or off for this account: the
 * project routes answer 404 `feature_not_configured`, and the UI treats that
 * as "no projects here", not as an error.
 *
 * `loaded` says that the list call has answered: with the list, or with
 * that 404. A call that failed has not answered, so nothing that waits for
 * `loaded` shows projects to an account that may have none, and
 * `loadOnce()` asks again. A refresh that fails keeps the answer the list
 * gave before.
 */
export const useProjectsStore = defineStore('projects', () => {
  const chats = useProjectChatsStore()
  const news = useProjectNewsStore()
  const projects = ref<ProjectItem[]>([])
  const available = ref(true)
  /** Whether the person can make a project of their own; false for somebody who only works in those of others. */
  const canCreate = ref(true)
  const loaded = ref(false)
  const loading = ref(false)
  const loadFailed = ref(false)
  let loadSeq = 0
  const onItsWay = () => !loaded.value && (loading.value || loadFailed.value)
  const { noteLost, ...members } = projectListMembers(projects, onItsWay)

  async function load(): Promise<void> {
    const seq = ++loadSeq
    loading.value = true
    loadFailed.value = false
    try {
      const answer = await projectsApi.list()
      const byProject = await chats.loadAll(answer.projects.map((p) => p.id))
      if (seq !== loadSeq) return
      noteLost(answer.projects)
      projects.value = newestFirst(answer.projects)
      chats.replaceAll(byProject)
      // Only the newest call says what is on for this person.
      useProjectBoardSwitch().take(answer)
      useProjectExportStore().on = answer.export
      available.value = true
      canCreate.value = answer.canCreate !== false
      void news.readFor(answer.projects)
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

  /** The person came back to the page: a project shared with them meanwhile joins the list. */
  const lookForNews = async (): Promise<void> =>
    loaded.value && !loading.value ? news.lookFor(load) : undefined

  onPlanChange(() => loaded.value || loading.value || loadFailed.value, load)

  function reset(): void {
    loadSeq++
    projects.value = []
    chats.reset()
    news.reset()
    members.lost.value = {}
    canCreate.value = true
    available.value = true
    loaded.value = false
    loading.value = false
    loadFailed.value = false
  }

  return {
    ...members,
    projects,
    available,
    canCreate,
    loaded,
    loading,
    loadFailed,
    load,
    loadOnce,
    create,
    update,
    lookForNews,
    reset,
  }
})
