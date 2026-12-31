/**
 * Native keyboard, shrink model — the page gives up exactly the keyboard.
 *
 * In the app the shell writes the keyboard's overlap into
 * `--keyboard-inset-height` on every frame and flags `synaplan-keyboard-open`.
 * The content column shrinks by that amount: the composer's bottom edge meets
 * the keyboard's top edge, the fixed header buttons and the drawer stay put,
 * and a page outside the main layout (sign-in) shrinks and scrolls the same
 * way. A WebView that already shrank above the keyboard reports 0, so nothing
 * rises twice (synaplan-apps#29).
 *
 * The browser stands in for the shell: a SynaplanChatKeyboard bridge, the
 * inset on <html>, and a viewport resize for the WebView shrink.
 */
import { test, expect, LOGGED_OUT, type Page } from '../test-setup'
import { openApp } from '../helpers/auth'
import { selectors } from '../helpers/selectors'

const WIDTH = 412
const FULL_HEIGHT = 915
const KEYBOARD = 320
const KEYBOARD_TOP = FULL_HEIGHT - KEYBOARD
/** Between the message card and a list above it: 8px, less the border of the card. */
const LIST_GAP = 7
const MIN_LIST_HEIGHT = 60
/** One line that says there is nothing to pick. */
const MIN_EMPTY_LIST_HEIGHT = 20
// The lowest page there is (a phone on its side in Safari): the name of one entry.
const MIN_LOW_LIST_HEIGHT = 36

test.use({ viewport: { width: WIDTH, height: FULL_HEIGHT } })

async function bottomOf(page: Page, selector: string): Promise<number> {
  const box = await page.locator(selector).boundingBox()
  return box ? Math.round(box.y + box.height) : -1
}

async function topOf(page: Page, selector: string): Promise<number> {
  const box = await page.locator(selector).boundingBox()
  return box ? Math.round(box.y) : -1
}

/** The shell's show path: keyboard-open class, then the inset on every frame. */
async function shellReportsKeyboard(page: Page, insetPx: number): Promise<void> {
  await page.evaluate((inset) => {
    const root = document.documentElement
    root.classList.toggle('synaplan-keyboard-open', inset > 0)
    root.style.setProperty('--keyboard-inset-height', `${inset}px`)
  }, insetPx)
}

/** The shell's frame path: the inset grows a step per animation frame. */
async function shellAnimatesKeyboard(page: Page, insetPx: number): Promise<void> {
  await page.evaluate(async (inset) => {
    const root = document.documentElement
    root.classList.add('synaplan-keyboard-open')
    for (let px = 0; px <= inset; px += 32) {
      root.style.setProperty('--keyboard-inset-height', `${Math.min(px, inset)}px`)
      await new Promise((resolve) => requestAnimationFrame(resolve))
    }
    root.style.setProperty('--keyboard-inset-height', `${inset}px`)
  }, insetPx)
}

async function installBridge(page: Page): Promise<void> {
  await page.addInitScript(() => {
    const requests: boolean[] = []
    Object.assign(window, {
      SynaplanChatKeyboard: { setDocked: (enabled: boolean) => requests.push(enabled) },
      __keyboardFrameRequests: requests,
    })
  })
}

test.describe('Native keyboard shrink — chat', () => {
  test.beforeEach(async ({ page }) => {
    await installBridge(page)
    await openApp(page)
  })

  test('@ci the composer meets the keyboard, header and drawer stay put', async ({ page }) => {
    const toggleTopBefore = await topOf(page, selectors.nav.mobileDrawerToggle)
    expect(await bottomOf(page, selectors.chat.composer)).toBe(FULL_HEIGHT)

    await page.locator(selectors.chat.textInput).click()
    // Focusing a field asks the shell for live keyboard frames.
    await expect
      .poll(() =>
        page.evaluate(
          () => (window as { __keyboardFrameRequests?: boolean[] }).__keyboardFrameRequests
        )
      )
      .toContain(true)

    await shellReportsKeyboard(page, KEYBOARD)

    await expect.poll(() => bottomOf(page, selectors.chat.composer)).toBe(KEYBOARD_TOP)
    expect(await topOf(page, selectors.nav.mobileDrawerToggle)).toBe(toggleTopBefore)
    // The drawer sits under the content column and keeps the full height.
    const drawer = await page.locator(selectors.nav.mobileDrawer).boundingBox()
    expect(drawer && Math.round(drawer.height)).toBe(FULL_HEIGHT)

    // Tapping the mobile drawer toggle while the composer is focused blurs the
    // input (dismisses the keyboard) and opens the drawer.
    await page.locator(selectors.chat.textInput).focus()
    await expect(page.locator(selectors.chat.textInput)).toBeFocused()
    await page.locator(selectors.nav.mobileDrawerToggle).click()
    await expect(page.locator(selectors.chat.textInput)).not.toBeFocused()
    await page.locator(selectors.nav.mobileDrawerToggle).click()

    // Keyboard gone: the composer owns the bottom edge again.
    await shellReportsKeyboard(page, 0)
    await expect.poll(() => bottomOf(page, selectors.chat.composer)).toBe(FULL_HEIGHT)
  })

  test('@ci a message sent while the keyboard is up lands above the composer', async ({ page }) => {
    const input = page.locator(selectors.chat.textInput)
    await input.click()
    await shellAnimatesKeyboard(page, KEYBOARD)
    await expect.poll(() => bottomOf(page, selectors.chat.composer)).toBe(KEYBOARD_TOP)

    const text = `keyboard pin ${Date.now()}`
    await input.fill(text)
    await input.press('Enter')
    const sent = page.getByTestId('message-container').filter({ hasText: text }).first()
    await expect(sent).toBeVisible()

    // The list follows the newest message; nothing hides under the composer.
    const area = page.locator(selectors.chat.messageArea)
    await expect
      .poll(() =>
        area.evaluate((el) => el.scrollHeight - el.clientHeight - Math.round(el.scrollTop))
      )
      .toBeLessThanOrEqual(1)
    const composerTop = await topOf(page, selectors.chat.composer)
    const box = await sent.boundingBox()
    expect(box && Math.round(box.y + box.height)).toBeLessThanOrEqual(composerTop)

    // Cold start into the same chat with the keyboard opening before the
    // messages have arrived: the list must still end up pinned to the bottom.
    await page.route('**/api/v1/chats/*/messages*', async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1200))
      await route.continue()
    })
    await page.reload()
    await input.click()
    await shellAnimatesKeyboard(page, KEYBOARD)
    await expect(sent).toBeAttached({ timeout: 20_000 })
    await expect
      .poll(() =>
        area.evaluate((el) => el.scrollHeight - el.clientHeight - Math.round(el.scrollTop))
      )
      .toBeLessThanOrEqual(1)
  })

  test('@ci a WebView that shrank above the keyboard leaves no empty band', async ({ page }) => {
    await page.locator(selectors.chat.textInput).click()
    // The shell saw the layout shrink and publishes a 0 inset for it.
    await page.setViewportSize({ width: WIDTH, height: KEYBOARD_TOP })
    await shellReportsKeyboard(page, 0)
    await page.evaluate(() => document.documentElement.classList.add('synaplan-keyboard-open'))

    await expect.poll(() => bottomOf(page, selectors.chat.composer)).toBe(KEYBOARD_TOP)
  })
})

/** The list ends right above the message card and nothing of it leaves the screen. */
async function expectListOnCard(
  page: Page,
  list: string,
  minHeight = MIN_LIST_HEIGHT
): Promise<void> {
  await expect(page.locator(list)).toBeVisible()
  await expect
    .poll(async () => {
      const cardTop = await topOf(page, selectors.chat.composerCard)
      return cardTop - (await bottomOf(page, list))
    })
    .toBe(LIST_GAP)
  const box = await page.locator(list).boundingBox()
  expect(box?.y).toBeGreaterThanOrEqual(0)
  // Room for at least one entry, or for the line that says there is none.
  const entries = await page.locator(list).locator('button').count()
  expect(box?.height).toBeGreaterThanOrEqual(entries > 0 ? minHeight : MIN_EMPTY_LIST_HEIGHT)
}

for (const [name, width, height, keyboard] of [
  ['phone', WIDTH, FULL_HEIGHT, KEYBOARD],
  ['landscape phone', 844, 390, 200],
  ['tablet', 820, 1180, 400],
] as const) {
  test(`@ci the "/" and "@" lists sit on the composer with and without keyboard (${name})`, async ({
    page,
  }) => {
    await page.setViewportSize({ width, height })
    await openApp(page)
    const input = page.locator(selectors.chat.textInput)

    for (const [key, list] of [
      ['/', selectors.chat.commandPalette],
      ['@', selectors.chat.fileMentionPalette],
    ]) {
      await shellReportsKeyboard(page, 0)
      await input.fill(key)
      await expectListOnCard(page, list)
      await shellAnimatesKeyboard(page, keyboard)
      await expectListOnCard(page, list)
      await input.press('Escape')
      await expect(page.locator(list)).toBeHidden()
    }
  })
}

test('@ci on a phone on its side the lists leave a way to go on', async ({ page }) => {
  await page.setViewportSize({ width: 844, height: 390 })
  await openApp(page)
  await shellReportsKeyboard(page, 200)
  const input = page.locator(selectors.chat.textInput)
  const send = page.locator(selectors.chat.sendBtn)

  // Several lines would push the list off the screen: the field shows its last ones.
  await input.fill('1\n2\n3\n4\n5\n6\n@')
  await expectListOnCard(page, selectors.chat.fileMentionPalette)

  // With nothing to pick the control bar stays, so the text can be sent.
  await input.fill('/nothing-fits')
  await expect(page.locator(selectors.chat.commandPalette)).toBeVisible()
  await expect(send).toBeVisible()

  await input.fill('/')
  await expect(send).toBeHidden()
  await input.press('Escape')
  await expect(send).toBeVisible()
})

test('@ci the lists stay usable where the browser itself makes the page lower', async ({
  page,
}) => {
  await page.setViewportSize({ width: 844, height: 390 })
  await openApp(page)
  const send = page.locator(selectors.chat.sendBtn)

  // Safari and Chrome on a phone: no keyboard event, only a very low page.
  await page.setViewportSize({ width: 844, height: 138 })
  await page.locator(selectors.chat.textInput).fill('/')
  await expectListOnCard(page, selectors.chat.commandPalette, MIN_LOW_LIST_HEIGHT)
  await expect(send).toBeHidden()
  await page.locator(selectors.chat.textInput).press('Escape')
  await expect(send).toBeVisible()
})

test('@ci the plus menu takes the place of an open list', async ({ page }) => {
  await openApp(page)
  await page.locator(selectors.chat.textInput).fill('/')
  await expect(page.locator(selectors.chat.commandPalette)).toBeVisible()
  await page.locator(selectors.chat.plusToggle).click()
  await expect(page.locator(selectors.chat.plusPanel)).toBeVisible()
  await expect(page.locator(selectors.chat.commandPalette)).toBeHidden()
})

test.describe('Native keyboard shrink — sign-in page', () => {
  test.use(LOGGED_OUT)

  test('@ci the page shrinks by the keyboard and scrolls its form', async ({ page }) => {
    await installBridge(page)
    await page.goto('/login')
    const form = page.locator(selectors.login.password)
    await expect(form).toBeVisible()
    const pageRoot = page.getByTestId('page-login')
    expect(await bottomOf(page, '[data-testid="page-login"]')).toBe(FULL_HEIGHT)

    await form.click()
    await shellReportsKeyboard(page, KEYBOARD)

    await expect.poll(() => bottomOf(page, '[data-testid="page-login"]')).toBe(KEYBOARD_TOP)
    // The page is the scroller: the form can be brought above the keyboard.
    await form.scrollIntoViewIfNeeded()
    const passwordBottom = await bottomOf(page, selectors.login.password)
    expect(passwordBottom).toBeLessThanOrEqual(KEYBOARD_TOP)
    expect(await pageRoot.evaluate((el) => getComputedStyle(el).overflowY)).toBe('auto')
  })
})
