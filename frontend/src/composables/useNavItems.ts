import { computed, readonly, ref, watch, type Component } from 'vue'
import { useRoute } from 'vue-router'
import {
  AdjustmentsHorizontalIcon,
  BoltIcon,
  BookOpenIcon,
  BuildingOffice2Icon,
  ChatBubbleBottomCenterTextIcon,
  CheckBadgeIcon,
  ClockIcon,
  Cog6ToothIcon,
  CpuChipIcon,
  FolderIcon,
  IdentificationIcon,
  PuzzlePieceIcon,
  ShieldCheckIcon,
  Squares2X2Icon,
  WrenchScrewdriverIcon,
} from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import { useConfigStore } from '../stores/config'
import { useApprovalsStore } from '../stores/approvals'
import { getFeaturesStatus, type FeaturesStatus } from '../services/featuresService'
import { modelStatusApi } from '../services/api/adminModelStatusApi'
import { partnersApi } from '../services/api/partnersApi'
import { isSavedTasksEnabled } from './useSavedTasksFeature'
import { idsReportedAsDown, servicesNeedingAttention } from '../utils/serviceReadiness'
import { pluginLabel } from '../utils/pluginLabel'
import { isApprovalsEnabled } from './useApprovalsFeature'
import { isAgentsEnabled } from './useAgentsFeature'
import { capacityNavEntries } from './useCapacityNav'
import { adminUserNavEntries } from './useAdminUserNav'
import { meetingNotesNavEntries } from './useMeetingNotesNav'
import { salesPartnerNavEntries } from './usePartnerNav'

export interface NavChild {
  /** Stable identifier used for data-testid — never derived from the route path */
  key: string
  path: string
  label: string
  badge?: string
  /** Glyph in the desktop context panel */
  icon?: Component
  /** Translated group label shown in the first-level Manage flyout */
  group?: string
  /** Stable group id (`assistants`, `channels`, …) for testids and nesting */
  groupKey?: string
  /** Sub-pages opened from this entry that keep it highlighted. */
  alsoActiveOn?: string[]
}

export interface NavChildGroup {
  /** Stable group id, or null for a flat (ungrouped) list */
  key: string | null
  group: string | null
  items: NavChild[]
}

/**
 * Splits a children list into consecutive sections by their `groupKey` (falling
 * back to the translated `group` label) so both nav surfaces (desktop flyout,
 * mobile drawer) render the same hierarchy. Ungrouped children form a
 * header-less leading section.
 */
export function groupNavChildren(children: NavChild[] | undefined): NavChildGroup[] {
  if (!children || children.length === 0) return []
  if (!children.some((c) => c.group || c.groupKey)) {
    return [{ key: null, group: null, items: children }]
  }

  const groups: NavChildGroup[] = []
  let currentKey: string | null = null
  for (const child of children) {
    const key = child.groupKey ?? child.group ?? null
    if (key !== currentKey || groups.length === 0) {
      currentKey = key
      groups.push({ key: child.groupKey ?? null, group: child.group ?? null, items: [] })
    }
    groups[groups.length - 1].items.push(child)
  }
  return groups
}

/** True when children should render as a two-level flyout / accordion. */
export function hasNestedNavGroups(children: NavChild[] | undefined): boolean {
  return !!children?.some((child) => !!child.groupKey)
}

/**
 * Section-overview children share the parent's path (Inbound is `/channels`).
 * Match those exactly so `/channels/widgets` does not light up Inbound;
 * every other child uses prefix match.
 */
export function isNavChildActive(child: NavChild, sectionPath: string, routePath: string): boolean {
  if (child.alsoActiveOn?.some((path) => routePath.startsWith(path))) return true
  return child.path === sectionPath ? routePath === child.path : routePath.startsWith(child.path)
}

export interface NavItem {
  /** Stable identifier used for data-testid — never derived from the route path */
  key: string
  path: string
  label: string
  /** Longer description for title/aria — the visible label stays short */
  description?: string
  icon: Component
  isUpgrade?: boolean
  requiresAuth?: boolean
  gateFeature?: string
  children?: NavChild[]
}

// Module-scoped so the desktop rail and the mobile nav share one fetch.
const disabledFeaturesCount = ref(0)
const offlineModelsCount = ref(0)
const servicesDownCount = ref(0)
/** Partners needs a public https address; an opened membership stays listed so it can be closed. */
const partnersListed = ref(false)
let featureStatusRequested = false

/** Model health reports its latest count so the Operate badge never lags behind the page. */
export function setModelsNeedingAttention(count: number): void {
  offlineModelsCount.value = count
}

export const modelsNeedingAttention = readonly(offlineModelsCount)

/**
 * Switched-off features and stopped services share the System status badge;
 * a feature that is off because its service stopped counts once.
 */
export function setFeatureStatusCounts(status: FeaturesStatus): void {
  const reported = idsReportedAsDown(status.services)
  disabledFeaturesCount.value = Object.values(status.features ?? {}).filter(
    (f) => !f.enabled && !reported.has(f.id)
  ).length
  servicesDownCount.value = servicesNeedingAttention(status.services)
}

async function loadFeatureCounts(): Promise<void> {
  try {
    setFeatureStatusCounts(await getFeaturesStatus())
  } catch {
    disabledFeaturesCount.value = 0
    servicesDownCount.value = 0
  }
}

/**
 * Workspace seam — one named predicate per nav context
 * (20260828-interface-streamlining-sprint / contract §6).
 * When a real workspace capability exists later, only `canSeeManage` changes.
 */
export const canSeeWork = (): boolean => true
export const canSeeManage = (signedIn: boolean): boolean => signedIn
export const canSeeOperate = (isAdmin: boolean): boolean => isAdmin

const LAST_MANAGE_KEY = 'synaplan.nav.lastManage'
const LAST_OPERATE_KEY = 'synaplan.nav.lastOperate'

export function rememberNavDestination(context: 'manage' | 'operate', path: string): void {
  try {
    localStorage.setItem(context === 'manage' ? LAST_MANAGE_KEY : LAST_OPERATE_KEY, path)
  } catch {
    // Private mode / storage blocked — last destination is optional.
  }
}

export function lastNavDestination(context: 'manage' | 'operate'): string | null {
  try {
    return localStorage.getItem(context === 'manage' ? LAST_MANAGE_KEY : LAST_OPERATE_KEY)
  } catch {
    return null
  }
}

/**
 * Single source of truth for the primary navigation.
 * Consumed by the desktop rail (SidebarV2) and the mobile drawer so the
 * two surfaces can never drift apart.
 */
export function useNavItems() {
  const { t } = useI18n()
  const route = useRoute()
  const authStore = useAuthStore()
  const configStore = useConfigStore()
  const approvalsStore = useApprovalsStore()

  const isGuestMode = computed(() => !authStore.isAuthenticated)
  const signedIn = computed(() => authStore.isAuthenticated)

  const loadFeatureStatus = async () => {
    if (!authStore.isAdmin || !authStore.isAuthenticated) return
    if (featureStatusRequested) return
    featureStatusRequested = true
    await loadFeatureCounts()

    // Both admin badges load together: they share the same trigger, the same
    // admin guard and the same once-per-session flag, and splitting them would
    // mean two entry points for callers to remember.
    try {
      const status = await modelStatusApi.getStatus()
      offlineModelsCount.value = status.summary.needsAttention
    } catch {
      offlineModelsCount.value = 0
    }

    try {
      const membership = await partnersApi.membership()
      partnersListed.value = membership.reachable || membership.opened
    } catch {
      partnersListed.value = false
    }
  }

  const navItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [
      {
        key: 'chat',
        path: '/',
        label: t('nav.history'),
        description: t('nav.historyDescription'),
        icon: ClockIcon,
      },
    ]

    // Guests: Chat + Sign in only. Sources is everyday work for signed-in users.
    if (canSeeManage(signedIn.value)) {
      items.push({
        key: 'files',
        path: '/files',
        label: t('nav.files'),
        description: t('nav.filesDescription'),
        icon: FolderIcon,
        requiresAuth: true,
        gateFeature: 'files',
      })

      const assistants = t('nav.groupAssistants')
      const automations = t('nav.groupAutomations')
      const apps = t('nav.groupApps')

      const grouped = (groupKey: string, group: string) => ({ groupKey, group })

      const manageChildren: NavChild[] = [
        ...(isAgentsEnabled()
          ? [
              {
                key: 'assistants',
                path: '/ai/agents',
                label: t('nav.assistants'),
                icon: IdentificationIcon,
                ...grouped('assistants', assistants),
              },
            ]
          : []),
        {
          key: 'saved-prompts',
          path: '/prompts',
          label: t('nav.prompts'),
          icon: BookOpenIcon,
          ...grouped('assistants', assistants),
        },
        ...(isSavedTasksEnabled()
          ? [
              {
                key: 'saved-tasks',
                path: '/tasks',
                label: t('nav.savedTasks'),
                icon: ClockIcon,
                ...grouped('automations', automations),
              },
            ]
          : []),
        ...(isApprovalsEnabled()
          ? [
              {
                key: 'approvals',
                path: '/approvals',
                label: t('nav.approvals'),
                icon: CheckBadgeIcon,
                badge:
                  approvalsStore.pendingCount > 0 ? String(approvalsStore.pendingCount) : undefined,
                ...grouped('automations', automations),
              },
            ]
          : []),
        {
          key: 'skills',
          path: '/skills',
          label: t('nav.skills'),
          icon: BoltIcon,
          ...grouped('automations', automations),
        },
        {
          key: 'ai-models',
          path: '/ai/models',
          label: t('nav.configAiModels'),
          icon: CpuChipIcon,
          ...grouped('settings', t('nav.groupSettings')),
        },
        {
          key: 'apps',
          path: '/apps',
          label: t('nav.allApps'),
          icon: Squares2X2Icon,
          ...grouped('apps', apps),
        },
        {
          key: 'chat-widget',
          path: '/channels/widgets',
          label: t('nav.toolsChatWidget'),
          icon: ChatBubbleBottomCenterTextIcon,
          ...grouped('apps', apps),
        },
      ]

      items.push({
        key: 'manage',
        // No child uses this path, so every child (including `/apps`) keeps
        // prefix matching; the URL itself redirects to the apps directory.
        path: '/channels',
        label: t('nav.manage'),
        description: t('nav.manageDescription'),
        icon: WrenchScrewdriverIcon,
        requiresAuth: true,
        gateFeature: 'channels',
        children: manageChildren,
      })
    }

    if (signedIn.value && configStore.plugins.length > 0) {
      items.push({
        key: 'plugins',
        path: '/plugins',
        label: t('nav.plugins'),
        icon: PuzzlePieceIcon,
        requiresAuth: true,
        children: configStore.plugins.map((plugin) => ({
          key: `plugin-${plugin.name ?? 'unknown'}`,
          path: `/plugins/${plugin.name}`,
          icon: PuzzlePieceIcon,
          label: pluginLabel(plugin) || t('common.unknown'),
        })),
      })
    }

    if (canSeeOperate(authStore.isAdmin)) {
      // Status, then people and cost, then how loaded the servers are, then
      // AI, then platform settings. Model health is a tab of AI infrastructure.
      const badge = (count: number) => (count > 0 ? String(count) : undefined)
      const adminChildren: NavChild[] = [
        {
          key: 'admin-dashboard',
          path: '/admin',
          label: t('nav.adminDashboard'),
          icon: Squares2X2Icon,
        },
        {
          key: 'admin-features',
          path: '/admin/features',
          label: t('nav.adminFeatureStatus'),
          icon: AdjustmentsHorizontalIcon,
          badge: badge(disabledFeaturesCount.value + servicesDownCount.value),
        },
        ...adminUserNavEntries({ people: t('nav.adminPeople'), usage: t('nav.adminUsage') }),
        ...salesPartnerNavEntries(t('nav.adminSalesPartners')),
        ...(partnersListed.value
          ? [
              {
                key: 'admin-partners',
                path: '/admin/partners',
                label: t('nav.adminPartners'),
                icon: BuildingOffice2Icon,
              },
            ]
          : []),
        ...capacityNavEntries(t('nav.adminCapacity')),
        {
          key: 'admin-setup',
          path: '/admin/setup',
          label: t('nav.adminProviderSetup'),
          icon: CpuChipIcon,
          badge: badge(offlineModelsCount.value),
          alsoActiveOn: ['/admin/vectors'],
        },
        {
          key: 'admin-config',
          path: '/admin/config',
          label: t('nav.adminSystemConfig'),
          icon: Cog6ToothIcon,
        },
        ...meetingNotesNavEntries(t('nav.adminMeetingNotes')),
      ]

      items.push({
        key: 'admin',
        path: '/admin',
        label: t('nav.admin'),
        icon: ShieldCheckIcon,
        children: adminChildren,
      })
    }

    return items
  })

  const isItemActive = (item: NavItem): boolean => {
    if (item.path === '/') {
      return route.path === '/' || route.path.startsWith('/chat')
    }
    if (item.key === 'files') {
      // /files and /files/search are tabs of the same surface.
      return route.path.startsWith('/files')
    }
    if (item.children && item.children.length > 0) {
      return item.children.some((child) => isNavChildActive(child, item.path, route.path))
    }
    return route.path.startsWith(item.path)
  }

  watch(
    () => route.path,
    (path) => {
      const manage = navItems.value.find((item) => item.key === 'manage')
      if (manage?.children?.some((child) => isNavChildActive(child, manage.path, path))) {
        rememberNavDestination('manage', path)
      }
      const operate = navItems.value.find((item) => item.key === 'admin')
      if (
        operate?.children?.some((child) => path === child.path || path.startsWith(`${child.path}/`))
      ) {
        rememberNavDestination('operate', path)
      }
    }
  )

  return { navItems, isItemActive, isGuestMode, loadFeatureStatus, signedIn }
}
