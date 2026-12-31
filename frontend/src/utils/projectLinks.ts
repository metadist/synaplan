import type { RouteLocationRaw } from 'vue-router'

export type ProjectTabId = 'chats' | 'files' | 'ai' | 'people'

/** The tabs of the page in two panes; `chat` exists only where it is one column. */
export type WorkspaceTabId = 'chat' | 'overview' | 'tasks' | 'calendar' | 'files' | 'ai' | 'people'

const TABS: readonly ProjectTabId[] = ['chats', 'files', 'ai', 'people']
const WORKSPACE_TABS: readonly WorkspaceTabId[] = [
  'overview',
  'tasks',
  'calendar',
  'files',
  'ai',
  'people',
]

/** The project page, opened on its Files tab. */
export function projectFilesLink(projectId: string): RouteLocationRaw {
  return { name: 'project', params: { id: projectId }, query: { tab: 'files' } }
}

/**
 * The tab a project page opens on: the one its link asked for, else Chats.
 * A project without a chat opens on Files: that is where a new one is filled.
 * Without sharing there is no tab for its `people`.
 */
export function openingProjectTab(asked: unknown, chatCount: number, people = false): ProjectTabId {
  const wished = TABS.find((tab) => tab === asked && (tab !== 'people' || people))
  if (wished) return wished
  return chatCount === 0 ? 'files' : 'chats'
}

/** Whether a link asks for one of the tabs beside the chat. */
export function asksForWorkspaceTab(asked: unknown, people = false): boolean {
  return WORKSPACE_TABS.some((tab) => tab === asked && (tab !== 'people' || people))
}

/**
 * The tab the page in two panes opens on: the one its link asked for, else
 * the Overview once the board has something to show and Files before that,
 * where a new project is filled. Where the page is one column, the chat.
 */
export function openingWorkspaceTab(
  asked: unknown,
  twoPanes: boolean,
  boardFilled = false,
  people = false
): WorkspaceTabId {
  const wished = WORKSPACE_TABS.find((tab) => tab === asked && (tab !== 'people' || people))
  if (wished) return wished
  if (!twoPanes) return 'chat'
  return boardFilled ? 'overview' : 'files'
}
