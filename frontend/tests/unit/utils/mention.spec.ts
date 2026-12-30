import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import {
  AI_HANDLES,
  isAiHandle,
  mayNameAi,
  openMention,
  withHandle,
  withoutMention,
} from '@/utils/mention'

describe('an "@" at the end of a message', () => {
  it('is found behind a space or at the start, and never inside a mail address', () => {
    expect(openMention('@')).toBe('')
    expect(openMention('Ask @be')).toBe('be')
    expect(openMention('Ask @ben ')).toBeNull()
    expect(openMention('ana@example.org')).toBeNull()
  })

  it('goes for a file and becomes the whole handle for a person', () => {
    expect(withoutMention('Look at @off')).toBe('Look at')
    expect(withHandle('Look at this, @be', 'Ben Smith')).toBe('Look at this, @Ben Smith ')
    expect(withHandle('@', 'A$&B')).toBe('@A$&B ')
  })

  it('knows the AI in any casing, also with a comma behind it', () => {
    expect(['AI', 'ki', 'IA,', 'yz:', 'Synaplan?'].every(isAiHandle)).toBe(true)
    expect(['', 'a', 'aix', 'ben'].some(isAiHandle)).toBe(false)
  })

  it('says no only where the server says no as well', () => {
    expect(['@AI when?', 'so, @ki: when?', 'Write `@AI`'].every((text) => mayNameAi(text))).toBe(
      true
    )
    expect(['AI is fine', '@Ben when?', ''].some((text) => mayNameAi(text))).toBe(false)
    expect(mayNameAi('@Ki Nguyen when?', ['Ki Nguyen'])).toBe(false)
    expect(mayNameAi('@Ki Nguyen and @KI: when?', ['Ki Nguyen'])).toBe(true)
    expect(mayNameAi('@Ki when?', ['Ki'])).toBe(true)
  })

  it.each(['en', 'de', 'es', 'fr', 'tr'])('offers a handle in %s that the server knows', (lang) => {
    const chat = JSON.parse(readFileSync(`src/i18n/locales/${lang}/chat.json`, 'utf8'))
    const handle = JSON.stringify(chat).match(/"aiHandle":"([^"]+)"/)?.[1] ?? ''
    expect(AI_HANDLES).toContain(handle.toLowerCase())
  })
})
