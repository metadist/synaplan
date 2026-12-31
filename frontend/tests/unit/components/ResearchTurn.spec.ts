import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import ResearchTurn from '@/components/research/ResearchTurn.vue'
import { emptyProgress, type ResearchProgress } from '@/services/chat/stream/handlers/research'
import { useResearchStore } from '@/stores/research'

vi.mock('@/services/api/researchApi', () => ({
  fetchResearchEvents: vi.fn(async () => ''),
}))

const messages = {
  en: {
    research: {
      turn: {
        working: 'Researching…',
        stepOf: 'Step {n} of {total}',
        stepsSoFar: '{steps} steps so far · {sources} sources read',
        summary: {
          complete: 'Researched: {steps} steps · {sources} sources read',
          stopped: 'Research stopped after {steps} steps',
          failed: 'Research could not finish',
        },
      },
      answeredWithout: 'Answered without the extra look.',
      queued: 'Research is queued.',
      answerNow: 'Answer now',
      answerNowConsequence: {
        writing: 'The report is almost done.',
        reading: 'Answer now writes the report from what was already read.',
        early: 'Answer now answers the question without the extra look.',
      },
    },
  },
}

function mountTurn(status: string, extra: Partial<ResearchProgress> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const research = useResearchStore()
  const progress: ResearchProgress = {
    ...emptyProgress('run-1', 1, 'What does one unit cost?'),
    status,
    steps: [{ kind: 'search', text: 'unit price', status: null, ref: null }],
    ...extra,
  }
  research.progress = progress

  return mount(ResearchTurn, {
    props: { runId: 'run-1' },
    global: {
      plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages })],
      // The phases and the draft have their own specs; here only whether they show.
      stubs: { ResearchPhases: true, ResearchDraft: true },
    },
  })
}

const PLANNED_AND_SEARCHING: Partial<ResearchProgress> = {
  steps: [
    { kind: 'plan', text: 'Unit price', status: null, ref: null },
    { kind: 'search', text: 'unit price', status: null, ref: null },
  ],
}

/** The first icon of the summary button: the brand check, or the warning triangle. */
function summaryIconClasses(status: string): string {
  const button = mountTurn(status).find('[data-testid="btn-research-steps"]')

  return button.find('svg').attributes('class') ?? ''
}

describe('ResearchTurn', () => {
  it('marks a stopped run with a warning, not a success check', () => {
    const wrapper = mountTurn('stopped')

    expect(summaryIconClasses('stopped')).toContain('text-red-600')
    expect(wrapper.find('[data-testid="text-research-summary"]').text()).toBe(
      'Research stopped after 1 steps'
    )
  })

  it('marks a failed run with a warning, not a success check', () => {
    const wrapper = mountTurn('failed')

    expect(summaryIconClasses('failed')).toContain('text-red-600')
    expect(wrapper.find('[data-testid="text-research-summary"]').text()).toBe(
      'Research could not finish'
    )
  })

  it('keeps the check on a completed run', () => {
    const wrapper = mountTurn('complete')

    expect(summaryIconClasses('complete')).toContain('txt-brand')
    expect(summaryIconClasses('complete')).not.toContain('text-red-600')
    expect(wrapper.find('[data-testid="text-research-summary"]').text()).toBe(
      'Researched: 1 steps · 0 sources read'
    )
  })

  it('counts what the run did, not every finding a page gave', () => {
    const wrapper = mountTurn('complete', {
      steps: [
        { kind: 'search', text: 'unit price', status: null, ref: null },
        { kind: 'source', text: 'Maker', status: 'read', ref: 's1', count: 2 },
        { kind: 'finding', text: '12.40 EUR', status: 'high', ref: 'p1', source: 's1' },
        { kind: 'finding', text: 'Two years', status: 'high', ref: 'p1', source: 's1' },
      ],
    })

    expect(wrapper.find('[data-testid="text-research-summary"]').text()).toContain('2 steps')
  })

  it('while it reads, says which step of how many it is on and that Answer now writes from what was read', () => {
    const wrapper = mountTurn('gathering', {
      ...PLANNED_AND_SEARCHING,
      sourceStatus: { s1: 'read' },
    })

    expect(wrapper.find('[data-testid="research-turn-working"]').text()).toContain('Researching…')
    expect(wrapper.find('[data-testid="text-research-step-of"]').text()).toBe('Step 2 of 4')
    expect(wrapper.find('[data-testid="btn-research-answer-now"]').text()).toBe('Answer now')
    expect(wrapper.find('[data-testid="text-research-answer-now-consequence"]').text()).toBe(
      'Answer now writes the report from what was already read.'
    )
    expect(wrapper.find('[data-testid="btn-research-steps"]').exists()).toBe(false)
  })

  it('before the first page is read, says Answer now answers without the extra look', () => {
    const wrapper = mountTurn('gathering', PLANNED_AND_SEARCHING)

    expect(wrapper.find('[data-testid="text-research-answer-now-consequence"]').text()).toBe(
      'Answer now answers the question without the extra look.'
    )
  })

  it('while the report is written, shows the draft and says the report is almost done', () => {
    const wrapper = mountTurn('writing', { draft: 'One unit costs' })

    expect(wrapper.findComponent({ name: 'ResearchDraft' }).exists()).toBe(true)
    expect(wrapper.find('[data-testid="text-research-answer-now-consequence"]').text()).toBe(
      'The report is almost done.'
    )
  })

  it('once done, drops Answer now and the draft and folds the run to one line', () => {
    const wrapper = mountTurn('complete', { draft: 'One unit costs' })

    expect(wrapper.find('[data-testid="btn-research-answer-now"]').exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'ResearchDraft' }).exists()).toBe(false)
    expect(wrapper.find('[data-testid="research-turn-working"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-research-steps"]').exists()).toBe(true)
  })
})
