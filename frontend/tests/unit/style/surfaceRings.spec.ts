// @vitest-environment node
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/**
 * The rings that show focus, an error or a selection are box-shadows from the
 * utilities layer. A box-shadow in style-v2.css, which has no layer, wins over
 * all of them: the ring an element asks for is gone, and nothing else looks
 * different. So `.surface-chip` sets none, and `.surface-card`, which needs its
 * own shadow, carries the ring along in every rule that sets one.
 *
 * For the chip only the rules for the surface itself count, in any theme. A
 * rule for one place, such as the date chips of the chat, may set a shadow when
 * nothing there has a ring.
 */
type Rule = { selectors: string[]; body: string }

function rulesOf(file: string): Rule[] {
  const path = fileURLToPath(new URL(`../../../src/${file}`, import.meta.url))
  const css = readFileSync(path, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')
  return [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selectors, body]) => ({
    selectors: selectors.split(',').map((selector) => selector.trim()),
    body,
  }))
}

const rulesFor = (file: string, selector: RegExp): Rule[] =>
  rulesOf(file).filter(({ selectors }) => selectors.some((one) => selector.test(one)))

const shadowOf = ({ body }: Rule): string | undefined => body.match(/box-shadow:([^;]*)/)?.[1]

describe('.surface-chip', () => {
  it.each(['style.css', 'style-v2.css'])('sets no box-shadow in %s', (file) => {
    const rules = rulesFor(file, /^(\.[\w-]+)*\s*\.surface-chip$/)

    expect(rules).not.toHaveLength(0)
    for (const rule of rules) {
      expect(shadowOf(rule), rule.selectors.join(', ')).toBeUndefined()
    }
  })
})

describe('.surface-card', () => {
  it('carries the ring of the element along in every shadow of style-v2.css', () => {
    const shadows = rulesFor('style-v2.css', /\.surface-card[\w.:-]*$/).filter(shadowOf)

    expect(shadows.length).toBeGreaterThan(1)
    for (const rule of shadows) {
      expect(shadowOf(rule), rule.selectors.join(', ')).toMatch(
        /^\s*var\(--tw-ring-offset-shadow[^)]*\),\s*var\(--tw-ring-shadow[^)]*\),/
      )
    }
  })
})

/**
 * A dark card sets its own shadow and border, and it wins over a rule for
 * `select:focus` that does not name the theme. So each theme needs the line.
 */
describe('a focused field', () => {
  it.each([
    '.design-v2 textarea:focus',
    '.design-v2.dark textarea:focus',
    '.design-v2 select:focus',
    '.design-v2.dark select:focus',
    ".design-v2 input[type='text']:focus",
    ".design-v2.dark input[type='text']:focus",
    '.design-v2 input:not([type]):focus',
    ".design-v2 input[type='date']:focus",
  ])('%s has a line of 2 px in the brand colour', (selector) => {
    const body = rulesOf('style-v2.css')
      .filter(({ selectors }) => selectors.includes(selector))
      .map((rule) => rule.body)
      .join('')

    expect(body).toMatch(/border-color: var\(--field-line, var\(--brand\)\)/)
    expect(body).toMatch(/box-shadow: inset 0 0 0 1px var\(--field-line, var\(--brand\)\)/)
  })

  it.each(['input', 'select', 'textarea'])(
    '%s shows the line in the error colour once it is marked wrong',
    (field) => {
      const body = rulesOf('style-v2.css')
        .filter(({ selectors }) =>
          ['.design-v2', '.design-v2.dark'].every((theme) =>
            selectors.includes(`${theme} ${field}[aria-invalid='true']`)
          )
        )
        .map((rule) => rule.body)
        .join('')

      expect(body).toContain('--field-line: var(--status-error)')
      expect(body).toContain('border-color: var(--field-line)')
      expect(body).toContain('box-shadow: inset 0 0 0 1px var(--field-line)')
    }
  )
})
