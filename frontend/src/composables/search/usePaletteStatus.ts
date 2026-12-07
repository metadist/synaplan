import { computed, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { REMOTE_MIN_CHARS, type RemoteStatus } from './useRemoteSearch'
import type { AiStatus } from './useSearchInterpret'
import type { SearchScope } from './useSmartSearch'

/**
 * The one-sentence lines above the results: what to type (also after a bare
 * `>`, `#` or `@`), "nothing found" only once the server was asked, and how
 * the server tiers answered (U8 — never a silent gap).
 */
export function usePaletteStatus(state: {
  parsed: Ref<{ scope: SearchScope; text: string }>
  hasMatches: Ref<boolean>
  remoteStatus: Ref<RemoteStatus>
  semanticAvailable: Ref<boolean>
  indexing: Ref<boolean>
  aiStatus: Ref<AiStatus>
  aiOutcome: Ref<string | null>
}) {
  const { t } = useI18n()

  const statusText = computed(() => {
    const { scope, text } = state.parsed.value
    if (text === '') {
      return scope === 'all'
        ? t('search.palette.emptyHint')
        : t(`search.palette.scopeHint.${scope}`)
    }
    if (state.hasMatches.value) return ''
    if (state.remoteStatus.value === 'loading') return t('search.palette.remote.searching')
    // Commands are all local; anything else was not asked of the server yet.
    if (scope !== 'command' && text.length < REMOTE_MIN_CHARS) {
      return t('search.palette.minChars', { count: REMOTE_MIN_CHARS })
    }
    return t('search.palette.noResults', { query: text })
  })

  const remoteNote = computed(() => {
    switch (state.remoteStatus.value) {
      case 'error':
        return t('search.palette.remote.unavailable')
      case 'rateLimited':
        return t('search.palette.remote.rateLimited')
      case 'ready':
        if (state.indexing.value) return t('search.palette.remote.indexing')
        if (!state.semanticAvailable.value) return t('search.palette.remote.keywordOnly')
        return ''
      default:
        return ''
    }
  })

  const aiNote = computed(() => {
    switch (state.aiStatus.value) {
      case 'loading':
        return t('search.palette.ai.thinking')
      case 'failed':
        return t('search.palette.ai.failed')
      case 'rateLimited':
        return t('search.palette.ai.rateLimited')
      case 'limitReached':
        return t('search.palette.ai.limitReached')
      case 'ready':
        return state.aiOutcome.value === 'no_match' ? t('search.palette.ai.noMatch') : ''
      default:
        return ''
    }
  })

  return { statusText, remoteNote, aiNote }
}
