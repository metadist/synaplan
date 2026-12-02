import { computed } from 'vue'
import { useChatsStore } from '@/stores/chats'
import { useConfigStore } from '@/stores/config'
import { useFeedbackStore } from '@/stores/userFeedback'
import { useProjectChatsStore } from '@/stores/projectChats'

/**
 * Feedback on an answer ("Not correct", "Correct"). A feedback example is
 * stored with the person's own memories, and a project keeps to itself, so a
 * project chat offers none. The server refuses it there as well.
 */
export function useMessageFeedback() {
  const config = useConfigStore()
  const chats = useChatsStore()
  const projectChats = useProjectChatsStore()

  const isFeedbackServiceAvailable = computed(
    () =>
      config.features.memoryService && !projectChats.projectIdOfChat.has(chats.activeChatId ?? -1)
  )

  return { feedbackStore: useFeedbackStore(), isFeedbackServiceAvailable }
}
