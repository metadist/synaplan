// @vitest-environment node
import { readdirSync, readFileSync } from 'node:fs'
import { join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/**
 * The iPhone Duo shows the clock, Wi-Fi and battery in a strip at the side of
 * the window (`--edge-bar-*` in style.css). Whatever covers the whole window
 * lies under that strip unless it carries `.modal-overlay` or `.edge-safe`, or
 * takes both widths into its own padding.
 */
const src = fileURLToPath(new URL('../../../src/', import.meta.url))
const css = readFileSync(join(src, 'style.css'), 'utf8')

/**
 * Layers with nothing to read or tap at the edge: a click catcher, a dimmer, a
 * picture. The two palettes open inside the composer card, which is clear.
 */
const NO_CONTENT = [
  'components/AmbientBackground.vue',
  'components/CommandPalette.vue',
  'components/FileMentionPalette.vue',
  'components/ImpersonationBanner.vue',
  'components/MobileNav.vue',
  'components/SidebarNavFlyout.vue',
  'components/projects/ChatProjectPicker.vue',
  'components/projects/ProjectPopMenu.vue',
  'components/projects/ProjectRowMenu.vue',
  'components/sidebar/ChatHistoryList.vue',
  'components/sidebar/SidebarPanelFooter.vue',
  // The native sheet has no overlay of its own: its panel carries the class.
  'components/subscription/SubscriptionPaywallModal.vue',
]

function unprotectedLayers(): string[] {
  const found = new Set<string>()
  for (const entry of readdirSync(src, { recursive: true, encoding: 'utf8' })) {
    if (!entry.endsWith('.vue')) continue
    const text = readFileSync(join(src, entry), 'utf8')
    for (const [, , classes] of text.matchAll(/(["'])((?:(?!\1)[^\n])*)\1/g)) {
      const names = classes.split(/[\s'"]+/)
      if (!names.includes('fixed')) continue
      const spansWindow =
        names.includes('inset-0') ||
        names.includes('inset-x-0') ||
        (names.includes('left-0') && names.includes('right-0'))
      if (!spansWindow) continue
      if (names.includes('modal-overlay') || names.includes('edge-safe')) continue
      if (classes.includes('var(--edge-bar-left)') && classes.includes('var(--edge-bar-right)')) {
        continue
      }
      found.add(relative(src, join(src, entry)))
    }
  }
  return [...found].sort()
}

describe('side system bar', () => {
  it('keeps every full-window layer clear of the strip', () => {
    expect(unprotectedLayers()).toEqual([...NO_CONTENT].sort())
  })

  it('counts only what one side has more than the other, and only on iOS', () => {
    const rule = css.match(
      /@supports \(-webkit-touch-callout: none\) \{\s*:root,\s*:host \{([^}]*)\}/
    )?.[1]
    const compact = (rule ?? '').replace(/\s+/g, '')

    // An iPhone in landscape has the same inset on both sides: 0 is left.
    expect(compact).toContain(
      '--edge-bar-left:max(0px,env(safe-area-inset-left,0px)-env(safe-area-inset-right,0px))'
    )
    expect(compact).toContain(
      '--edge-bar-right:max(0px,env(safe-area-inset-right,0px)-env(safe-area-inset-left,0px))'
    )
  })

  it('is 0 wherever no such bar exists', () => {
    expect(css).toMatch(/:root,\s*:host \{\s*--edge-bar-left: 0px;\s*--edge-bar-right: 0px;\s*\}/)
    for (const side of ['left', 'right']) {
      expect(css).toMatch(
        new RegExp(`@property --edge-bar-${side} \\{[^}]*initial-value: 0px;[^}]*\\}`)
      )
    }
  })

  it('starts a dialog below the "View as user" pill at every width', () => {
    const viewing = css.match(/html\.synaplan-viewing-as \{([^}]*)\}/)?.[1] ?? ''
    const overlay = css.match(/\n {2}\.modal-overlay \{([^}]*)\}/)?.[1] ?? ''

    expect(viewing).toContain('--modal-top-inset')
    expect(viewing).toContain('var(--viewing-pill-space)')
    expect(overlay).toContain('var(--modal-top-inset)')
  })
})
