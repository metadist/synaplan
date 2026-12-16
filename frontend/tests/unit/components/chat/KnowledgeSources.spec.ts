import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createPinia } from 'pinia'
import KnowledgeSources from '@/components/chat/KnowledgeSources.vue'
import chat from '@/i18n/locales/en/chat.json'
import type { RagSourceRef } from '@/stores/history'

const source = (n: number, fileName: string): RagSourceRef => ({
  n,
  chunkId: `chunk-${n}`,
  fileId: n,
  fileName,
  groupKey: 'docs',
  startLine: 1,
  endLine: 2,
})

const sources = [
  source(1, 'report.pdf'),
  source(2, 'report.pdf'),
  source(3, 'contract.pdf'),
  source(4, 'mail.eml'),
]

const mountSources = (answer: string, list: RagSourceRef[] = sources) =>
  mount(KnowledgeSources, {
    props: { sources: list, answer },
    global: {
      plugins: [createPinia(), createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
      stubs: { MessageText: true, RouterLink: true },
    },
  })

const shownNumbers = (wrapper: ReturnType<typeof mountSources>) =>
  wrapper.findAll('li').map((item) => item.find('span').text())

describe('KnowledgeSources', () => {
  it('shows the cited sources and folds the rest behind one button', async () => {
    const wrapper = mountSources('The clause sits in the contract [3] and the mail [4].')

    expect(shownNumbers(wrapper)).toEqual(['[3]', '[4]'])
    const more = wrapper.get('[data-testid="knowledge-sources-more"]')
    expect(more.text()).toBe('2 more sources')
    expect(more.attributes('aria-expanded')).toBe('false')

    await more.trigger('click')

    expect(shownNumbers(wrapper)).toEqual(['[3]', '[4]', '[1]', '[2]'])
    expect(more.text()).toBe('Hide the other sources')
    expect(more.attributes('aria-expanded')).toBe('true')
  })

  it('reads adjacent and comma-separated citations', () => {
    const wrapper = mountSources('See [1][3] and [2, 4].')

    expect(shownNumbers(wrapper)).toEqual(['[1]', '[2]', '[3]', '[4]'])
    expect(wrapper.find('[data-testid="knowledge-sources-more"]').exists()).toBe(false)
  })

  it('says one more source in the singular', () => {
    const wrapper = mountSources('Only [1], [2] and [3] matter.')

    expect(wrapper.get('[data-testid="knowledge-sources-more"]').text()).toBe('1 more source')
  })

  it('closes a passage that folding the list hides', async () => {
    const wrapper = mount(KnowledgeSources, {
      props: { sources, answer: 'Only [3].', loadPassage: async () => 'The folded passage' },
      global: {
        plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
        stubs: {
          MessageText: { props: ['content'], template: '<p>{{ content }}</p>' },
          RouterLink: true,
        },
      },
    })
    const more = wrapper.get('[data-testid="knowledge-sources-more"]')

    await more.trigger('click')
    await wrapper.findAll('[data-testid="knowledge-source-open"]')[1].trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="knowledge-source-passage"]').text()).toBe(
      'The folded passage'
    )

    await more.trigger('click')
    await more.trigger('click')

    expect(wrapper.find('[data-testid="knowledge-source-passage"]').exists()).toBe(false)
  })

  it('keeps every source in view when the answer cites none of them', () => {
    const wrapper = mountSources('No markers here, and [9] is not a source.')

    expect(shownNumbers(wrapper)).toEqual(['[1]', '[2]', '[3]', '[4]'])
    expect(wrapper.find('[data-testid="knowledge-sources-more"]').exists()).toBe(false)
  })
})
