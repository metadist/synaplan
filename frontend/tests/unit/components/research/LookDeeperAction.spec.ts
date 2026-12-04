import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia, type Pinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import LookDeeperAction from '@/components/research/LookDeeperAction.vue'
import { emptyProgress } from '@/services/chat/stream/handlers/research'
import type { ResearchCapabilities } from '@/services/api/researchApi'
import { useResearchStore } from '@/stores/research'

vi.mock('@/services/api/researchApi', () => ({
  fetchResearchCapabilities: vi.fn(),
  fetchResearchEvents: vi.fn(async () => ''),
}))

const messages = { en: { research: { lookDeeper: 'Look deeper' } } }

let pinia: Pinia

function capabilities(automatic: boolean): ResearchCapabilities {
  return { enabled: true, automatic } as ResearchCapabilities
}

function mountAction(props: { effort?: string | null; effortNotice?: string | null }) {
  return mount(LookDeeperAction, {
    props,
    global: { plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages })] },
  })
}

const button = '[data-testid="btn-look-deeper"]'

describe('LookDeeperAction', () => {
  beforeEach(() => {
    pinia = createPinia()
    setActivePinia(pinia)
  })

  it('is offered under a short answer while automatic research is on, and asks for the run on a click', async () => {
    useResearchStore().capabilities = capabilities(true)
    const wrapper = mountAction({ effort: 'lookup' })

    await wrapper.find(button).trigger('click')

    expect(wrapper.find(button).attributes('disabled')).toBeUndefined()
    expect(wrapper.emitted('look-deeper')).toHaveLength(1)
  })

  it('is offered under an answer that began with a limit sentence', () => {
    useResearchStore().capabilities = capabilities(true)

    expect(mountAction({ effort: 'research', effortNotice: 'cost' }).find(button).exists()).toBe(
      true
    )
  })

  it('is absent while research is off or does not start on its own', () => {
    expect(mountAction({ effort: 'lookup' }).find(button).exists()).toBe(false)

    useResearchStore().capabilities = capabilities(false)
    expect(mountAction({ effort: 'lookup' }).find(button).exists()).toBe(false)
  })

  it('is absent under an answer the chat did not keep short', () => {
    useResearchStore().capabilities = capabilities(true)

    expect(mountAction({ effort: 'answer' }).find(button).exists()).toBe(false)
  })

  it('waits while a run in this chat is still going', () => {
    const research = useResearchStore()
    research.capabilities = capabilities(true)
    research.progress = { ...emptyProgress('rr_0123456789abcdef', 7, 'Q'), status: 'gathering' }

    expect(mountAction({ effort: 'lookup' }).find(button).attributes('disabled')).toBeDefined()
  })
})
