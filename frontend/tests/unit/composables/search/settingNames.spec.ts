import { afterEach, describe, expect, it } from 'vitest'
import { supportedLanguages } from '@/i18n'
import { i18n } from '@/i18n/instance'
import { localizedSettingName } from '@/composables/search/settingNames'
import { loadAllMessages } from '@/i18n/loadAllMessages'

type ConfigCatalog = {
  admin: { config: { fields: Record<string, string>; fieldNames: Record<string, string> } }
}

const configOf = (locale: string) => (loadAllMessages(locale) as ConfigCatalog).admin.config

/** The name goes into "Change {name} for everyone?" and every toast. */
const MAX_NAME_LENGTH = 60

describe('localizedSettingName', () => {
  const initialLocale = i18n.global.locale.value

  afterEach(() => {
    i18n.global.locale.value = initialLocale
  })

  it('names a setting whose config text is a sentence by its short name', () => {
    i18n.global.locale.value = 'en'
    expect(localizedSettingName('COMPUTE_REQUIRE_TIER')).toBe('Minimum isolation for file work')
    i18n.global.locale.value = 'de'
    expect(localizedSettingName('COMPUTE_REQUIRE_TIER')).toBe('Mindest-Isolierung für Dateiarbeit')
  })

  it('keeps the config text when it already is a short name', () => {
    i18n.global.locale.value = 'en'
    expect(localizedSettingName('TIKA_BASE_URL')).toBe('Apache Tika URL')
  })

  it('prefers the feature name for a feature switch', () => {
    i18n.global.locale.value = 'en'
    expect(localizedSettingName('FEATURE_SEARCH_AI_ENABLED')).toBe('AI help in search')
  })

  it.each([...supportedLanguages])('gives every config field a short name in %s', (locale) => {
    i18n.global.locale.value = locale
    const { fields, fieldNames } = configOf(locale)
    for (const key of Object.keys(fieldNames)) {
      expect(fields, `fieldNames.${key} names no config field`).toHaveProperty(key)
    }
    const sentences = Object.keys(fields).filter((key) => {
      const name = localizedSettingName(key) ?? ''
      return name.length > MAX_NAME_LENGTH || /\.$|\. /.test(name)
    })
    expect(sentences, 'add a short name under admin.config.fieldNames').toEqual([])
  })
})
