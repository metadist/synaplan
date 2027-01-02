import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'

import FileVectorPill from '@/components/files/FileVectorPill.vue'

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: 'NEW' }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: { enabled: false } }) }))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => true }))

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  messages: {
    en: {
      files: {
        vectorState: {
          vectorized: 'Searchable by AI',
          vectorizedDetail: 'Searchable by AI · {group} · {count} chunks',
          stale: 'Searchable, older text',
          processing: 'Reading…',
          none: 'Not searchable',
          notApplicable: 'Not applicable',
          failed: "Couldn't be read",
          empty: 'Empty',
        },
        help: {
          vectorized: 'Its contents are in your knowledge base.',
          stale: 'It still knows an older text.',
          notSearchable: 'The assistant cannot use this file yet.',
          processing: 'This file is being prepared for the assistant.',
          failed: 'This file could not be made searchable.',
        },
        failure: {
          mail_encrypted: 'This mail is encrypted.',
          empty_document: 'Nothing is written in this document yet.',
        },
        refusal: { storage: { ask: 'Your storage is full. Ask for more.' } },
      },
    },
  },
})

function mountPill(props: Record<string, unknown> = {}) {
  return mount(FileVectorPill, {
    props,
    global: {
      plugins: [i18n],
      stubs: {
        Icon: { template: '<i />' },
      },
    },
  })
}

function pill(wrapper: ReturnType<typeof mountPill>) {
  return wrapper.find('[data-testid="file-vector-pill"]')
}

describe('FileVectorPill', () => {
  it('shows the searchable label as visible text, not only a tooltip', () => {
    const wrapper = mountPill({ state: 'vectorized', chunkCount: 12, groupKey: 'Contracts' })
    expect(wrapper.text()).toContain('Searchable by AI')
    const el = pill(wrapper)
    expect(el.classes().join(' ')).toContain('status-success-text')
    expect(el.attributes('title')).toBe('Searchable by AI · Contracts · 12 chunks')
  })

  it('falls back to the plain help tooltip when there is no group', () => {
    const el = pill(mountPill({ state: 'vectorized', chunkCount: 0, groupKey: null }))
    expect(el.attributes('title')).toBe('Its contents are in your knowledge base.')
  })

  it('keeps a changed file searchable, and says that its text is an older one', () => {
    const wrapper = mountPill({ state: 'stale', chunkCount: 12, groupKey: 'Contracts' })
    expect(wrapper.text()).toContain('Searchable, older text')
    expect(pill(wrapper).attributes('title')).toBe('It still knows an older text.')
  })

  it('renders the reading state as a word', () => {
    const wrapper = mountPill({ state: 'pending' })
    expect(wrapper.text()).toContain('Reading…')
    expect(pill(wrapper).classes().join(' ')).toContain('status-info')
  })

  it('renders the failed state as a word', () => {
    const wrapper = mountPill({ state: 'failed' })
    expect(wrapper.text()).toContain("Couldn't be read")
    expect(pill(wrapper).classes().join(' ')).toContain('status-error')
  })

  it('says why a failed file could not be read', () => {
    const wrapper = mountPill({ state: 'failed', failure: 'mail_encrypted' })
    expect(pill(wrapper).attributes('title')).toBe('This mail is encrypted.')
  })

  it('calls a new document nothing is written in empty, without an alarm', () => {
    const wrapper = mountPill({ state: 'failed', failure: 'empty_document' })
    expect(wrapper.text()).toBe('Empty')
    expect(pill(wrapper).classes()).toContain('txt-secondary')
    expect(pill(wrapper).classes().join(' ')).not.toContain('status-error')
    expect(pill(wrapper).attributes('title')).toBe('Nothing is written in this document yet.')
  })

  it('names no larger plan for a full storage where none is sold', () => {
    const wrapper = mountPill({ state: 'failed', failure: 'storage_full' })
    expect(pill(wrapper).attributes('title')).toBe('Your storage is full. Ask for more.')
  })

  it('keeps the plain failed tooltip for a reason it does not know', () => {
    const wrapper = mountPill({ state: 'failed', failure: 'something_new' })
    expect(pill(wrapper).attributes('title')).toBe('This file could not be made searchable.')
  })

  it('renders not-searchable for the legacy not-applicable state', () => {
    const wrapper = mountPill({ state: 'not_applicable' })
    expect(wrapper.text()).toContain('Not searchable')
    expect(pill(wrapper).classes()).toContain('txt-secondary')
  })

  it('renders not-searchable when the file is not in the knowledge base', () => {
    const wrapper = mountPill()
    expect(wrapper.text()).toContain('Not searchable')
    expect(pill(wrapper).attributes('title')).toBe('The assistant cannot use this file yet.')
  })

  it('can shrink instead of wrapping the row', () => {
    const classes = pill(mountPill({ state: 'vectorized' })).classes()
    expect(classes).toContain('min-w-0')
    expect(classes).toContain('max-w-full')
    expect(classes).toContain('overflow-hidden')
  })
})
