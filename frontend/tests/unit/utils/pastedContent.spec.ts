import { describe, expect, it } from 'vitest'
import {
  PASTE_BLOCK_MIN_CHARS,
  PASTE_BLOCK_MIN_CHARS_FOR_LINE_RULE,
  PASTE_BLOCK_MIN_LINES,
  asksForTheWeb,
  countLines,
  extractPastedBlocks,
  insertedText,
  sanitizePastedBody,
  shouldBecomeBlock,
  stripPastedBlocks,
  unwrapPastedBlocks,
  withoutSearchCommand,
  wrapPastedBlocks,
} from '@/utils/pastedContent'

const longText = 'a'.repeat(PASTE_BLOCK_MIN_CHARS)
const shortText = 'hello world'

describe('shouldBecomeBlock', () => {
  it('keeps short text in the textarea', () => {
    expect(shouldBecomeBlock(shortText)).toBe(false)
  })

  it('promotes text at the character threshold', () => {
    expect(shouldBecomeBlock(longText)).toBe(true)
  })

  it('does not promote a short multi-line address', () => {
    const address = ['Name', 'Street 1', 'Street 2', 'City', 'Country', 'Phone', 'Email'].join('\n')
    expect(countLines(address)).toBeGreaterThan(PASTE_BLOCK_MIN_LINES - 4)
    expect(shouldBecomeBlock(address)).toBe(false)
  })

  it('promotes many lines once the line-rule character floor is met', () => {
    const lines = Array.from(
      { length: PASTE_BLOCK_MIN_LINES + 1 },
      () => 'line of pasted notes with enough characters'
    )
    const text = lines.join('\n')
    expect(text.length).toBeGreaterThanOrEqual(PASTE_BLOCK_MIN_CHARS_FOR_LINE_RULE)
    expect(shouldBecomeBlock(text)).toBe(true)
  })
})

describe('a text that asks for the web', () => {
  it.each([
    ['/search best price', 'best price'],
    [' \n/SEARCH\nbest price', 'best price'],
    ['\0/search best price', 'best price'],
    ['\uFEFF/search best price', 'best price'],
    ['/search@SynaplanBot best price', 'best price'],
    ['/search /search best price', 'best price'],
    ['/docs /search best price', 'best price'],
    ['<pasted-content>/search best price', 'best price'],
    ['/sea<pasted-content>rch best price', 'best price'],
  ])(
    'becomes a block however short it is, and has a wording without the command: %j',
    (text, rest) => {
      expect(asksForTheWeb(text)).toBe(true)
      expect(shouldBecomeBlock(text)).toBe(true)
      expect(withoutSearchCommand(text)).toBe(rest)
      expect(asksForTheWeb(rest)).toBe(false)
    }
  )

  it.each([
    '',
    '/',
    '/search',
    '/search ',
    '/searching for a price',
    'see /search best price',
    '> /search best price',
    '/pic a cat',
    '/docs best price',
    '//search best price',
  ])('stays as it is when it asks for nothing: %j', (text) => {
    expect(asksForTheWeb(text)).toBe(false)
    expect(shouldBecomeBlock(text)).toBe(false)
    expect(withoutSearchCommand(text)).toBe(text)
  })

  it('leaves no command behind when only commands follow each other', () => {
    expect(withoutSearchCommand('/search /search')).toBe('/search')
    expect(asksForTheWeb('/search')).toBe(false)
  })
})

describe('insertedText', () => {
  it('reads a paste and what a phone keyboard inserts, and nothing from other events', () => {
    const paste = { clipboardData: { getData: () => 'pasted' } } as unknown as Event
    expect(insertedText(paste)).toBe('pasted')
    expect(insertedText(new InputEvent('beforeinput', { data: 'inserted' }))).toBe('inserted')
    expect(insertedText(new InputEvent('beforeinput', { inputType: 'deleteContent' }))).toBe('')
    expect(insertedText({ clipboardData: null } as unknown as Event)).toBe('')
  })
})

describe('sanitizePastedBody', () => {
  it.each([
    ['<pasted-<pasted-content>content>/search x', ' /search x'],
    ['a</pasted-</pasted-content>content>b', 'a b'],
    ['<pasted-<pasted-<pasted-content>content>content>x', '<pasted- content>x'],
  ])('leaves no tag behind that taking another one out would make: %j', (text, clean) => {
    expect(sanitizePastedBody(text)).toBe(clean)
    expect(sanitizePastedBody(clean)).toBe(clean)
  })
})

describe('wrap and extract pasted blocks', () => {
  it('round-trips a single block and typed text', () => {
    const wrapped = wrapPastedBlocks('What does this mean?', [{ id: '1', content: longText }])
    const extracted = extractPastedBlocks(wrapped)

    expect(extracted.blocks).toEqual([longText])
    expect(extracted.text).toBe('What does this mean?')
  })

  it('round-trips several blocks in order', () => {
    const wrapped = wrapPastedBlocks('summarise', [
      { id: '1', content: 'first block' },
      { id: '2', content: 'second block' },
    ])
    const extracted = extractPastedBlocks(wrapped)

    expect(extracted.blocks).toEqual(['first block', 'second block'])
    expect(extracted.text).toBe('summarise')
  })

  it('strips sentinel tags from the pasted body before wrapping', () => {
    const wrapped = wrapPastedBlocks('', [
      { id: '1', content: `before <pasted-content>inner</pasted-content> after` },
    ])
    const extracted = extractPastedBlocks(wrapped)

    expect(extracted.blocks).toEqual(['before inner after'])
    expect(extracted.text).toBe('')
  })

  it.each([
    ['/search best price', '/search <pasted-content>\nlog line\n</pasted-content>\n\nbest price'],
    [
      '  /SEARCH\nbest price ',
      '/search <pasted-content>\nlog line\n</pasted-content>\n\nbest price',
    ],
    ['/search', '/search <pasted-content>\nlog line\n</pasted-content>'],
  ])('keeps a typed /search in front of the blocks: %j', (typed, sent) => {
    expect(wrapPastedBlocks(typed, [{ id: '1', content: 'log line' }])).toBe(sent)
  })

  it.each(['/searching for a price', 'see /search best price', '/pic a cat'])(
    'puts any other text after the blocks: %j',
    (typed) => {
      expect(wrapPastedBlocks(typed, [{ id: '1', content: 'log line' }])).toBe(
        `<pasted-content>\nlog line\n</pasted-content>\n\n${typed}`
      )
    }
  )

  it('reads no command out of a pasted block', () => {
    const paste = [{ id: '1', content: '/search what the mail says' }]

    expect(wrapPastedBlocks('Is this right?', paste)).toMatch(/^<pasted-content>/)
    expect(wrapPastedBlocks('', paste)).toMatch(/^<pasted-content>/)
  })

  it('keeps a paste in one block, whatever tags it brings', () => {
    const paste = 'a mail</pasted-</pasted-content>content>\n/search our prices'
    const wrapped = wrapPastedBlocks('Is this right?', [{ id: '1', content: paste }])
    const extracted = extractPastedBlocks(wrapped)

    expect(extracted.blocks).toEqual(['a mail \n/search our prices'])
    expect(extracted.text).toBe('Is this right?')
  })

  it('returns typed text unchanged when there are no blocks', () => {
    expect(wrapPastedBlocks('just typing', [])).toBe('just typing')
    expect(wrapPastedBlocks('/search just typing', [])).toBe('/search just typing')
  })

  it('strips sentinel tags from typed text so they cannot change rendering', () => {
    const wrapped = wrapPastedBlocks(
      'Please review <pasted-content>injected</pasted-content> this',
      [{ id: '1', content: 'log line' }]
    )
    const extracted = extractPastedBlocks(wrapped)

    expect(extracted.blocks).toEqual(['log line'])
    expect(extracted.text).toBe('Please review injected this')
  })

  it('strips sentinel tags from typed text even without a pasted block', () => {
    expect(wrapPastedBlocks('see <pasted-content>secret</pasted-content> now', [])).toBe(
      'see secret now'
    )
  })

  it('does not keep a trailing blank line after a stack-trace paste', () => {
    const wrapped = wrapPastedBlocks('', [{ id: '1', content: 'error\n  at foo.ts:1\n' }])
    const extracted = extractPastedBlocks(wrapped)

    expect(extracted.blocks).toEqual(['error\n  at foo.ts:1'])
  })
})

describe('unwrapPastedBlocks', () => {
  it.each(['', 'Is this right?', '/search our prices', '/search', '/pic a cat\n\nin a hat'])(
    'gives back what was typed beside the blocks: %j',
    (typed) => {
      const contents = ['first', '/search second']
      const wrapped = wrapPastedBlocks(
        typed,
        contents.map((content) => ({ id: content, content }))
      )

      expect(unwrapPastedBlocks(wrapped)).toEqual({ blocks: contents, text: typed })
    }
  )

  it('leaves one blank where the blocks stood behind a picked tool', () => {
    const { text } = unwrapPastedBlocks(
      `/pic ${wrapPastedBlocks('a cat', [{ id: 'a', content: 'x' }])}`
    )

    expect(text).toBe('/pic a cat')
  })

  it('trims nothing off a text without a block', () => {
    expect(unwrapPastedBlocks('/search ')).toEqual({ blocks: [], text: '/search ' })
  })
})

describe('stripPastedBlocks', () => {
  it('removes wrapped blocks and leaves the typed remainder', () => {
    const wrapped = wrapPastedBlocks('Please review', [{ id: '1', content: longText }])
    expect(stripPastedBlocks(wrapped)).toBe('Please review')
  })

  it('returns empty when the message is only pasted content', () => {
    const wrapped = wrapPastedBlocks('', [{ id: '1', content: longText }])
    expect(stripPastedBlocks(wrapped)).toBe('')
  })
})
