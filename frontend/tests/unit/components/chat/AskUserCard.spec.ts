import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import AskUserCard from '@/components/chat/AskUserCard.vue'
import chat from '@/i18n/locales/en/chat.json'

function mountCard(over: Record<string, unknown> = {}) {
  return mount(AskUserCard, {
    props: {
      name: 'q-budget',
      question: 'What is your budget?',
      options: ['up to 500', '500 to 1,000'],
      recommended: 1,
      allowText: true,
      ...over,
    },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
    },
  })
}

describe('AskUserCard', () => {
  it('shows the options as lettered radio buttons and marks the recommended one', () => {
    const wrapper = mountCard()

    const labels = wrapper.findAll('label')
    expect(labels).toHaveLength(2)
    expect(labels[0].text()).toContain('A')
    expect(labels[1].text()).toContain('500 to 1,000')
    expect(labels[1].text()).toContain('Recommended')
    expect(labels[0].text()).not.toContain('Recommended')
    expect(wrapper.find('[role="radiogroup"]').attributes('aria-labelledby')).toBe(
      'q-budget-question'
    )
  })

  it('sends the ticked option', async () => {
    const wrapper = mountCard()

    await wrapper.find('[data-testid="input-ask-user-option-1"]').setValue(true)
    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('answer')).toEqual([[{ option: 1, text: null }]])
  })

  it('lets a typed answer win over a ticked option, and Enter sends it', async () => {
    const wrapper = mountCard()

    await wrapper.find('[data-testid="input-ask-user-option-0"]').setValue(true)
    await wrapper.find('[data-testid="input-ask-user"]').setValue('  about 700  ')
    await wrapper.find('[data-testid="input-ask-user"]').trigger('keydown.enter')

    expect(wrapper.emitted('answer')).toEqual([[{ option: null, text: 'about 700' }]])
  })

  it('asks for an answer instead of sending nothing', async () => {
    const wrapper = mountCard()

    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('answer')).toBeUndefined()
    expect(wrapper.find('[role="alert"]').text()).toBe('Choose an option or type an answer.')
  })

  it('leaves the choice to the AI on skip', async () => {
    const wrapper = mountCard({ skipLabel: 'You decide' })

    const skip = wrapper.find('[data-testid="btn-ask-user-skip"]')
    expect(skip.text()).toBe('You decide')
    await skip.trigger('click')

    expect(wrapper.emitted('skip')).toHaveLength(1)
  })

  it('starts the next question empty', async () => {
    const wrapper = mountCard()
    await wrapper.find('[data-testid="input-ask-user"]').setValue('about 700')

    await wrapper.setProps({ name: 'q-width', question: 'How wide?', options: [] })

    expect(
      (wrapper.find('[data-testid="input-ask-user"]').element as HTMLTextAreaElement).value
    ).toBe('')
    expect(wrapper.find('[role="radiogroup"]').exists()).toBe(false)
  })

  it('shows a reader the question without a way to answer', () => {
    const wrapper = mountCard({ readonly: true })

    expect(wrapper.text()).toContain('Only the owner can answer this.')
    expect(wrapper.find('[data-testid="btn-ask-user-submit"]').exists()).toBe(false)
    expect(
      wrapper.find('[data-testid="input-ask-user-option-0"]').attributes('disabled')
    ).toBeDefined()
  })
})
