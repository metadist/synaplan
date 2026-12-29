// @vitest-environment node
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/**
 * The rings that show focus, an error or a selection are box-shadows from the
 * utilities layer. A box-shadow on `.surface-chip` in style-v2.css, which has
 * no layer, wins over all of them: the ring an element asks for is gone, and
 * nothing else looks different.
 *
 * Only the rules for the surface itself count, in any theme. A rule for one
 * place, such as the date chips of the chat, may set a shadow when nothing
 * there has a ring.
 */
const SURFACE = /^(\.[\w-]+)*\s*\.surface-chip$/

describe('.surface-chip', () => {
  it.each(['style.css', 'style-v2.css'])('sets no box-shadow in %s', (file) => {
    const path = fileURLToPath(new URL(`../../../src/${file}`, import.meta.url))
    const css = readFileSync(path, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')
    const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter(([, selectors]) =>
      selectors.split(',').some((selector) => SURFACE.test(selector.trim()))
    )

    expect(rules).not.toHaveLength(0)
    for (const [, selectors, body] of rules) {
      expect(body, selectors.trim()).not.toContain('box-shadow')
    }
  })
})
