import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { TIMEOUTS } from '../config/config'

/**
 * Incognito sessions never reach the database: the backend keeps a session
 * and its runs in Redis only (no chat/message rows), and the transcript lives
 * in the tab's own sessionStorage, so a reload of the same tab keeps it.
 * These tests pin down the reload, the two exit paths (toggle with
 * confirmation, New Chat) and the no-persistence guarantee.
 *
 * The toggle renders twice (mobile + desktop instance); tests scope it via
 * the desktop wrapper since @ci functional specs run on desktop viewports.
 */

test.describe('@ci Incognito Chat', () => {
  test('incognito turn is not persisted and ending the session discards it', async ({ page }) => {
    // Cold-boot arrange plus a full chat round-trip does not fit the 60s
    // default under shard load; without the headroom the generous waits inside
    // openApp() and waitForAnswer() cannot be reached and the test dies on the
    // wall clock, reporting no failing step.
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    // Kept short so the full text fits into both the chat title (50 chars)
    // and the sidebar preview (30 chars) if it ever leaked into a row.
    const uniqueMessage = `Incognito E2E ${Date.now()}`
    const chat = new ChatHelper(page)

    await test.step('Arrange: open app on a fresh chat', async () => {
      await openApp(page)
      await chat.startNewChat()
    })

    await test.step('Act: start an incognito session', async () => {
      await page
        .locator(selectors.incognito.desktopSection)
        .locator(selectors.incognito.toggle)
        .click()
      await page
        .locator(selectors.incognito.banner)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    })

    let previousCount: number
    await test.step('Act: send a message inside the session', async () => {
      previousCount = await chat.sendMessage(uniqueMessage)
    })

    await test.step('Assert: assistant answers without error', async () => {
      const answer = await chat.waitForAnswer(previousCount!)
      expect(answer.length).toBeGreaterThan(0)
    })

    await test.step('Assert: the chat list has no row for the incognito turn', async () => {
      const list = page.locator(selectors.nav.sidebarChats)
      // The list is already open on the chat page.
      if (!(await list.isVisible())) {
        await page.locator(selectors.nav.sidebarV2ChatNav).click()
      }
      await list.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await expect(
        list.locator(selectors.nav.chatV2Row).filter({ hasText: uniqueMessage })
      ).toHaveCount(0)
    })

    await test.step('Assert: a reload of the tab keeps the incognito chat', async () => {
      await page.reload()
      await page
        .locator(selectors.incognito.banner)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      // The demo reply quotes the message, so look in the person's own bubble only.
      await expect(
        page.locator(selectors.chat.userMessageBubble).filter({ hasText: uniqueMessage })
      ).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Act: end the session via toggle and confirm the discard warning', async () => {
      await page
        .locator(selectors.incognito.desktopSection)
        .locator(selectors.incognito.toggle)
        .click()
      const confirmBtn = page.locator(selectors.dialog.confirmBtn)
      await confirmBtn.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await confirmBtn.click()
      await page
        .locator(selectors.incognito.banner)
        .waitFor({ state: 'hidden', timeout: TIMEOUTS.SHORT })
    })

    await test.step('Assert: the transcript is discarded from the restored surface', async () => {
      await expect(page.getByText(uniqueMessage)).toHaveCount(0)
    })

    await test.step('Assert: nothing survived a reload', async () => {
      await openApp(page)
      await expect(page.getByText(uniqueMessage)).toHaveCount(0)
      const list = page.locator(selectors.nav.sidebarChats)
      if (!(await list.isVisible())) {
        await page.locator(selectors.nav.sidebarV2ChatNav).click()
      }
      await list.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await expect(
        list.locator(selectors.nav.chatV2Row).filter({ hasText: uniqueMessage })
      ).toHaveCount(0)
    })
  })

  test('starting a new chat leaves the incognito session', async ({ page }) => {
    const chat = new ChatHelper(page)

    await test.step('Arrange: open app and start an incognito session', async () => {
      await openApp(page)
      await page
        .locator(selectors.incognito.desktopSection)
        .locator(selectors.incognito.toggle)
        .click()
      await page
        .locator(selectors.incognito.banner)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    })

    await test.step('Act: click New Chat in the sidebar rail', async () => {
      await chat.startNewChat()
    })

    await test.step('Assert: the session ended and a normal empty chat is active', async () => {
      await page
        .locator(selectors.incognito.banner)
        .waitFor({ state: 'hidden', timeout: TIMEOUTS.SHORT })
      await expect(page.locator(selectors.chat.stateEmpty)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })
})
