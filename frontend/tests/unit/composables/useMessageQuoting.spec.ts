import { afterEach, describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import { ref } from 'vue'
import { formatQuoteAsBlockquote, useMessageQuoting } from '@/composables/useMessageQuoting'

describe('formatQuoteAsBlockquote', () => {
  it('prefixes a single line with a Markdown blockquote marker', () => {
    expect(formatQuoteAsBlockquote('hello world')).toBe('> hello world')
  })

  it('prefixes every line of a multi-line excerpt', () => {
    expect(formatQuoteAsBlockquote('line one\nline two')).toBe('> line one\n> line two')
  })

  it('preserves empty lines as blockquote separators', () => {
    expect(formatQuoteAsBlockquote('a\n\nb')).toBe('> a\n> \n> b')
  })
})

describe('removePendingQuote', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  function quoting() {
    let api!: ReturnType<typeof useMessageQuoting>
    mount({
      setup() {
        api = useMessageQuoting(ref(null))
        return () => null
      },
    })
    api.pendingQuote.value = { text: 'an excerpt' }
    const field = document.body.appendChild(document.createElement('input'))
    return { api, field }
  }

  it('hands the focus to the reply field after a key press', () => {
    const { api, field } = quoting()

    api.removePendingQuote(true, field)

    expect(api.pendingQuote.value).toBeNull()
    expect(document.activeElement).toBe(field)
  })

  it('leaves the focus alone after a click', () => {
    const { api, field } = quoting()

    api.removePendingQuote(false, field)

    expect(api.pendingQuote.value).toBeNull()
    expect(document.activeElement).not.toBe(field)
  })

  it('does not send the reply while the key that removed the quote is still down', () => {
    const { api, field } = quoting()
    const press = (repeat: boolean, key = 'Enter') => {
      const event = new KeyboardEvent('keydown', { key, repeat, cancelable: true })
      field.dispatchEvent(event)
      return event.defaultPrevented
    }

    api.removePendingQuote(true, field)
    expect(press(true)).toBe(true)
    expect(press(true, 'Backspace')).toBe(false)

    window.dispatchEvent(new KeyboardEvent('keyup', { key: 'Enter' }))
    expect(press(true)).toBe(false)
  })
})
