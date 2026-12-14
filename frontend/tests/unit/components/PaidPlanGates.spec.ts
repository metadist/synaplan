import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

/**
 * A gate asks for "a paid plan", never for a tier.
 *
 * Every paid level opens these features, EDU included, and "PRO" is the name
 * of one seat. So an account on EDU meets no lock here, and the free account
 * that does meet one is told to upgrade its plan, with no tier in the text.
 * The node editor reads the real auth store, where the rule is decided.
 */

const billing = vi.hoisted(() => ({ enabled: true }))

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getApiBaseUrl: () => 'http://localhost:8000',
  refreshAccessToken: vi.fn().mockResolvedValue({ success: true }),
  getConfigSync: () => ({ realtime: { enabled: false, wsUrl: '' } }),
  beginAuthMutation: vi.fn(),
  endAuthMutation: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
  isAuthMutationInProgress: vi.fn().mockReturnValue(false),
  awaitAuthMutation: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('@/stores/realtime', () => ({
  useRealtimeStore: () => ({ disconnect: vi.fn().mockResolvedValue(undefined) }),
}))

vi.mock('@/services/api/chatApi', () => ({
  clearSseToken: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
}))

vi.mock('@/services/apiService', () => ({
  getInFlightRefresh: vi.fn().mockReturnValue(null),
}))

vi.mock('@/stores/userMemories', () => ({
  useMemoriesStore: () => ({ $reset: vi.fn() }),
}))

vi.mock('@/stores/userFeedback', () => ({
  useFeedbackStore: () => ({ $reset: vi.fn() }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ reload: vi.fn().mockResolvedValue(undefined), billing }),
}))

vi.mock('@/services/api/nativeServer', () => ({
  isPurchaseAllowed: () => true,
}))

vi.mock('@/services/api/adminEmbeddingApi', () => ({
  adminEmbeddingApi: { estimate: vi.fn().mockResolvedValue(null) },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@iconify/vue', () => ({
  Icon: { template: '<i />' },
}))

import EmbeddingSwitchModal from '@/components/config/EmbeddingSwitchModal.vue'
import FlowNodeEditor from '@/components/widgets/FlowNodeEditor.vue'
import { useAuthStore } from '@/stores/auth'

/** A tier named in a text: the code of a seat or the word made from it. */
const TIER_NAME = /\b(PRO|Pro|EDU|CORE|Team|Business)\b/

function mountNodeEditorAs(level: string) {
  useAuthStore().user = { id: 1, email: 'ada@example.com', level }
  return mount(FlowNodeEditor, {
    props: { node: { id: 'n1', label: 'Opening hours' }, nodeType: 'response' },
  })
}

/** The response types the editor keeps locked, each by the text of its tooltip. */
function lockedTypes(editor: ReturnType<typeof mountNodeEditorAs>): string[] {
  return editor
    .findAll('button[type="button"]')
    .filter((button) => button.attributes('disabled') !== undefined)
    .map((button) => button.attributes('title') ?? '')
}

describe('gates that open with any paid plan', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    billing.enabled = true
  })

  it.each(['EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS'])(
    'locks no response type for an account on %s',
    (level) => {
      expect(lockedTypes(mountNodeEditorAs(level))).toEqual([])
    }
  )

  it('tells the free account to upgrade its plan, and names no tier', () => {
    const locked = lockedTypes(mountNodeEditorAs('NEW'))

    expect(locked).toEqual([
      'Upgrade your plan to use external sources',
      'Upgrade your plan to use external sources',
    ])
    expect(locked.join(' ')).not.toMatch(TIER_NAME)
  })

  it('asks for a paid plan where the embedding switch is locked', () => {
    const modal = mount(EmbeddingSwitchModal, {
      props: {
        open: true,
        toModelId: 1,
        targetModelName: 'model',
        targetModelProvider: 'provider',
        guardReason: 'requires_premium',
        guardCurrentLevel: 'NEW',
        cooldownEndsAt: null,
      },
      global: { stubs: { Teleport: true, Transition: false } },
    })

    const banner = modal.get('[data-testid="banner-premium-required"]')
    expect(banner.text()).toContain('part of a paid plan')
    expect(banner.get('[data-testid="btn-upgrade-cta"]').text()).toBe('Upgrade your plan')
    expect(banner.text()).not.toMatch(TIER_NAME)
  })
})
