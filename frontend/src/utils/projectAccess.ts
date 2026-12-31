import { isIamSharingEnabled } from '@/composables/useIamFeature'
import type { ProjectItem } from '@/services/api/projectsApi'

/**
 * Whether the project is the person's own. A server from before projects
 * could be shared says nothing about it: there every project is.
 */
export function ownsProject(project: Pick<ProjectItem, 'role'>): boolean {
  return project.role !== 'member'
}

/** Whether other people are in the project, or the person is in somebody else's. */
export function isSharedProject(project: Pick<ProjectItem, 'role' | 'shared'>): boolean {
  return project.shared === true || !ownsProject(project)
}

/** The name of whose project it is, for somebody else's; empty for the own. */
export function projectOwnerName(project: Pick<ProjectItem, 'role' | 'owner'>): string {
  return ownsProject(project) ? '' : (project.owner?.name.trim() ?? '')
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
