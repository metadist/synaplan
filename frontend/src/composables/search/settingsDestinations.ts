import { Cog6ToothIcon } from '@heroicons/vue/24/outline'
import { i18n } from '@/i18n/instance'
import { SETTINGS_SECTION_ICONS } from '@/components/settings/settingsSectionIcons'
import type { SettingsSectionLink } from '@/composables/useSettingsSections'
import type { Destination } from './pageSources'

/**
 * Sections without an entry of their own. Profile is what a bare `/settings`
 * opens, so Preferences stands for it. Delete account would lead every
 * "account" search to the deletion page; the settings list keeps it.
 */
const LEFT_OUT = new Set(['profile', 'delete'])

/** The person's own settings pages: what `#` finds for everyone. */
export function isOwnSettingsRoute(route: string | undefined): boolean {
  return route === '/settings' || route?.startsWith('/settings/') === true
}

/**
 * Preferences plus one palette page per other settings section. A bare
 * `/settings` opens Profile, so a word for the theme, the language or the
 * password has to name the section that holds it, or the click lands on a
 * page without that setting. A section is found by its own label and words
 * only: the title and path it shares with Preferences would let every
 * section crowd Preferences out of a "settings" search.
 */
export function settingsDestinations(
  sections: SettingsSectionLink[],
  account: string
): Destination[] {
  const t = i18n.global.t
  const preferences = String(t('nav.preferences'))
  const breadcrumb = `${account} › ${preferences}`
  return [
    { path: '/settings', label: preferences, breadcrumb: account, icon: Cog6ToothIcon },
    ...sections
      .filter((section) => !LEFT_OUT.has(section.slug))
      .map((section) => ({
        path: `/settings/${section.slug}`,
        label: String(t(section.labelKey)),
        breadcrumb,
        icon: SETTINGS_SECTION_ICONS[section.slug] ?? Cog6ToothIcon,
        synonymsKey: `search.palette.synonyms.settings_${section.slug}`,
        ownWordsOnly: true,
      })),
  ]
}
