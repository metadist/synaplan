import { useI18n } from 'vue-i18n'
import { stepDuration } from '@/services/chat/run/runSteps'

/** A grey line that opens: quiet until hovered or focused. */
export const TOGGLE =
  'hover-surface transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]'

/** The chevron shows on hover and focus; a touch screen has no hover, so it stays visible there. */
export const CHEVRON =
  'opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100 group-aria-expanded:opacity-100 [@media(hover:none)]:opacity-100'

/** Says how long something took: "briefly", "4 s", "1 min", "1 min 6 s". */
export function useTook(): (ms: number) => string {
  const { t } = useI18n()
  return (ms) => {
    const took = stepDuration(ms)
    if (took.unit === 'short') return t('chat.run.took.short')
    if (took.unit === 'seconds') return t('chat.run.took.seconds', { count: took.value })
    return took.seconds === 0
      ? t('chat.run.took.minutes', { count: took.value })
      : t('chat.run.took.minutesSeconds', { minutes: took.value, seconds: took.seconds })
  }
}
