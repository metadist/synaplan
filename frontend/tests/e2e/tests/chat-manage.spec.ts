import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp } from '../helpers/auth'
import { ChatHelper, openChatManager } from '../helpers/chat'
import { TIMEOUTS } from '../config/config'

/**
 * Chat manager row actions: rename (dialog prompt) and delete (danger
 * confirm). Complements chat-share.spec.ts, which covers the third row
 * action (Share) through the same menu.
 */

test.describe('@ci Chat Management', () => {
  test('user can rename a chat and delete it via the chat manager', async ({ page }) => {
    const renamedTitle = `Renamed chat ${Date.now()}`
    const chat = new ChatHelper(page)

    await test.step('Arrange: open app and start a fresh chat', async () => {
      await openApp(page)
      // An untouched New Chat stays out of the sidebar until the user has
      // written. One sent message puts this chat in the list as the newest
      // row (sorted by activity), without waiting for the answer.
      await chat.startNewChat()
      await chat.sendMessage('Rename this chat')
    })

    await test.step('Act: rename the newest chat via the row menu', async () => {
      await openChatManager(page)
      const list = page.locator(selectors.nav.sidebarChats)
      const newestRow = list.locator(selectors.nav.chatV2Row).first()
      await newestRow.hover()
      await newestRow.locator(selectors.nav.chatV2RowMenu).click({ force: true })
      await page.locator(selectors.nav.chatV2Rename).click()

      const promptInput = page.locator(selectors.dialog.promptInput)
      await promptInput.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await promptInput.fill(renamedTitle)
      await page.locator(selectors.dialog.confirmBtn).click()
    })

    await test.step('Assert: the row shows the new title', async () => {
      const list = page.locator(selectors.nav.sidebarChats)
      await expect(
        list.locator(selectors.nav.chatV2Row).filter({ hasText: renamedTitle })
      ).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: the new title survives a reload', async () => {
      await openApp(page)
      await openChatManager(page)
      const list = page.locator(selectors.nav.sidebarChats)
      await expect(
        list.locator(selectors.nav.chatV2Row).filter({ hasText: renamedTitle })
      ).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })

    const openDeleteConfirm = async () => {
      const list = page.locator(selectors.nav.sidebarChats)
      const row = list.locator(selectors.nav.chatV2Row).filter({ hasText: renamedTitle })
      await row.hover()
      await row.locator(selectors.nav.chatV2RowMenu).click({ force: true })
      await page.locator(selectors.nav.chatV2Delete).click()
      await page
        .locator(selectors.dialog.confirmBtn)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    }

    await test.step('Act: Enter on a focused Cancel keeps the chat', async () => {
      await openDeleteConfirm()
      await page.keyboard.press('Tab')
      await expect(page.locator(selectors.dialog.cancelBtn)).toBeFocused()
      await page.keyboard.press('Enter')

      await expect(page.locator(selectors.dialog.confirmBtn)).toBeHidden()
      const list = page.locator(selectors.nav.sidebarChats)
      await expect(
        list.locator(selectors.nav.chatV2Row).filter({ hasText: renamedTitle })
      ).toHaveCount(1)
    })

    await test.step('Act: delete the renamed chat with Enter', async () => {
      await openDeleteConfirm()
      await page.keyboard.press('Enter')
    })

    await test.step('Assert: the chat is gone and the surface stays usable', async () => {
      const list = page.locator(selectors.nav.sidebarChats)
      await expect(
        list.locator(selectors.nav.chatV2Row).filter({ hasText: renamedTitle })
      ).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })

      // Deleting the active chat must fall back to another chat; the composer stays usable.
      await expect(page.locator(selectors.chat.textInput)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(selectors.chat.textInput)).toBeEnabled()
    })
  })
})
