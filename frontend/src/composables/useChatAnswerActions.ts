import { reactive } from 'vue'

import { useAnswerFeedback } from '@/composables/useAnswerFeedback'
import { useChatApprovals } from '@/composables/useChatApprovals'
import { useChatMemories } from '@/composables/useChatMemories'
import { useMessageMediaJobs } from '@/composables/useMessageMediaJobs'
import { useMessageReport } from '@/composables/useMessageReport'
import { useHistoryStore } from '@/stores/history'

/**
 * What a reader does with the answers of a chat: approve a tool call, keep
 * or drop a memory, mark an answer wrong, report it, follow its media jobs.
 */
export function useChatAnswerActions() {
  const history = useHistoryStore()
  return {
    approvals: reactive(useChatApprovals()),
    memories: reactive(useChatMemories()),
    // Feedback on the AI in your own chat, a report against the content in a
    // chat someone shared with you. The server decides which.
    report: reactive(useMessageReport()),
    feedback: reactive(useAnswerFeedback(() => history.messages)),
    mediaJobs: useMessageMediaJobs(),
  }
}

export type ChatAnswerActions = ReturnType<typeof useChatAnswerActions>
