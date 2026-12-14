/**
 * The name of an account level, for a place that shows one to a person.
 *
 * A stored level is a code, and the code of Legacy Pro is LPRO, which nobody
 * should have to read. The names live in `admin.users.levelName`, a
 * namespace every signed-in page has loaded: "EDU", "Legacy Pro", "Team".
 * A code without a name is shown as it is.
 */
import { useI18n } from 'vue-i18n'

export function useLevelName() {
  const { t, te } = useI18n()

  function levelName(level: string): string {
    const key = `admin.users.levelName.${level}`
    return te(key) ? t(key) : level
  }

  return { levelName }
}
