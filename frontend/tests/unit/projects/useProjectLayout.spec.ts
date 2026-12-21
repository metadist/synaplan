import { beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import {
  CHAT_WIDTH_DEFAULT,
  CHAT_WIDTH_MAX,
  CHAT_WIDTH_MIN,
  useProjectLayout,
} from '@/composables/useProjectLayout'
import { useAuthStore } from '@/stores/auth'

const KEY = 'synaplan.projectLayout.7'

function signIn(id: number): void {
  useAuthStore().user = { id } as never
}

describe('useProjectLayout', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    signIn(7)
  })

  it('starts with the chat at its default width and both sides shown', () => {
    const layout = useProjectLayout()
    expect(layout.chatWidth.value).toBe(CHAT_WIDTH_DEFAULT)
    expect(layout.hidden.value).toBe('none')
  })

  it('keeps a dragged width for the next visit', () => {
    useProjectLayout().setChatWidth(55.4)
    expect(useProjectLayout().chatWidth.value).toBe(55)
  })

  it('holds the width between its narrowest and its widest', () => {
    const layout = useProjectLayout()
    layout.setChatWidth(3)
    expect(layout.chatWidth.value).toBe(CHAT_WIDTH_MIN)
    layout.setChatWidth(400)
    expect(layout.chatWidth.value).toBe(CHAT_WIDTH_MAX)
    layout.setChatWidth(Number.NaN)
    expect(layout.chatWidth.value).toBe(CHAT_WIDTH_DEFAULT)
  })

  it('hides a side, brings it back, and never hides both', () => {
    const layout = useProjectLayout()
    layout.toggle('tabs')
    expect(layout.hidden.value).toBe('tabs')
    layout.toggle('chat')
    expect(layout.hidden.value).toBe('chat')
    layout.toggle('chat')
    expect(layout.hidden.value).toBe('none')
    layout.toggle('tabs')
    expect(useProjectLayout().hidden.value).toBe('tabs')
  })

  it('reads nothing it does not know from the storage', () => {
    localStorage.setItem(KEY, JSON.stringify({ chatWidth: '90', hidden: 'everything' }))
    expect(useProjectLayout().chatWidth.value).toBe(CHAT_WIDTH_DEFAULT)
    expect(useProjectLayout().hidden.value).toBe('none')
    localStorage.setItem(KEY, '{broken')
    expect(useProjectLayout().chatWidth.value).toBe(CHAT_WIDTH_DEFAULT)
    localStorage.setItem(KEY, JSON.stringify({ chatWidth: 99, hidden: 'chat' }))
    expect(useProjectLayout().chatWidth.value).toBe(CHAT_WIDTH_MAX)
    expect(useProjectLayout().hidden.value).toBe('chat')
  })

  it('keeps one layout per account', () => {
    useProjectLayout().toggle('chat')
    signIn(8)
    expect(useProjectLayout().hidden.value).toBe('none')
  })
})
