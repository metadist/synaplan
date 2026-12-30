import { ref, type Ref } from 'vue'
import type { TestMessage } from '@/utils/agentTriggerText'

/** Whether "More settings" is open. It stays the way the person left it, from agent to agent. */
const moreOpen = ref(false)
/** What the test panel is asked to try next; null text only puts the cursor there. */
const testRequest = ref<TestMessage | null>(null)
const testRequests = ref(0)

/** What the parts of the builder tell each other: the card on top asks, the test panel answers. */
export function useAgentBuilder(): {
  moreOpen: Ref<boolean>
  testRequest: Ref<TestMessage | null>
  testRequests: Ref<number>
  tryNow: (message: TestMessage | null) => void
} {
  function tryNow(message: TestMessage | null): void {
    testRequest.value = message
    testRequests.value += 1
  }

  return { moreOpen, testRequest, testRequests, tryNow }
}
