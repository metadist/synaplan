/**
 * Shared measurements for the layout UI guard: layout.spec.ts holds the
 * geometry contracts, layout-axe.spec.ts the axe scans. The guard is two spec
 * files because Playwright assigns whole files to CI shards and runs one file
 * in one worker.
 */
import AxeBuilder from '@axe-core/playwright'
import type { Locator } from '@playwright/test'
import { test, expect, type Page } from '../test-setup'
import { selectors } from './selectors'
import { TIMEOUTS } from '../config/config'

export const NAV = selectors.nav
export const CHAT = selectors.chat
/**
 * An empty composer puts live voice in the send slot, and in a call the
 * button that ends it. Typed text brings the send button back. Either
 * control is the primary action the layout guard has to keep on screen.
 */
export const composerAction = `${CHAT.sendBtn}, [data-testid="btn-chat-live-voice"]`

/**
 * Touch-target floor in px — §4.3 #1/#2: interactive nav targets are 44 px
 * minimum (desktop rail and the mobile push-drawer).
 */
export const MIN_TARGET_PX = 44

/**
 * Phone chrome — matches `isPhoneChromeSize` in usePhoneChrome.ts: the
 * rail exists only when the viewport is both ≥768px wide AND ≥520px tall.
 * Landscape phones (wide but short) keep the push-drawer.
 */
const MOBILE_MAX_WIDTH = 768
const PHONE_CHROME_MAX_HEIGHT = 520

export function isMobileViewport(page: Page): boolean {
  const size = page.viewportSize()
  return size !== null && (size.width < MOBILE_MAX_WIDTH || size.height < PHONE_CHROME_MAX_HEIGHT)
}

/** App-mode switch, same mechanism navigation.spec.ts uses. */
export async function ensureAdvancedMode(page: Page) {
  await page.evaluate(() => localStorage.setItem('app_mode', 'advanced'))
  await page.reload()
  await expect(page.locator(CHAT.textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
}

/** The #1 mobile breakage: horizontal page overflow. */
export async function expectNoHorizontalOverflow(page: Page, surface: string) {
  const overflow = await page.evaluate(() => {
    const el = document.documentElement
    return { scrollWidth: el.scrollWidth, clientWidth: el.clientWidth }
  })
  expect(
    overflow.scrollWidth,
    `${surface}: horizontal overflow (scrollWidth ${overflow.scrollWidth} > clientWidth ${overflow.clientWidth})`
  ).toBeLessThanOrEqual(overflow.clientWidth + 1)
}

/**
 * Bounding box once it is stable across two consecutive frames — never
 * measure mid enter-transition (toBeVisible resolves on the FIRST frame,
 * before Vue's transition has even registered with getAnimations()).
 */
async function stableBoundingBox(page: Page, selector: string) {
  const locator = page.locator(selector)
  let prev = await locator.boundingBox()
  for (let i = 0; i < 20; i++) {
    await page.waitForTimeout(100)
    const cur = await locator.boundingBox()
    if (
      prev &&
      cur &&
      Math.abs(cur.x - prev.x) < 0.5 &&
      Math.abs(cur.y - prev.y) < 0.5 &&
      Math.abs(cur.width - prev.width) < 0.5 &&
      Math.abs(cur.height - prev.height) < 0.5
    ) {
      return cur
    }
    prev = cur
  }
  return prev
}

/** Element must sit fully inside the viewport. */
export async function expectInsideViewport(page: Page, selector: string, label: string) {
  const box = await stableBoundingBox(page, selector)
  expect(box, `${label}: not rendered`).not.toBeNull()
  const viewport = page.viewportSize()
  expect(viewport).not.toBeNull()
  if (!box || !viewport) return
  expect(box.x, `${label}: clipped left`).toBeGreaterThanOrEqual(0)
  expect(box.y, `${label}: clipped top`).toBeGreaterThanOrEqual(0)
  expect(box.x + box.width, `${label}: clipped right`).toBeLessThanOrEqual(viewport.width + 1)
  expect(box.y + box.height, `${label}: clipped bottom`).toBeLessThanOrEqual(viewport.height + 1)
}

/** Every control is there and stands inside the frame, and none lies on another. */
export async function expectApartInside(frame: Locator, controls: string[], label: string) {
  await expect
    .poll(
      () =>
        frame.evaluate((element, selectors) => {
          const outer = element.getBoundingClientRect()
          const faults: string[] = []
          const boxes = selectors.flatMap((selector) => {
            const box = element.querySelector(selector)?.getBoundingClientRect()
            if (!box || box.width === 0) {
              faults.push(`${selector} is missing`)
              return []
            }
            if (box.left < outer.left - 0.5 || box.right > outer.right + 0.5) {
              faults.push(`${selector} leaves the frame`)
            }
            return [{ selector, box }]
          })
          boxes.forEach(({ selector, box }, index) => {
            for (const other of boxes.slice(index + 1)) {
              const apart =
                box.right <= other.box.left + 0.5 ||
                other.box.right <= box.left + 0.5 ||
                box.bottom <= other.box.top + 0.5 ||
                other.box.bottom <= box.top + 0.5
              if (!apart) faults.push(`${selector} lies on ${other.selector}`)
            }
          })
          return faults
        }, controls),
      { message: label, timeout: TIMEOUTS.SHORT }
    )
    .toEqual([])
}

/**
 * Layer 2 — axe scan, report-only (phase 0.5). Findings are attached to the
 * test report and annotated, but NEVER fail the run. Flip to expect() per
 * surface once it is clean (target: blocking by end of phase 2).
 */
/**
 * axe composites ancestor opacity into the colors it measures, so scanning
 * mid-fade-in reports the half-transparent frame instead of the resting one
 * (the login entry animation alone produced seven phantom colour-contrast
 * violations). Wait for every finite animation and transition to reach its end
 * state first; infinite ones (background float, spinners) never finish and are
 * skipped.
 */
async function waitForAnimationsSettled(page: Page) {
  await page.evaluate(async () => {
    const pending = document
      .getAnimations()
      .filter((animation) => animation.effect?.getComputedTiming().iterations !== Infinity)
      .map((animation) => animation.finished.catch(() => undefined))
    await Promise.all(pending)
  })
}

export async function axeIn(page: Page, selector: string, surface: string) {
  await waitForAnimationsSettled(page)
  const results = await new AxeBuilder({ page })
    .include(selector)
    .withTags(['wcag2a', 'wcag2aa'])
    .analyze()
  const severe = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')
  expect(severe, `${surface}: ${severe.map((v) => v.id).join(', ')}`).toEqual([])
}

export async function paintTheme(page: Page, mode: 'light' | 'dark') {
  await page.evaluate((dark) => {
    localStorage.setItem('theme', dark ? 'dark' : 'light')
    document.documentElement.classList.toggle('dark', dark)
    document.documentElement.classList.remove('theme-oled')
  }, mode === 'dark')
}

export async function axeBlocking(page: Page, surface: string) {
  await waitForAnimationsSettled(page)
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
  const severe = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')
  expect(severe, `${surface}: ${severe.map((v) => v.id).join(', ')}`).toEqual([])
}

export async function axeReportOnly(page: Page, surface: string, colorScheme: 'light' | 'dark') {
  await page.emulateMedia({ colorScheme })
  await waitForAnimationsSettled(page)
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
  const severe = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')
  await test.info().attach(`axe-${surface}-${colorScheme}.json`, {
    body: JSON.stringify(severe, null, 2),
    contentType: 'application/json',
  })
  test.info().annotations.push({
    type: 'axe-report-only',
    description: `${surface} (${colorScheme}): ${severe.length} serious/critical violation(s)`,
  })
  await page.emulateMedia({ colorScheme: 'light' })
}
