import { readStored, removeStored, writeStored } from '@/utils/safeStorage'
import {
  defaultLanguage,
  isSupportedLanguage,
  languageFromAddress,
  type SupportedLanguage,
} from './shared'

/** The widget shares its storage with the page around it, so its key says whose it is. */
export const WIDGET_LANGUAGE_KEY = 'synaplan_widget_language'

/** A key of the host page. The widget follows it and never writes it. */
const HOST_LANGUAGE_KEY = 'language'

interface RememberedLanguage {
  language: SupportedLanguage
  /** What the host page's key named at that time. A later change there is the newer choice. */
  host: SupportedLanguage | null
}

function toLanguage(value: unknown): SupportedLanguage | null {
  return typeof value === 'string' && isSupportedLanguage(value) ? value : null
}

function readRemembered(): RememberedLanguage | null {
  try {
    const stored = JSON.parse(readStored(WIDGET_LANGUAGE_KEY) ?? 'null')
    const language = toLanguage(stored?.language)
    return language && { language, host: toLanguage(stored.host) }
  } catch {
    return null
  }
}

function remember(remembered: RememberedLanguage): void {
  writeStored(WIDGET_LANGUAGE_KEY, JSON.stringify(remembered))
}

/**
 * The language of the embedded widget: `?lang=` in the address of the host
 * page, then the newer of what an earlier `?lang=` left behind and the host
 * page's own `language` key. It must not change anything the host page can see.
 */
export function getWidgetLanguage(): SupportedLanguage {
  if (typeof window === 'undefined') {
    return 'en'
  }

  const host = toLanguage(readStored(HOST_LANGUAGE_KEY))
  const fromAddress = languageFromAddress()
  if (fromAddress) {
    remember({ language: fromAddress, host })
    return fromAddress
  }

  const remembered = readRemembered()
  if (remembered && (host === null || host === remembered.host)) {
    return remembered.language
  }
  if (remembered) {
    removeStored(WIDGET_LANGUAGE_KEY)
  }
  return host ?? defaultLanguage()
}
