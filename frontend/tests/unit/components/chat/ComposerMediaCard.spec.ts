import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import ComposerMediaCard from '@/components/chat/ComposerMediaCard.vue'
import { i18n } from '@/i18n'

vi.mock('@/services/api/mediaAuth', () => ({
  useMediaSrc: () => ({ mediaSrc: (src: string) => src }),
}))

const byTestId = (id: string) => document.querySelector<HTMLElement>(`[data-testid="${id}"]`)

const pressEscape = () =>
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', cancelable: true }))

/** Whether the browser moves the focus itself; false when the dialog sends it back to its start. */
const tabMovesOn = () =>
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', cancelable: true }))

describe('ComposerMediaCard large view', () => {
  let wrapper: VueWrapper

  const openCard = async (kind: 'image' | 'video') => {
    wrapper = mount(ComposerMediaCard, {
      attachTo: document.body,
      global: { plugins: [i18n] },
      props: { name: 'file', kind, src: 'blob:file' },
    })
    byTestId('btn-composer-media')?.focus()
    byTestId('btn-composer-media')?.click()
    await flushPromises()
  }

  beforeEach(() => openCard('image'))

  afterEach(() => {
    wrapper.unmount()
  })

  it('moves the focus to the close button when it opens', () => {
    expect(document.activeElement).toBe(byTestId('btn-composer-media-close'))
  })

  it.each([
    ['Escape', pressEscape],
    ['the close button', () => byTestId('btn-composer-media-close')?.click()],
    ['a click beside the picture', () => byTestId('modal-composer-media')?.click()],
  ])('gives the focus back to the picture after %s', async (_way, close) => {
    close()
    await flushPromises()

    expect(byTestId('modal-composer-media')).toBeNull()
    expect(document.activeElement).toBe(byTestId('btn-composer-media'))
  })

  it('does not scroll the chat when it gives the focus back', async () => {
    const focus = vi.spyOn(byTestId('btn-composer-media')!, 'focus')
    pressEscape()
    await flushPromises()

    expect(focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true })
  })

  it('keeps Tab on the close button of a picture, the only control there', () => {
    expect(tabMovesOn()).toBe(false)
    expect(document.activeElement).toBe(byTestId('btn-composer-media-close'))
  })

  it('sends Tab from the close button to the player of a video, and lets it pass its controls', async () => {
    wrapper.unmount()
    await openCard('video')
    const player = byTestId('media-composer-video-large')!
    player.tabIndex = 0

    expect(tabMovesOn()).toBe(false)
    expect(document.activeElement).toBe(player)
    expect(tabMovesOn()).toBe(true)
  })
})
