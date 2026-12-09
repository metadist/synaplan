import type { Page } from '@playwright/test'

/**
 * The text contrast audit of the UX polish walk (2026-10-23), as a Playwright
 * helper: every visible text element below WCAG AA (4.5:1, or 3:1 for large
 * text), grouped by colour pair.
 *
 * Traps it handles, each of which produced false numbers before:
 * - Tailwind v4 emits oklch() colours; they are converted through a 1×1 canvas.
 * - The route transition fades the page in; measuring before it settles
 *   multiplies every colour by the running opacity, so finite animations are
 *   awaited first.
 * - CSS opacity composites a whole subtree, background included. Text and its
 *   background are therefore both composited through every opacity group on
 *   the ancestor chain; fading only the text over an unfaded background
 *   overstates the contrast.
 *
 * Only the element's own ancestor chain is composited; an unrelated sibling
 * painted underneath is not seen. Where an ancestor has a background image, or
 * no opaque layer exists, the page colour (`--bg-app`) is assumed and the
 * failure is marked approximate.
 */

export interface ContrastFailure {
  ratio: number
  need: number
  approx: boolean
  count: number
  /** "r,g,b on r,g,b" after compositing */
  pair: string
  classes: string[]
  samples: string[]
}

export interface ContrastReport {
  url: string
  /** The class list of `<html>`, e.g. "design-v2 dark theme-oled" */
  theme: string
  checked: number
  failures: ContrastFailure[]
}

interface AuditRun {
  selfTestProblems: string[]
  report: ContrastReport
}

/** Serialised into the page by `page.evaluate`, so it may not reach outside its own body. */
function auditInPage(): AuditRun {
  interface Rgba {
    r: number
    g: number
    b: number
    a: number
  }

  const canvas = document.createElement('canvas')
  canvas.width = 1
  canvas.height = 1
  const ctx = canvas.getContext('2d', { willReadFrequently: true })
  if (!ctx) {
    throw new Error('contrast audit: the page has no 2d canvas')
  }

  const parse = (colour: string): Rgba => {
    const rgb = colour.match(/rgba?\(([^)]+)\)/)
    if (rgb) {
      const parts = rgb[1]
        .split(/[ ,/]+/)
        .filter(Boolean)
        .map(Number)
      return { r: parts[0], g: parts[1], b: parts[2], a: parts.length > 3 ? parts[3] : 1 }
    }
    ctx.clearRect(0, 0, 1, 1)
    ctx.fillStyle = '#000'
    ctx.fillStyle = colour
    ctx.fillRect(0, 0, 1, 1)
    const data = ctx.getImageData(0, 0, 1, 1).data
    return data[3] === 0
      ? { r: 0, g: 0, b: 0, a: 0 }
      : { r: data[0], g: data[1], b: data[2], a: data[3] / 255 }
  }

  const luminance = ({ r, g, b }: Rgba): number => {
    const channel = (value: number): number => {
      const v = value / 255
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)
    }
    return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
  }

  const ratio = (first: Rgba, second: Rgba): number => {
    const a = luminance(first)
    const b = luminance(second)
    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)
  }

  // Premultiplied colours: { r, g, b } already multiplied by a.
  const premultiply = (c: Rgba): Rgba => ({ r: c.r * c.a, g: c.g * c.a, b: c.b * c.a, a: c.a })
  const over = (top: Rgba, bottom: Rgba): Rgba => ({
    r: top.r + bottom.r * (1 - top.a),
    g: top.g + bottom.g * (1 - top.a),
    b: top.b + bottom.b * (1 - top.a),
    a: top.a + bottom.a * (1 - top.a),
  })
  const fade = (c: Rgba, opacity: number): Rgba => ({
    r: c.r * opacity,
    g: c.g * opacity,
    b: c.b * opacity,
    a: c.a * opacity,
  })
  const TRANSPARENT: Rgba = { r: 0, g: 0, b: 0, a: 0 }
  const pageColour = (): Rgba => {
    const value = getComputedStyle(document.documentElement).getPropertyValue('--bg-app').trim()
    return { ...parse(value || '#ffffff'), a: 1 }
  }

  // Renders one pixel of `el` from the root down: each element paints its
  // background, then its children on top, and the result is faded by the
  // element's opacity as one group. With `text` set, the text colour is the
  // topmost layer inside `el`; without it, the pixel next to the glyph.
  const renderPixel = (el: Element, text: Rgba | null): { colour: Rgba; approx: boolean } => {
    const chain: Element[] = []
    for (let node: Element | null = el; node; node = node.parentElement) chain.unshift(node)
    let approx = false
    let content = text ? premultiply(text) : TRANSPARENT
    for (let i = chain.length - 1; i >= 0; i--) {
      const style = getComputedStyle(chain[i])
      if (style.backgroundImage && style.backgroundImage !== 'none') approx = true
      content = over(content, premultiply(parse(style.backgroundColor)))
      content = fade(content, Number(style.opacity))
    }
    if (content.a < 0.999) approx = true
    const out = over(content, premultiply(pageColour()))
    return { colour: { r: out.r, g: out.g, b: out.b, a: 1 }, approx }
  }

  const measure = (el: Element) => {
    const style = getComputedStyle(el)
    const fg = renderPixel(el, parse(style.color))
    const bg = renderPixel(el, null)
    const size = parseFloat(style.fontSize)
    const large = size >= 24 || (Number(style.fontWeight) >= 700 && size >= 18.66)
    return {
      fg: fg.colour,
      bg: bg.colour,
      ratio: ratio(fg.colour, bg.colour),
      need: large ? 3 : 4.5,
      approx: fg.approx || bg.approx,
    }
  }

  const visible = (el: Element): boolean => {
    const box = el.getBoundingClientRect()
    if (box.width < 1 || box.height < 1 || box.bottom < 0 || box.top > innerHeight * 3) return false
    const style = getComputedStyle(el)
    return style.visibility !== 'hidden' && style.display !== 'none' && Number(style.opacity) > 0.05
  }

  const hasOwnText = (el: Element): boolean =>
    [...el.childNodes].some(
      (node) => node.nodeType === Node.TEXT_NODE && (node.textContent ?? '').trim().length > 0
    )

  const selfTest = (): string[] => {
    const host = document.createElement('div')
    host.style.cssText =
      'position:fixed;left:0;top:0;z-index:2147483647;background:#fff;padding:4px;font:16px sans-serif'
    host.innerHTML = [
      // White text on a black panel at 0.5 opacity over white renders at ~3.98:1.
      // Fading only the text would compare grey with black and claim ~5.3:1.
      '<div data-case="opacity-group" style="background:#000;color:#fff;opacity:.5">Faded panel</div>',
      // A lone counter is text too.
      '<span data-case="single-char" style="color:#777">0</span>',
      // Plain black on white, the 21:1 anchor.
      '<span data-case="anchor" style="color:#000">Anchor</span>',
    ].join('')
    document.body.appendChild(host)
    try {
      const pick = (name: string): Element => {
        const found = host.querySelector(`[data-case="${name}"]`)
        if (!found) throw new Error(`contrast audit self-test: case ${name} missing`)
        return found
      }
      const group = measure(pick('opacity-group')).ratio
      const anchor = measure(pick('anchor')).ratio
      const single = pick('single-char')
      const problems: string[] = []
      if (Math.abs(group - 3.98) > 0.1) {
        problems.push(`opacity-group: expected ~3.98, got ${group.toFixed(2)}`)
      }
      if (Math.abs(anchor - 21) > 0.1)
        problems.push(`anchor: expected 21, got ${anchor.toFixed(2)}`)
      if (!hasOwnText(single) || !visible(single)) {
        problems.push('single-char: a one-character text node is not audited')
      }
      return problems
    } finally {
      host.remove()
    }
  }

  const selfTestProblems = selfTest()
  const failures = new Map<string, ContrastFailure>()
  let checked = 0
  for (const el of document.querySelectorAll('body *:not(script):not(style)')) {
    if (el.closest('svg')) continue
    if (!hasOwnText(el) || !visible(el)) continue
    if (el.closest('[disabled],[aria-disabled="true"]')) continue
    // A closed drawer keeps its layout box but is not on screen.
    if (el.closest('[aria-hidden="true"],[inert],[hidden]')) continue
    const m = measure(el)
    checked++
    if (m.ratio >= m.need) continue
    const pair = [m.fg, m.bg].map((c) => [c.r, c.g, c.b].map(Math.round).join(',')).join(' on ')
    // Keyed apart, so an approximate row cannot hide an exact one with the same colours.
    const key = m.approx ? `${pair} ~` : pair
    const entry = failures.get(key) ?? {
      ratio: Number(m.ratio.toFixed(2)),
      need: m.need,
      approx: m.approx,
      count: 0,
      pair,
      classes: [],
      samples: [],
    }
    entry.count++
    if (entry.samples.length < 3) entry.samples.push((el.textContent ?? '').trim().slice(0, 40))
    const classes = (el.getAttribute('class') ?? '')
      .split(/\s+/)
      .filter((name) => /txt-|text-|opacity|pill|btn|status/.test(name))
      .slice(0, 4)
      .join(' ')
    if (classes && !entry.classes.includes(classes)) entry.classes.push(classes)
    failures.set(key, entry)
  }

  return {
    selfTestProblems,
    report: {
      url: location.pathname + location.search,
      theme: document.documentElement.className,
      checked,
      failures: [...failures.values()].sort((a, b) => b.count - a.count),
    },
  }
}

/** Waits until every finite animation and transition has finished. */
async function settle(page: Page): Promise<void> {
  await page.evaluate(async () => {
    await new Promise((resolve) => setTimeout(resolve, 300))
    const pending = document
      .getAnimations()
      .filter((animation) => animation.effect?.getComputedTiming().iterations !== Infinity)
      .map((animation) => animation.finished.catch(() => undefined))
    await Promise.all(pending)
  })
}

/** Audits the current page once it has settled; throws if the audit's own self-test fails. */
export async function auditContrast(page: Page): Promise<ContrastReport> {
  await settle(page)
  const run = await page.evaluate(auditInPage)
  if (run.selfTestProblems.length > 0) {
    throw new Error(`contrast audit self-test failed: ${run.selfTestProblems.join('; ')}`)
  }
  return run.report
}

/** One line per colour pair, the format the walk pasted into STATUS.md. */
export function describeFailure(failure: ContrastFailure): string {
  const approx = failure.approx ? '~' : ''
  return `${failure.ratio.toFixed(2)}<${failure.need}${approx} x${failure.count} [${failure.pair}] {${failure.classes.join(' | ')}} ${JSON.stringify(failure.samples)}`
}
