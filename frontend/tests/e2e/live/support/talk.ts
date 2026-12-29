/**
 * Talking to the installation in the browser, the way a person does: open a
 * chat, send a sentence, wait for the answer to end.
 */
import fs from 'fs'
import type { Locator, Page } from '@playwright/test'
import { openApp } from '../../helpers/auth'
import { ChatHelper } from '../../helpers/chat'
import { selectors } from '../../helpers/selectors'
import { assertStreamSucceeded } from '../../helpers/stream'
import { TIMEOUTS } from '../../config/config'
import { activeChatId, type AppApi } from './app'
import type { Own } from './fixtures'

/** Open the app and a fresh chat, and register the chat for deletion. */
export async function newChat(page: Page, own: Own): Promise<number> {
  await openApp(page)
  await new ChatHelper(page).startNewChat()
  const chatId = await activeChatId(page)
  own.chat(chatId)
  return chatId
}

/**
 * Send one sentence and wait until the answer ended, within the time the
 * catalog gives the check. An answer that ends in the error notice throws.
 * Returns the answer's bubble.
 */
export async function ask(page: Page, sentence: string, withinMs: number): Promise<Locator> {
  const chat = new ChatHelper(page)
  const before = await chat.sendMessage(sentence)
  const bubble = chat.conversationBubbles().nth(before)
  await bubble.waitFor({ state: 'visible', timeout: TIMEOUTS.VERY_LONG })
  await assertStreamSucceeded(bubble, withinMs)
  return bubble
}

/**
 * Allow the one action the check asked for. A chat that works in steps asks
 * before it saves or enters something outside the chat, and the card comes
 * and goes on its own time; so the caller looks for it each time it looks for
 * the result. Without a card this does nothing. A card for another action, a
 * mail for instance, is left alone, and the check then misses its result.
 */
export async function allow(
  app: AppApi,
  bubble: Locator,
  action: 'save_to_folder' | 'calendar_event'
): Promise<void> {
  const approve = bubble.locator(selectors.approval.approve)
  if (!(await approve.isVisible())) return
  if ((await app.newestApproval()) !== `skill:${action}`) return
  try {
    await approve.click({ timeout: 5_000 })
  } catch (error) {
    // The click before this one may take the card away only now.
    if (await approve.isVisible()) throw error
  }
}

/**
 * Open the public-link dialog of the newest chat, through the row menu of
 * the chat list. The newest chat is the first row of the account's own,
 * unpinned chats; pinned and incoming chats stand in lists of their own. The
 * caller still has to make sure the link belongs to its chat.
 */
export async function openShareDialog(page: Page): Promise<Locator> {
  const panel = page.locator(selectors.nav.sidebarChats)
  if (!(await panel.isVisible())) await page.locator(selectors.nav.sidebarV2ChatNav).click()
  const row = panel
    .locator(selectors.nav.chatManagerListRows)
    .locator(selectors.nav.chatV2Row)
    .first()
  await row.hover()
  await row.locator(selectors.nav.chatV2RowMenu).click()
  await page.locator(selectors.nav.chatV2Share).click()

  // With team sharing on, the public link sits one step further in.
  const teamDialog = page.locator(selectors.share.iamShareModal)
  const linkDialog = page.locator(selectors.share.shareModal)
  await teamDialog.or(linkDialog).first().waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
  if (await teamDialog.isVisible()) await page.locator(selectors.share.iamPublicLink).click()
  await linkDialog.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
  return page.locator(selectors.share.modalRoot)
}

/** Download the one file an answer carries, through its download button. */
export async function download(
  page: Page,
  bubble: Locator
): Promise<{ name: string; content: Buffer }> {
  const [file] = await Promise.all([
    page.waitForEvent('download', { timeout: TIMEOUTS.VERY_LONG }),
    bubble.locator(selectors.chat.messageFileDownload).first().click(),
  ])
  return { name: file.suggestedFilename(), content: fs.readFileSync(await file.path()) }
}
