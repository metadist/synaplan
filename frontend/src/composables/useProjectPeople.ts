import { onUnmounted, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { iamApi } from '@/services/api/iamApi'
import { projectsApi, type ProjectItem, type ProjectMemberItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { useSharedChatStore } from '@/stores/sharedChat'
import { groupNames } from '@/utils/projectAccess'

const KIND = 'project'

/** A group the project was shared with. */
export interface ProjectGroup {
  id: number
  name: string
}

/** Who is in a project and which groups it was shared with. */
function usePeopleList(project: Ref<ProjectItem>, mayInvite: Ref<boolean>) {
  const store = useProjectsStore()
  const members = ref<ProjectMemberItem[]>([])
  const groups = ref<ProjectGroup[]>([])
  const loaded = ref(false)
  const failed = ref(false)
  let asked = 0

  /** The groups are read for the owner alone: a group nobody is in yet stands in no member's line. */
  async function groupsOf(projectId: string): Promise<ProjectGroup[]> {
    if (!mayInvite.value) return []
    const { shares } = await iamApi.listShares(KIND, projectId)
    return shares
      .filter((share) => share.subjectType === 'group')
      .map((share) => ({ id: share.subjectId, name: share.name || String(share.subjectId) }))
  }

  async function load(): Promise<void> {
    const mine = ++asked
    const projectId = project.value.id
    failed.value = false
    try {
      const [people, invited] = await Promise.all([
        projectsApi.members(projectId),
        groupsOf(projectId),
      ])
      if (mine !== asked) return
      members.value = people
      groups.value = invited
      loaded.value = true
    } catch {
      // Taken out, or sharing was switched off: then the project says so itself.
      const there = await store.refresh(projectId)
      if (mine === asked) failed.value = there
    }
  }

  watch(
    () => project.value.id,
    () => {
      members.value = []
      groups.value = []
      loaded.value = false
      void load()
    },
    { immediate: true }
  )
  onUnmounted(() => asked++)

  return { members, groups, loaded, failed, load }
}

/** Who is in a project, and, for its owner, taking somebody out again. */
export function useProjectPeople(project: Ref<ProjectItem>, mayInvite: Ref<boolean>) {
  const { t } = useI18n()
  const { confirm } = useDialog()
  const notify = useNotification()
  const store = useProjectsStore()
  const chats = useProjectChatsStore()
  const allChats = useChatsStore()
  const history = useHistoryStore()
  const sharedChat = useSharedChatStore()
  const list = usePeopleList(project, mayInvite)
  const removing = ref(false)

  /** Somebody came or went: the list, whether the project is shared, and whose its chats are. */
  async function changed(): Promise<void> {
    const projectId = project.value.id
    await Promise.all([
      list.load(),
      store.refresh(projectId),
      chats.refresh(projectId).catch(() => undefined),
    ])
    noteOpenChat(projectId)
  }

  /** The chat beside the tab: who writes in it, and whether others do at all now. */
  function noteOpenChat(projectId: string): void {
    const open = chats.chatsOf(projectId).find((chat) => chat.id === allChats.activeChatId)
    if (!open) return
    const isShared = open.owner != null || open.shared === true
    // Read again, it becomes one several people write in, or stops being one, without a reload.
    if (isShared !== sharedChat.active && !history.hasLiveStream()) {
      void history.loadMessages(open.id, 0, Math.max(50, history.messages.length), true)
    }
    if (sharedChat.active) void sharedChat.loadMembers()
  }

  async function takeBack(type: 'user' | 'group', id: number, name: string): Promise<void> {
    removing.value = true
    try {
      await iamApi.revokeShare(KIND, project.value.id, type, id)
      notify.success(t('projects.people.removed', { name }))
    } catch {
      notify.error(t('projects.people.removeFailed', { name }))
    } finally {
      removing.value = false
    }
    await changed()
  }

  function ask(name: string, message: string): Promise<boolean> {
    return confirm({
      title: t('projects.people.removeTitle', { name }),
      message,
      confirmText: t('projects.people.remove'),
      cancelText: t('common.cancel'),
      danger: true,
    })
  }

  async function removePerson(member: ProjectMemberItem): Promise<void> {
    const { name } = member
    const message =
      member.groups.length > 0
        ? t('projects.people.removeStays', { name, groups: groupNames(member.groups) })
        : t('projects.people.removeMessage', { name })
    if (await ask(name, message)) await takeBack('user', member.userId, name)
  }

  async function removeGroup(group: ProjectGroup): Promise<void> {
    if (await ask(group.name, t('projects.people.removeGroupMessage'))) {
      await takeBack('group', group.id, group.name)
    }
  }

  return { ...list, removing, changed, removePerson, removeGroup }
}
