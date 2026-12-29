import { useI18n } from 'vue-i18n'
import { agentsApi, type AgentTriggers } from '@/services/api/agentsApi'

/**
 * Publishing and restoring an agent turn on every task it has on, also one the
 * owner turned off on the tasks page. This is the sentence that says so before
 * the person confirms; empty when no task is turned on again.
 */
export function useTaskStartNotice(): {
  beforePublish: (agentId: number) => Promise<string>
  beforeRestore: (agentId: number) => Promise<string>
} {
  const { t } = useI18n()

  async function notice(
    agentId: number,
    pick: (state: AgentTriggers) => string[] | undefined
  ): Promise<string> {
    let names: string[] | undefined
    try {
      names = pick(await agentsApi.triggers(agentId))
    } catch {
      names = undefined
    }
    if (!names) return t('assistants.tasksMayStart')
    return names.length > 0 ? t('assistants.tasksStart', { names: names.join('\n · ') }) : ''
  }

  return {
    beforePublish: (agentId) => notice(agentId, (state) => state.startsOnPublish),
    beforeRestore: (agentId) => notice(agentId, (state) => state.startsOnRestore),
  }
}
