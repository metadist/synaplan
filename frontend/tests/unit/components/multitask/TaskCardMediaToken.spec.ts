import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import TaskCard from '@/components/multitask/TaskCard.vue'
import TaskCardMedia from '@/components/multitask/TaskCardMedia.vue'
import type { TaskCard as TaskCardModel } from '@/stores/taskCard'
import {
  MEDIA_GENERATED_TOKENS,
  MEDIA_GENERATING_TOKENS,
  withoutMediaTokens,
} from '@/utils/placeholderReply'

const TOKENS = [...MEDIA_GENERATED_TOKENS, ...MEDIA_GENERATING_TOKENS]

function mountCard(card: Partial<TaskCardModel>) {
  setActivePinia(createPinia())
  return mount(TaskCard, {
    props: {
      card: {
        nodeId: 'n1',
        capability: 'image_generation',
        kind: 'image',
        state: 'done',
        ...card,
      } as TaskCardModel,
    },
    global: { stubs: { MessageText: true, TaskCardMedia: true } },
  })
}

describe('TaskCard media token', () => {
  it.each(TOKENS)('never prints %s on a media card and keeps the file', (token) => {
    const kind = token.includes('IMAGE') ? 'image' : token.includes('VIDEO') ? 'video' : 'audio'
    const wrapper = mountCard({ kind, text: token, url: '/api/v1/files/uploads/01/out.bin' })

    expect(wrapper.text()).not.toContain(token)
    expect(wrapper.find('.task-card__body').exists()).toBe(false)
    const media = wrapper.findComponent(TaskCardMedia)
    expect(media.exists()).toBe(true)
    expect(media.props('url')).toBe('/api/v1/files/uploads/01/out.bin')
  })

  it('keeps the words a media step wrote next to its token', () => {
    const wrapper = mountCard({ text: '__IMAGE_GENERATED__\nA cat on a sofa', url: '/pic.png' })

    expect(wrapper.get('.task-card__body').text()).toBe('A cat on a sofa')
  })

  it('keeps the token out of the details of the step', async () => {
    const wrapper = mountCard({
      text: '__IMAGE_GENERATED__',
      url: '/pic.png',
      stepInput: 'A cat on a sofa',
      stepOutput: '__IMAGE_GENERATED__',
    })

    await wrapper.get('[data-testid="task-card-details-toggle"]').trigger('click')

    const details = wrapper.get('[data-testid="task-card-details"]').text()
    expect(details).toContain('A cat on a sofa')
    for (const token of TOKENS) {
      expect(details).not.toContain(token)
    }
  })

  it('leaves the text of any other step as it is', () => {
    const wrapper = mountCard({ capability: 'outbound_webhook', kind: 'document', text: 'Sent.' })

    expect(wrapper.get('.task-card__body').text()).toBe('Sent.')
  })
})

describe('withoutMediaTokens', () => {
  it('removes every token and the space around what is left', () => {
    expect(withoutMediaTokens(TOKENS.join(' '))).toBe('')
    expect(withoutMediaTokens('  plain text ')).toBe('plain text')
    expect(withoutMediaTokens('')).toBe('')
  })
})
