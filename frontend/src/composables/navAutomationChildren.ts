import { BoltIcon, CheckBadgeIcon, ClockIcon } from '@heroicons/vue/24/outline'
import type { NavChild } from './useNavItems'

interface AutomationNavOptions {
  /** The translator of the composable that builds the menu. */
  t: (key: string) => string
  savedTasks: boolean
  approvals: boolean
  /** Approvals that wait for the person, shown as a badge on the entry. */
  pendingApprovals: number
}

/** The entries of the Automations group: Tasks, Approvals and Skills. */
export function automationNavChildren(options: AutomationNavOptions): NavChild[] {
  const { t } = options
  const group = { groupKey: 'automations', group: t('nav.groupAutomations') }
  const children: NavChild[] = []
  if (options.savedTasks) {
    children.push({
      key: 'saved-tasks',
      path: '/tasks',
      label: t('nav.savedTasks'),
      icon: ClockIcon,
      ...group,
    })
  }
  if (options.approvals) {
    children.push({
      key: 'approvals',
      path: '/approvals',
      label: t('nav.approvals'),
      icon: CheckBadgeIcon,
      badge: options.pendingApprovals > 0 ? String(options.pendingApprovals) : undefined,
      ...group,
    })
  }
  children.push({
    key: 'skills',
    path: '/skills',
    label: t('nav.skills'),
    icon: BoltIcon,
    ...group,
  })
  return children
}
