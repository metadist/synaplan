import { computed, type Component, type Ref } from 'vue'
import { useRouter, type Router } from 'vue-router'
import {
  ChartBarIcon,
  ChatBubbleLeftRightIcon,
  DocumentMagnifyingGlassIcon,
  InboxArrowDownIcon,
  UserGroupIcon,
  CircleStackIcon,
} from '@heroicons/vue/24/outline'
import { i18n } from '@/i18n/instance'
import { allLocaleTexts } from './localeTexts'
import { useNavItems } from '@/composables/useNavItems'
import { useSettingsSections, type SettingsSectionLink } from '@/composables/useSettingsSections'
import { useConfigStore } from '@/stores/config'
import { isIamGroupsEnabled, isIamSharingEnabled } from '@/composables/useIamFeature'
import { partnerRoleLinks } from '@/composables/usePartnerNav'
import { settingsDestinations } from './settingsDestinations'
import { appDestinations, usePaletteApps } from './appDestinations'
import type { LocalSearchDoc, SearchResult } from './types'

export interface LocalEntry {
  result: SearchResult
  doc: LocalSearchDoc
}

export interface Destination {
  path: string
  label: string
  breadcrumb: string
  icon: Component
  /** i18n key of extra search words (all locales) for a section inside a page. */
  synonymsKey?: string
  /** Skip the route's title, synonyms and path: other entries share that route. */
  ownWordsOnly?: boolean
}

const AI_SETUP_PATH = '/admin/setup'

/** Search words a page gets from its route: title and synonyms in every locale, and the path. */
function routeWords(router: Router, path: string): string[] {
  const resolved = router.resolve(path)
  const titleKey = typeof resolved.meta.titleKey === 'string' ? resolved.meta.titleKey : null
  const routeName = typeof resolved.name === 'string' ? resolved.name : ''
  return [
    ...(titleKey ? allLocaleTexts(titleKey) : []),
    ...(routeName ? allLocaleTexts(`search.palette.synonyms.${routeName.replace(/-/g, '_')}`) : []),
    path.replace(/[/-]/g, ' '),
  ]
}

/** The account menu's destinations, under the menu's own conditions. */
function accountDestinations(
  settingsSections: SettingsSectionLink[],
  memoryService: boolean
): Destination[] {
  const t = i18n.global.t
  const account = String(t('search.palette.breadcrumb.account'))
  const list: Destination[] = [
    ...settingsDestinations(settingsSections, account),
    {
      path: '/statistics',
      label: String(t('nav.statistics')),
      breadcrumb: account,
      icon: ChartBarIcon,
    },
    {
      path: '/chats',
      label: String(t('pageTitles.allChats')),
      breadcrumb: account,
      icon: ChatBubbleLeftRightIcon,
    },
    {
      path: '/files/search',
      label: String(t('pageTitles.ragSearch')),
      breadcrumb: String(t('nav.files')),
      icon: DocumentMagnifyingGlassIcon,
    },
  ]
  if (memoryService) {
    list.push({
      path: '/memories',
      label: String(t('pageTitles.memories')),
      breadcrumb: account,
      icon: CircleStackIcon,
    })
  }
  if (isIamSharingEnabled()) {
    list.push({
      path: '/chats/incoming',
      label: String(t('pageTitles.incoming')),
      breadcrumb: account,
      icon: InboxArrowDownIcon,
      // A redirect route has no name to read its words from.
      synonymsKey: 'search.palette.synonyms.chats_incoming',
    })
  }
  if (isIamGroupsEnabled()) {
    list.push({
      path: '/groups',
      label: String(t('nav.myGroups')),
      breadcrumb: account,
      icon: UserGroupIcon,
    })
  }
  for (const link of partnerRoleLinks((key) => String(t(key)))) {
    list.push({ path: link.path, label: link.label, breadcrumb: account, icon: link.icon })
  }
  return list
}

/**
 * Destinations the palette can open. Primary navigation comes from
 * `useNavItems()` (flag- and role-filtered, the single source of truth);
 * the Apps directory adds one page per app it lists; account destinations
 * mirror the account menu's own conditions.
 */
export function usePageSources(isOpen: Ref<boolean>) {
  const router = useRouter()
  const configStore = useConfigStore()
  const { navItems, signedIn } = useNavItems()
  const { sections: settingsSections } = useSettingsSections()
  const apps = usePaletteApps(isOpen)
  const t = i18n.global.t

  const destinations = computed<Destination[]>(() => {
    const list: Destination[] = []
    for (const item of navItems.value) {
      if (!item.children || item.children.length === 0) {
        list.push({ path: item.path, label: item.label, breadcrumb: '', icon: item.icon })
        continue
      }
      for (const child of item.children) {
        const breadcrumb = child.group ? `${item.label} › ${child.group}` : item.label
        list.push({ path: child.path, label: child.label, breadcrumb, icon: item.icon })
        if (child.path === AI_SETUP_PATH) {
          list.push({
            path: `${AI_SETUP_PATH}?tab=search`,
            label: String(t('aiInfra.searchModels.title')),
            breadcrumb: `${breadcrumb} › ${child.label} › ${String(t('adminSetup.tabs.search'))}`,
            icon: item.icon,
            synonymsKey: 'search.palette.synonyms.search_models',
          })
          list.push({
            path: '/admin/vectors',
            label: String(t('pageTitles.vectorStorage')),
            breadcrumb: `${breadcrumb} › ${child.label} › ${String(t('adminSetup.tabs.search'))}`,
            icon: CircleStackIcon,
          })
        }
      }
    }

    if (!signedIn.value) return list

    const known = new Set(list.map((dest) => dest.path))
    list.push(
      ...appDestinations(apps.value).filter((dest) => !known.has(dest.path)),
      ...accountDestinations(settingsSections.value, !!configStore.features?.memoryService)
    )
    return list
  })

  const entries = computed<LocalEntry[]>(() =>
    destinations.value.map((dest) => {
      const keywords = [
        ...(dest.synonymsKey ? allLocaleTexts(dest.synonymsKey) : []),
        ...(dest.ownWordsOnly ? [] : routeWords(router, dest.path)),
      ]
      const id = `page:${dest.path}`
      return {
        result: {
          id,
          kind: 'page',
          title: dest.label,
          subtitle: dest.breadcrumb || undefined,
          icon: dest.icon,
          matchedBy: 'local',
          route: dest.path,
        },
        doc: { id, title: dest.label, keywords: keywords.join(' '), subtitle: dest.breadcrumb },
      }
    })
  )

  return { entries }
}
