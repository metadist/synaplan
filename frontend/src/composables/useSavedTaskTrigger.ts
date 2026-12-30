import { computed, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SavedTask } from '@/services/api/savedTasksApi'
import { cronSentence } from '@/utils/agentTriggerText'

/**
 * What starts a saved task when that is not one of the schedules its card can
 * offer: a cron schedule, a mail rule, or a watched file or folder.
 */
export function useSavedTaskTrigger(task: () => SavedTask): {
  fixedTrigger: ComputedRef<string>
  lockedTrigger: ComputedRef<boolean>
  ownTriggerOption: ComputedRef<{ value: string; label: string } | null>
} {
  const { t } = useI18n()

  const isMail = computed(() => task().triggerType === 'inbound_email')
  const isCron = computed(
    () => task().triggerType === 'schedule' && task().triggerConfig?.kind === 'cron'
  )
  const isSetByAgent = computed(() => typeof task().triggerConfig?.agentTrigger === 'string')

  /** The trigger in words. Empty for one the select or the card's summary already names. */
  const fixedTrigger = computed((): string => {
    if (task().triggerType === 'file_event') {
      return t('config.savedTasks.schedule.watchedFolder')
    }
    const agent = task().agent
    if (agent && !agent.hasTrigger) {
      const says = task().enabled ? 'removedOnAgent' : 'goneFromAgent'
      return t(`config.savedTasks.schedule.${says}`, { agent: agent.name })
    }
    if (isMail.value) {
      return agent ? t('config.savedTasks.schedule.mailRuleByAgent', { agent: agent.name }) : ''
    }
    if (!isCron.value) return ''
    const config = task().triggerConfig ?? {}
    // The scheduler reads `cron` when `expression` is missing; so does this line.
    const written = [config.expression, config.cron].find(
      (value): value is string => typeof value === 'string' && value !== ''
    )
    const expression = written ?? ''
    const tz = typeof config.tz === 'string' && config.tz ? config.tz : 'UTC'
    return agent
      ? t('config.savedTasks.schedule.setByAgent', {
          agent: agent.name,
          when: cronSentence(expression, t) ?? expression,
          tz,
        })
      : t('config.savedTasks.schedule.custom', { expression, tz })
  })

  /**
   * The agent's own schedule or mail rule and a watch are changed where they
   * were made: any choice in the select would replace them. Without an agent
   * the card is the only place to give the task another trigger, such as a
   * copied mail task whose new owner has no mailbox for it.
   */
  const lockedTrigger = computed(
    () =>
      task().triggerType === 'file_event' || (isSetByAgent.value && (isMail.value || isCron.value))
  )

  /** The select's entry for a trigger it shows but does not offer. */
  const ownTriggerOption = computed(() => {
    if (isMail.value) {
      return { value: 'inbound_email', label: t('config.savedTasks.schedule.mailOption') }
    }
    return isCron.value
      ? { value: 'cron', label: t('config.savedTasks.schedule.customOption') }
      : null
  })

  return { fixedTrigger, lockedTrigger, ownTriggerOption }
}
