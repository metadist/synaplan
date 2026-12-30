import { computed, ref, type ComputedRef, type Ref } from 'vue'
import type { DescribedAgent } from '@/services/api/agentsApi'
import { useAgentsStore } from '@/stores/agents'
import type { TestMessage } from '@/utils/agentTriggerText'

export type OpenPoint = DescribedAgent['openPoints'][number]

/** Whether "More settings" is open. It stays the way the person left it, from agent to agent. */
const moreOpen = ref(false)
/** What the test panel is asked to try next; null text only puts the cursor there. */
const testRequest = ref<TestMessage | null>(null)
const testRequests = ref(0)
/** The agent a description just became, with what it left open. */
const justDescribed = ref<DescribedAgent | null>(null)
const mailFormRequests = ref(0)

/** What the parts of the builder tell each other: the card on top asks, the test panel answers. */
export function useAgentBuilder(): {
  moreOpen: Ref<boolean>
  testRequest: Ref<TestMessage | null>
  testRequests: Ref<number>
  tryNow: (message: TestMessage | null) => void
  described: ComputedRef<DescribedAgent | null>
  setDescribed: (agent: DescribedAgent | null) => void
  settle: (points: OpenPoint[]) => void
  mailboxConnected: () => void
  mailFormRequests: Ref<number>
  openMailForm: () => void
} {
  const store = useAgentsStore()
  /** Only for the agent it is about, and only until that agent is in use. */
  const described = computed(() => {
    const current = store.current
    return justDescribed.value?.agentId === current?.id && current?.status === 'draft'
      ? justDescribed.value
      : null
  })

  function tryNow(message: TestMessage | null): void {
    testRequest.value = message
    testRequests.value += 1
  }

  function setDescribed(agent: DescribedAgent | null): void {
    justDescribed.value = agent
  }

  /** The person has taken care of these. Once the mailbox is chosen, its form starts empty again. */
  function settle(points: OpenPoint[]): void {
    const agent = justDescribed.value
    if (!agent) return
    const openPoints = agent.openPoints.filter((point) => !points.includes(point))
    const mailboxOpen = openPoints.some((point) => point.endsWith('_mailbox'))
    justDescribed.value = { ...agent, openPoints, mail: mailboxOpen ? agent.mail : null }
  }

  /** There is a mailbox by now, and only the choice is left. */
  function mailboxConnected(): void {
    const agent = justDescribed.value
    if (!agent) return
    justDescribed.value = {
      ...agent,
      openPoints: agent.openPoints.map((point) =>
        point === 'connect_mailbox' ? 'choose_mailbox' : point
      ),
    }
  }

  function openMailForm(): void {
    mailFormRequests.value += 1
  }

  return {
    moreOpen,
    testRequest,
    testRequests,
    tryNow,
    described,
    setDescribed,
    settle,
    mailboxConnected,
    mailFormRequests,
    openMailForm,
  }
}
