import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import ComputeRunCard from '@/components/multitask/ComputeRunCard.vue'
import type { TaskCard } from '@/stores/history'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')
const de = loadAllMessages('de')

const runtimeFeatures = { computeWorkspacesEnabled: false }

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ features: runtimeFeatures }),
}))

function mountCard(card: Partial<TaskCard>, locale: 'en' | 'de' = 'en') {
  const i18n = createI18n({
    legacy: false,
    locale,
    messages: { en: asI18nSchema(en), de: asI18nSchema(de) },
  })
  return mount(ComputeRunCard, {
    props: {
      card: {
        nodeId: 'n1',
        capability: 'code_run',
        kind: 'compute',
        state: 'failed',
        ...card,
      },
    },
    global: {
      plugins: [i18n],
      stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] } },
    },
  })
}

describe('ComputeRunCard', () => {
  beforeEach(() => {
    runtimeFeatures.computeWorkspacesEnabled = false
  })

  it("shows the quota sentence in the reader's language, not a raw error code", () => {
    const wrapper = mountCard(
      {
        state: 'failed',
        error: 'You have reached your file-work limit. Nothing new was saved.',
      },
      'de'
    )

    const text = wrapper.get('[data-testid="compute-run-error"]').text()
    expect(text).toContain('Sie haben Ihr Dateiarbeits-Kontingent aufgebraucht')
    expect(text).not.toContain('später')
    expect(wrapper.text()).not.toContain('sandbox')
    expect(wrapper.text()).not.toContain('stdout')
  })

  it('says the old weekly sentence of a saved chat as the run limit, without a week', () => {
    const wrapper = mountCard(
      {
        state: 'failed',
        error: "You have used this week's file-work limit. Nothing new was saved.",
      },
      'de'
    )

    const text = wrapper.get('[data-testid="compute-run-error"]').text()
    expect(text).toContain('Sie haben Ihr Dateiarbeits-Kontingent aufgebraucht')
    expect(text).not.toContain('Woche')
  })

  it("says today's file-work time is used up and to try again tomorrow, not the week", () => {
    const wrapper = mountCard(
      {
        state: 'failed',
        error: "You have used today's file-work time. Try again tomorrow. Nothing new was saved.",
      },
      'de'
    )

    const text = wrapper.get('[data-testid="compute-run-error"]').text()
    expect(text).toContain('Sie haben die Dateiarbeits-Zeit für heute aufgebraucht')
    expect(text).toContain('morgen')
    expect(text).not.toContain('Woche')
  })

  it("says too many runs are going, in the reader's language, not that the week is used up", () => {
    const wrapper = mountCard(
      {
        state: 'failed',
        error:
          'Too many file-work runs are going at once. Wait for one to finish, then try again. Nothing new was saved.',
      },
      'de'
    )

    const text = wrapper.get('[data-testid="compute-run-error"]').text()
    expect(text).toContain('Gerade laufen zu viele Dateiarbeiten gleichzeitig')
    expect(text).not.toContain('Woche')
  })

  it('hides rerun on a read-only card', () => {
    const i18n = createI18n({
      legacy: false,
      locale: 'en',
      messages: { en: asI18nSchema(en) },
    })
    const wrapper = mount(ComputeRunCard, {
      props: {
        card: {
          nodeId: 'n1',
          capability: 'code_run',
          kind: 'compute',
          state: 'failed',
          error: 'File work could not finish. Nothing new was saved.',
        },
        isReadonly: true,
      },
      global: {
        plugins: [i18n],
        stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] } },
      },
    })

    expect(wrapper.find('[data-testid="compute-run-rerun"]').exists()).toBe(false)
  })

  it('labels the notes field and disables submit until notes are entered', async () => {
    const wrapper = mountCard({
      state: 'failed',
      error: 'File work could not finish. Nothing new was saved.',
    })

    await wrapper.get('[data-testid="compute-run-rerun"]').trigger('click')

    const notes = wrapper.get('[data-testid="compute-run-notes"]')
    expect(notes.attributes('id')).toBe('compute-run-notes-n1')
    expect(wrapper.get('label[for="compute-run-notes-n1"]').text()).toContain(
      'Notes for the next attempt'
    )
    expect(
      wrapper.get('[data-testid="compute-run-rerun-submit"]').attributes('disabled')
    ).toBeDefined()

    await notes.setValue('try with the spreadsheet')
    expect(
      wrapper.get('[data-testid="compute-run-rerun-submit"]').attributes('disabled')
    ).toBeUndefined()
  })

  it('hides Open workspace when the folder flag is off', () => {
    runtimeFeatures.computeWorkspacesEnabled = false
    const wrapper = mountCard({ state: 'done', url: '/files/1' })
    expect(wrapper.find('[data-testid="compute-run-workspace"]').exists()).toBe(false)
  })

  it('shows Open workspace only when this run used the folder', () => {
    runtimeFeatures.computeWorkspacesEnabled = true
    expect(
      mountCard({ state: 'done' }).find('[data-testid="compute-run-workspace"]').exists()
    ).toBe(false)
    const used = mountCard({ state: 'done', usedWorkspace: true })
    expect(used.get('[data-testid="compute-run-workspace"]').text()).toContain('Open workspace')
    expect(
      mountCard({ state: 'failed', usedWorkspace: true })
        .get('[data-testid="compute-run-workspace"]')
        .text()
    ).toContain('Open workspace')
  })
})
