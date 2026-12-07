import { ref, watch, type Ref } from 'vue'
import { Squares2X2Icon } from '@heroicons/vue/24/outline'
import { i18n } from '@/i18n/instance'
import { loadNamespaces } from '@/i18n/loader'
import { isSupportedLanguage } from '@/i18n/shared'
import { appMessageKey, availableApps, type AppDefinition } from '@/apps/catalog'
import type { Destination } from './pageSources'

/**
 * The apps the person sees on `/apps`, with the directory's own filter.
 * Finding out which are available takes a few requests, so they load the
 * first time the palette opens. The palette is mounted once per account.
 */
export function usePaletteApps(isOpen: Ref<boolean>): Ref<AppDefinition[]> {
  const apps = ref<AppDefinition[]>([])
  let requested = false
  watch(
    isOpen,
    async (open) => {
      if (!open || requested) return
      requested = true
      // App names live in `tools`; a public page may not have loaded it.
      const locale = String(i18n.global.locale.value)
      if (isSupportedLanguage(locale)) await loadNamespaces(locale, ['tools']).catch(() => {})
      apps.value = await availableApps()
    },
    { immediate: true }
  )
  return apps
}

/**
 * The Apps directory's pages: its Connected tab, the API reference and one
 * page per available app, named as on its card. Each app has its own search
 * words under `search.palette.synonyms.apps_<id>`.
 */
export function appDestinations(apps: AppDefinition[]): Destination[] {
  const t = i18n.global.t
  const breadcrumb = String(t('pageTitles.apps'))
  const page = (path: string, label: string, synonymsKey?: string): Destination => ({
    path,
    label,
    breadcrumb,
    icon: Squares2X2Icon,
    synonymsKey,
  })
  return [
    page('/apps/connected', String(t('pageTitles.appsConnected'))),
    page('/apps/api/docs', String(t('pageTitles.configApiDocs'))),
    ...apps.map((app) =>
      page(
        app.to ?? `/apps/${app.id}`,
        String(t(`apps.items.${appMessageKey(app.id)}.name`)),
        `search.palette.synonyms.apps_${app.id.replace(/-/g, '_')}`
      )
    ),
  ]
}
