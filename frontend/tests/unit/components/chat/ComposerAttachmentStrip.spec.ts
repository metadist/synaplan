import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, ref } from 'vue'
import ComposerAttachmentStrip from '@/components/chat/ComposerAttachmentStrip.vue'
import type { UploadedFile } from '@/components/chat/composerAttachment'
import { i18n } from '@/i18n'

const image = (name: string, processing = false): UploadedFile => ({
  file_id: 1,
  filename: name,
  file_type: 'png',
  processing,
})

/** The strip above a text field, as the composer has it: it goes with its last card. */
const composer = (files: UploadedFile[], pasted: string[], quoted: boolean) =>
  defineComponent({
    components: { ComposerAttachmentStrip },
    setup() {
      const list = ref(files)
      const blocks = ref(pasted.map((id) => ({ id, content: id })))
      const quote = ref(quoted ? { text: 'quoted' } : null)
      const field = ref<HTMLTextAreaElement | null>(null)
      return { list, blocks, quote, field }
    },
    template: `
      <ComposerAttachmentStrip
        v-if="list.length || blocks.length || quote"
        :files="list"
        :quote="quote"
        :pasted-blocks="blocks"
        @remove-file="(index) => list.splice(index, 1)"
        @remove-pasted="(id) => (blocks = blocks.filter((block) => block.id !== id))"
        @clear-quote="quote = null"
        @focus-field="field?.focus()"
      />
      <textarea ref="field" />`,
  })

describe('ComposerAttachmentStrip focus after removing a card', () => {
  let wrapper: VueWrapper

  const show = (
    files: UploadedFile[],
    { pasted = [], quoted = false }: { pasted?: string[]; quoted?: boolean } = {}
  ) => {
    wrapper = mount(composer(files, pasted, quoted), {
      attachTo: document.body,
      global: { plugins: [i18n] },
    })
  }

  const button = (testId: string, at = 0) =>
    wrapper.findAll<HTMLElement>(`[data-testid="${testId}"]`)[at].element
  const fileButton = (at: number) => button('btn-remove-chat-file', at)

  /** The name on the card whose remove button has the focus. */
  const focusedCard = () =>
    document.activeElement?.matches('[data-testid="btn-remove-chat-file"]')
      ? document.activeElement.closest('[data-testid="card-composer-media"]')?.querySelector('p')
          ?.textContent
      : null

  const names = () => wrapper.findAll('[data-testid="card-composer-media"] p').map((p) => p.text())

  /** Enter as a browser does it: the button is clicked unless a listener stops the key. */
  const pressEnter = async (on: HTMLElement, repeat = false) => {
    on.focus()
    const key = new KeyboardEvent('keydown', {
      key: 'Enter',
      repeat,
      bubbles: true,
      cancelable: true,
    })
    if (on.dispatchEvent(key)) on.click()
    await flushPromises()
  }

  afterEach(() => wrapper.unmount())

  it.each([
    ['the card after it', 0, 'b.png'],
    ['the card after it, in the middle', 1, 'c.png'],
    ['the card before it when it was the last', 2, 'b.png'],
  ])('goes to %s', async (_where, at, next) => {
    show([image('a.png'), image('b.png'), image('c.png')])
    await pressEnter(fileButton(at))

    expect(focusedCard()).toBe(next)
  })

  it('passes over a card that is still uploading', async () => {
    show([image('a.png'), image('b.png', true), image('c.png')])
    await pressEnter(fileButton(0))

    expect(focusedCard()).toBe('c.png')
  })

  it.each([
    ['a pasted text', 'btn-pasted-text-remove', { pasted: ['pasted'] }],
    ['a quote', 'btn-quote-remove', { quoted: true }],
  ])('goes from %s to the file after it', async (_what, testId, more) => {
    show([image('a.png')], more)
    await pressEnter(button(testId))

    expect(wrapper.find(`[data-testid="${testId}"]`).exists()).toBe(false)
    expect(focusedCard()).toBe('a.png')
  })

  it.each([
    ['no card is left', [image('a.png')]],
    ['the only card left is still uploading', [image('a.png'), image('b.png', true)]],
  ])('goes to the text field when %s', async (_when, files) => {
    show(files)
    await pressEnter(fileButton(0))

    expect(document.activeElement).toBe(wrapper.get('textarea').element)
  })

  it('removes one card, however long Enter is held', async () => {
    show([image('a.png'), image('b.png'), image('c.png')])
    await pressEnter(fileButton(0))
    await pressEnter(fileButton(0), true)

    expect(names()).toEqual(['b.png', 'c.png'])
  })

  it('does not go to the text field after a click, which would open a phone keyboard', async () => {
    show([image('a.png')])
    const clicked = fileButton(0)
    // A click focuses the button too, but not visibly. happy-dom does not tell the two apart.
    const matches = clicked.matches.bind(clicked)
    vi.spyOn(clicked, 'matches').mockImplementation(
      (selector) => selector !== ':focus-visible' && matches(selector)
    )
    clicked.focus()
    clicked.click()
    await flushPromises()

    expect(names()).toEqual([])
    expect(document.activeElement).toBe(document.body)
  })
})
