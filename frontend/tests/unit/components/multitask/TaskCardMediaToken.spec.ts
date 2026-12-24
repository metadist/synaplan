import { describe, expect, it, vi } from 'vitest'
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

  it('copies the words of a step without its token', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    const wrapper = mountCard({
      capability: 'summarize',
      kind: 'text',
      text: '__IMAGE_GENERATED__\nA cat on a sofa\n',
    })

    await wrapper.get('[data-testid="task-card-copy"]').trigger('click')

    expect(writeText).toHaveBeenCalledWith('A cat on a sofa')
  })

  it('offers no copy for a step whose text is only a token', () => {
    const wrapper = mountCard({
      capability: 'summarize',
      kind: 'text',
      text: '__IMAGE_GENERATED__',
    })

    expect(wrapper.find('[data-testid="task-card-copy"]').exists()).toBe(false)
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

  it('keeps the token of an earlier media step out of the input of the step after it', async () => {
    const wrapper = mountCard({
      capability: 'summarize',
      kind: 'text',
      text: 'A cat.',
      stepInput: '__IMAGE_GENERATED__\nDescribe the picture',
      stepOutput: 'A cat.',
    })

    await wrapper.get('[data-testid="task-card-details-toggle"]').trigger('click')

    const details = wrapper.get('[data-testid="task-card-details"]').text()
    expect(details).toContain('Describe the picture')
    for (const token of TOKENS) {
      expect(details).not.toContain(token)
    }
  })

  it('says that a step has no details when its input is only a token', async () => {
    const wrapper = mountCard({
      capability: 'summarize',
      kind: 'text',
      state: 'skipped',
      stepInput: '__IMAGE_GENERATED__',
    })

    await wrapper.get('[data-testid="task-card-details-toggle"]').trigger('click')

    const details = wrapper.get('[data-testid="task-card-details"]')
    expect(details.findAll('pre')).toHaveLength(0)
    expect(details.text()).not.toContain('__IMAGE_GENERATED__')
  })

  it('leaves the text of any other step as it is', () => {
    const wrapper = mountCard({ capability: 'outbound_webhook', kind: 'document', text: 'Sent.' })

    expect(wrapper.get('.task-card__body').text()).toBe('Sent.')
  })

  it('keeps the indentation of a code block in the details of a step', async () => {
    const code = '    print("a")\n    print("b")'
    const wrapper = mountCard({
      capability: 'chat',
      kind: 'text',
      text: 'Done.',
      stepInput: code,
      stepOutput: code,
    })

    await wrapper.get('[data-testid="task-card-details-toggle"]').trigger('click')

    const blocks = wrapper.get('[data-testid="task-card-details"]').findAll('pre')
    expect(blocks.map((block) => block.element.textContent)).toEqual([code, code])
  })
})

describe('withoutMediaTokens', () => {
  it('is empty for text that is only tokens or only white space', () => {
    expect(withoutMediaTokens(TOKENS.join(' '))).toBe('')
    expect(withoutMediaTokens(' __IMAGE_GENERATED__\n')).toBe('')
    expect(withoutMediaTokens('  \n ')).toBe('')
    expect(withoutMediaTokens('')).toBe('')
  })

  it('returns text without a token as it is, white space included', () => {
    expect(withoutMediaTokens('  plain text ')).toBe('  plain text ')
    expect(withoutMediaTokens('    print("a")\n    print("b")\n')).toBe(
      '    print("a")\n    print("b")\n'
    )
  })

  it('drops the line of a token and keeps the indentation of the text after it', () => {
    expect(withoutMediaTokens('__IMAGE_GENERATED__\nA cat on a sofa')).toBe('A cat on a sofa')
    expect(withoutMediaTokens('__IMAGE_GENERATED__\n\n    print("a")\n')).toBe('    print("a")')
    expect(withoutMediaTokens('See __VIDEO_GENERATED__ above')).toBe('See  above')
  })

  it('takes a long run of white space off the end in one pass', () => {
    const text = `__IMAGE_GENERATED__\nA cat${' '.repeat(50_000)}on a sofa${' '.repeat(50_000)}`

    expect(withoutMediaTokens(text)).toBe(`A cat${' '.repeat(50_000)}on a sofa`)
  })
})
