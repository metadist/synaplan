import { describe, it, expect } from 'vitest'
import { parseAIResponse } from '@/utils/responseParser'

describe('parseAIResponse', () => {
  describe('markdown tables with links (issue #953)', () => {
    it('keeps a markdown table with links inline instead of extracting URL cards', () => {
      const content = `Here are the providers:

| Provider | Website |
| --- | --- |
| OpenAI | https://openai.com |
| Anthropic | https://anthropic.com |
| Google | https://google.com |
| Meta | https://ai.meta.com |

Let me know if you need more.`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(false)
      expect(result.hasLinks).toBe(false)
      const textPart = result.parts.find((p) => p.type === 'text')
      expect(textPart?.content).toContain('| Provider | Website |')
      expect(textPart?.content).toContain('https://openai.com')
      expect(textPart?.content).toContain('https://anthropic.com')
    })

    it('keeps a table with markdown links inline', () => {
      const content = `| Name | Link |
| --- | --- |
| One | [Example](https://example.com) |
| Two | [Docs](https://docs.example.com) |
| Three | [Blog](https://blog.example.com) |`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(false)
      const textPart = result.parts.find((p) => p.type === 'text')
      expect(textPart?.content).toContain('| Name | Link |')
      expect(textPart?.content).toContain('[Example](https://example.com)')
    })

    it('handles alignment markers in table separator', () => {
      const content = `| Left | Center | Right |
| :--- | :---: | ---: |
| https://one.com | https://two.com | https://three.com |
| https://four.com | https://five.com | https://six.com |`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(false)
    })
  })

  describe('clustered link list extraction (existing behavior preserved)', () => {
    it('still extracts a compact markdown link list (web search style)', () => {
      const content = `- [Example](https://example.com): The first source
- [Docs](https://docs.example.com): The documentation
- [Blog](https://blog.example.com): The blog post
- [API](https://api.example.com): The API reference`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(true)
      expect(result.hasLinks).toBe(true)
    })

    it('keeps a list of emphasized links inline, with their formatting', () => {
      const content = `Your home folder contains three folders:

- **[Documents](https://cloud.example.com/f/2484$9228%21ac05)**, last modified 4 Dec 2026
- **[Projects](https://cloud.example.com/f/2484$9228%21535e)**, last modified 4 Dec 2026
- **[Music](https://cloud.example.com/f/2484$9228%213d92)**, last modified 2 Dec 2026

Tell me which one to open.`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(false)
      expect(result.parts).toHaveLength(1)
      expect(result.parts[0].content).toBe(content)
    })

    it.each(['javascript:alert(1)', ' JavaScript:alert(1)', 'data:text/html,hello'])(
      'makes no cards of a list with an address that is never a link: %s',
      (address) => {
        const content = `- [Example](https://example.com): The first source
- [Docs](${address}): The documentation
- [Blog](https://blog.example.com): The blog post`

        expect(parseAIResponse(content).parts).toEqual([{ type: 'text', content }])
      }
    )

    it('starts the text after a link list behind the whole last link', () => {
      const content = `- [Example](https://example.com/a/very/long/path/to/the/first/page): The first source
- [Docs](https://docs.example.com/a/very/long/path/to/the/documentation): The documentation
- [Blog](https://blog.example.com/a/very/long/path/to/the/post)

Those are the sources.`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(true)
      expect(result.parts.at(-1)).toEqual({ type: 'text', content: 'Those are the sources.' })
    })

    it('keeps an answer that cites a source after each statement whole', () => {
      const content = `The prize went to three physicists [NobelPrize.org](https://www.nobelprize.org/a).

**Laureates:**
- **John Clarke** – UC Berkeley [NobelPrize.org](https://www.nobelprize.org/b)
- **Michel Devoret** – Yale [NobelPrize.org](https://www.nobelprize.org/c)

The prize money is 11 million SEK [NobelPrize.org](https://www.nobelprize.org/d).`

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(false)
      expect(result.parts).toEqual([{ type: 'text', content }])
    })

    it('does not extract links scattered across prose', () => {
      const content =
        'This is a long paragraph of prose. '.repeat(20) +
        ' See https://example.com for details. ' +
        'More prose here. '.repeat(20) +
        ' Also https://docs.example.com is useful. ' +
        'Even more prose. '.repeat(20) +
        ' Finally https://blog.example.com closes it.'

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'links')).toBe(false)
    })
  })

  describe('standalone JSON payloads', () => {
    it('treats a chat list JSON body as a json part', () => {
      const content = JSON.stringify({
        total: 2,
        chats: [
          { id: 1, title: 'Knowledge Base One', source: 'web', message_count: 4 },
          { id: 2, title: 'Project notes', source: 'file', message_count: 1 },
        ],
      })

      const result = parseAIResponse(content)

      expect(result.parts).toHaveLength(1)
      expect(result.parts[0]?.type).toBe('json')
      expect(result.parts[0]?.content).toContain('Knowledge Base One')
    })

    it('keeps prose that only mentions JSON as text', () => {
      const content = 'Here is a sample object: {"hello":"world"} and some explanation.'

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'json')).toBe(false)
      expect(result.parts[0]?.type).toBe('text')
    })

    it('does not treat a file-generation envelope as a json result', () => {
      const content = '{"BFILEPATH":"report.docx","BFILETEXT":"content"}'

      const result = parseAIResponse(content)

      expect(result.parts.some((p) => p.type === 'json')).toBe(false)
    })
  })
})
