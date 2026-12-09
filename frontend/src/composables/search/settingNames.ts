import { i18n } from '@/i18n/instance'

/**
 * The translated name of a system setting, where the app has one: feature
 * switches (People policies), the short names of settings whose config text
 * is a whole sentence, and the fields the config page labels itself.
 * Null means only the server's English title exists.
 *
 * `admin.config.fields.*` is the help text the config page shows under each
 * field. Most are a short phrase that also works as a name; a setting whose
 * text is a sentence gets an entry in `admin.config.fieldNames.*`, or the
 * name would fill the confirmation title and every toast.
 */
export function localizedSettingName(key: string): string | null {
  const { t, te } = i18n.global
  const candidates = [
    key.startsWith('FEATURE_') ? `people.policies.feature.${key.slice('FEATURE_'.length)}` : null,
    `admin.config.fieldNames.${key}`,
    `admin.config.fields.${key}`,
  ]
  const found = candidates.find((candidate) => candidate !== null && te(candidate))
  return found ? String(t(found)) : null
}
