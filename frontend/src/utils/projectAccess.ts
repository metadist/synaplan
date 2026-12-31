import { isIamSharingEnabled } from '@/composables/useIamFeature'
import type { ProjectItem, ProjectSourceItem } from '@/services/api/projectsApi'

/**
 * Whether the project is the person's own. A server from before projects
 * could be shared says nothing about it: there every project is.
 */
export function ownsProject(project: Pick<ProjectItem, 'role'>): boolean {
  return project.role !== 'member'
}

/**
 * Whether other people are in the project, or the person is in somebody else's.
 * While sharing is switched off, the owner works alone, whoever was invited before.
 */
export function isSharedProject(
  project: Pick<ProjectItem, 'role' | 'shared' | 'sharing'>
): boolean {
  return (project.shared === true && project.sharing !== false) || !ownsProject(project)
}

/** The name of whose project it is, for somebody else's; empty for the own. */
export function projectOwnerName(project: Pick<ProjectItem, 'role' | 'owner'>): string {
  return ownsProject(project) ? '' : (project.owner?.name.trim() ?? '')
}

/** Whether the person may add files. A server from before members could says nothing about it. */
export function addsFiles(project: Pick<ProjectItem, 'role' | 'canAddSources'>): boolean {
  return project.canAddSources ?? ownsProject(project)
}

/** Whether the person may move, read again and remove this file: the owner any, a member their own. */
export function managesFile(
  project: Pick<ProjectItem, 'role'>,
  file: Pick<ProjectSourceItem, 'canManage'>
): boolean {
  return file.canManage ?? ownsProject(project)
}

/**
 * Whether nobody else in the project sees this file or item, because it came
 * from a private chat. Without other people there is nothing to say.
 */
export function isOnlyMine(
  project: Pick<ProjectItem, 'role' | 'shared' | 'sharing'>,
  thing: { visibility?: 'project' | 'private' }
): boolean {
  return thing.visibility === 'private' && isSharedProject(project)
}

/** The names of the groups a person is in a project through, in one line. */
export function groupNames(groups: { name: string }[]): string {
  return groups.map((group) => group.name).join(', ')
}

/**
 * Whether the project page has a tab for its people: they can be invited, as
 * the server says by the plan of the owner, or some are in already. Without
 * sharing in this installation there is nobody to invite.
 */
export function hasPeopleTab(project: Pick<ProjectItem, 'role' | 'shared' | 'sharing'>): boolean {
  return project.sharing === true && (isSharedProject(project) || isIamSharingEnabled())
}
