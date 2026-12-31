import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h, nextTick, ref } from 'vue'
import { roomBetween, useRoomAbove } from '@/composables/useRoomAbove'

let resized: () => void = () => {}
let observed: Element[] = []
let wrapper: VueWrapper | null = null

beforeEach(() => {
  observed = []
  vi.stubGlobal(
    'ResizeObserver',
    class {
      constructor(callback: () => void) {
        resized = callback
      }
      observe(element: Element) {
        observed.push(element)
      }
      disconnect() {
        observed = []
      }
    }
  )
})

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  vi.unstubAllGlobals()
})

/** A card with the list in it, and something outside of the card. */
function mountCard(close: () => void) {
  const Card = defineComponent({
    props: { open: { type: Boolean, required: true } },
    setup(props, { expose }) {
      const list = ref<HTMLElement | null>(null)
      const room = useRoomAbove(list, () => props.open, close)
      expose({ room })
      return () =>
        h('main', [
          h('p', { id: 'outside' }),
          h('div', { id: 'card' }, [
            h('textarea'),
            h('button', { id: 'plus' }),
            props.open ? h('div', { id: 'list', ref: list }) : null,
          ]),
        ])
    },
  })
  wrapper = mount(Card, { props: { open: false }, attachTo: document.body })
  return wrapper
}

function cardTop(top: number): void {
  const card = document.getElementById('card') as HTMLElement
  card.getBoundingClientRect = () => ({ top }) as DOMRect
}

const roomOf = (card: VueWrapper) => (card.vm as unknown as { room: number | null }).room

describe('roomBetween', () => {
  it('leaves the row of the top buttons free where the list has enough room', () => {
    expect(roomBetween(47, 700)).toBe(700 - 47 - 16 - 56)
  })

  it('stays below that row while two entries fit', () => {
    expect(roomBetween(0, 56 + 16 + 110)).toBe(110)
    expect(roomBetween(0, 56 + 16 + 109)).toBe(165)
  })

  it('takes that row as well on a low screen', () => {
    expect(roomBetween(0, 120)).toBe(104)
  })

  it('is never negative', () => {
    expect(roomBetween(100, 90)).toBe(0)
  })
})

describe('useRoomAbove', () => {
  it('measures again when the keyboard lifts the card', async () => {
    const card = mountCard(vi.fn())
    cardTop(700)
    await card.setProps({ open: true })
    await nextTick()
    expect(roomOf(card)).toBe(628)
    expect(observed).toContain(document.querySelector('main'))

    cardTop(400)
    resized()
    expect(roomOf(card)).toBe(328)
  })

  it('leaves out what the browser pushed above the screen for the keyboard', async () => {
    const viewport = Object.assign(new EventTarget(), { offsetTop: 0 })
    vi.stubGlobal('visualViewport', viewport)
    const card = mountCard(vi.fn())
    cardTop(700)
    await card.setProps({ open: true })
    await nextTick()
    expect(roomOf(card)).toBe(628)

    viewport.offsetTop = 250
    viewport.dispatchEvent(new Event('scroll'))
    expect(roomOf(card)).toBe(378)

    await card.setProps({ open: false })
    await nextTick()
    viewport.offsetTop = 0
    viewport.dispatchEvent(new Event('scroll'))
    expect(roomOf(card)).toBe(378)
  })

  it('closes on a press on anything but the list and the message field', async () => {
    const close = vi.fn()
    const card = mountCard(close)
    await card.setProps({ open: true })
    await nextTick()

    card.get('textarea').element.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    card.get('#list').element.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    expect(close).not.toHaveBeenCalled()

    card.get('#outside').element.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    expect(close).toHaveBeenCalledTimes(1)
    card.get('#plus').element.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    expect(close).toHaveBeenCalledTimes(2)
  })

  it('stops listening once the list is closed', async () => {
    const close = vi.fn()
    const card = mountCard(close)
    await card.setProps({ open: true })
    await nextTick()
    await card.setProps({ open: false })
    await nextTick()

    document.getElementById('outside')?.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    expect(close).not.toHaveBeenCalled()
    expect(observed).toEqual([])
  })
})
