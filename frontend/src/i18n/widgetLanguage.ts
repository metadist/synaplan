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

function readLanguage(key: string): SupportedLanguage | null {
  try {
    const stored = localStorage.getItem(key)
    return stored && isSupportedLanguage(stored) ? stored : null
  } catch {
    return null
  }
}

function rememberLanguage(lang: SupportedLanguage): void {
  try {
    localStorage.setItem(WIDGET_LANGUAGE_KEY, lang)
  } catch {
    // Storage is blocked on this page: the language holds for this page view.
  }
}

/**
 * The language of the embedded widget: `?lang=` in the address of the host
 * page, then the one an earlier `?lang=` left behind, then the host page's own
 * `language` key. It must not change anything the host page can see.
 */
export function getWidgetLanguage(): SupportedLanguage {
  if (typeof window === 'undefined') {
    return 'en'
  }

  const fromAddress = languageFromAddress()
  if (fromAddress) {
    rememberLanguage(fromAddress)
    return fromAddress
  }

  return readLanguage(WIDGET_LANGUAGE_KEY) ?? readLanguage(HOST_LANGUAGE_KEY) ?? defaultLanguage()
}
