import { describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import AskUserCard from '@/components/chat/AskUserCard.vue'
import chat from '@/i18n/locales/en/chat.json'

function mountCard(over: Record<string, unknown> = {}, attached = false) {
  return mount(AskUserCard, {
    attachTo: attached ? document.body : undefined,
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

const OWN = '[data-testid="input-ask-user-option-own"]'
const TEXT = '[data-testid="input-ask-user"]'

describe('AskUserCard', () => {
  it('shows the options as lettered rows, marks the recommended one and ends with an own answer', () => {
    const wrapper = mountCard()

    const labels = wrapper.findAll('label')
    expect(labels).toHaveLength(3)
    expect(labels[0].text()).toContain('A')
    expect(labels[1].text()).toContain('500 to 1,000')
    expect(labels[1].text()).toContain('Recommended')
    expect(labels[0].text()).not.toContain('Recommended')
    expect(labels[2].text()).toContain('C')
    expect(labels[2].text()).toContain('Something else')
    expect(wrapper.find('[role="radiogroup"]').attributes('aria-labelledby')).toBe(
      'q-budget-question'
    )
  })

  it('offers no own answer where the question does not allow one', () => {
    const wrapper = mountCard({ allowText: false })

    expect(wrapper.findAll('label')).toHaveLength(2)
    expect(wrapper.find(OWN).exists()).toBe(false)
  })

  it('sends the ticked option', async () => {
    const wrapper = mountCard()

    await wrapper.find('[data-testid="input-ask-user-option-1"]').setValue(true)
    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('answer')).toEqual([[{ option: 1, text: null }]])
  })

  it('opens the field only for an own answer, and Enter sends what was typed', async () => {
    const wrapper = mountCard()
    expect(wrapper.find(TEXT).exists()).toBe(false)

    await wrapper.find('[data-testid="input-ask-user-option-0"]').setValue(true)
    expect(wrapper.find(TEXT).exists()).toBe(false)

    await wrapper.find(OWN).setValue(true)
    await wrapper.find(TEXT).setValue('  about 700  ')
    await wrapper.find(TEXT).trigger('keydown.enter')

    expect(wrapper.emitted('answer')).toEqual([[{ option: null, text: 'about 700' }]])
  })

  it('sends the option picked after an own answer was started', async () => {
    const wrapper = mountCard()

    await wrapper.find(OWN).setValue(true)
    await wrapper.find(TEXT).setValue('about 700')
    await wrapper.find('[data-testid="input-ask-user-option-0"]').setValue(true)
    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('answer')).toEqual([[{ option: 0, text: null }]])
  })

  it('asks for an answer instead of sending nothing', async () => {
    const wrapper = mountCard()

    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('answer')).toBeUndefined()
    expect(wrapper.find('[role="alert"]').text()).toBe('Choose an option or type an answer.')

    await wrapper.find(OWN).setValue(true)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('answer')).toBeUndefined()
    expect(wrapper.find('[role="alert"]').exists()).toBe(true)
  })

  it('offers Skip only where it is asked for', async () => {
    expect(mountCard().find('[data-testid="btn-ask-user-skip"]').exists()).toBe(false)

    const wrapper = mountCard({ skippable: true })
    const skip = wrapper.find('[data-testid="btn-ask-user-skip"]')
    expect(skip.text()).toBe('Skip')
    await skip.trigger('click')

    expect(wrapper.emitted('skip')).toHaveLength(1)
  })

  it('shows a question without options as the field alone, and starts it empty', async () => {
    const wrapper = mountCard()
    await wrapper.find(OWN).setValue(true)
    await wrapper.find(TEXT).setValue('about 700')

    await wrapper.setProps({ name: 'q-width', question: 'How wide?', options: [] })

    expect((wrapper.find(TEXT).element as HTMLTextAreaElement).value).toBe('')
    expect(wrapper.find('[role="radiogroup"]').exists()).toBe(false)
  })

  it('puts the keyboard on the first answer of the next question', async () => {
    const wrapper = mountCard({}, true)
    expect(document.activeElement).toBe(document.body)

    await wrapper.setProps({ name: 'q-size', question: 'Which size?', options: ['55', '65'] })
    await nextTick()

    expect(document.activeElement).toBe(
      wrapper.find('[data-testid="input-ask-user-option-0"]').element
    )
    wrapper.unmount()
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
