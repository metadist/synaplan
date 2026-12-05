import type { Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { ChatHelper, nameActiveChat } from '../helpers/chat'
import { selectors } from '../helpers/selectors'
import { getApiUrl, TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

const CHAT = selectors.chat

function activeChatId(page: Page): Promise<string | null> {
  return page.evaluate(() => window.localStorage.getItem('synaplan_active_chat_id'))
}

test.describe('@ci Chat drafts', () => {
  test('text typed while New Chat opens goes to the new chat, and the last chat keeps its draft', async ({
    page,
    request,
    credentials,
  }) => {
    test.setTimeout(120_000)
    const chat = new ChatHelper(page)
    const textInput = page.locator(CHAT.textInput)
    const sendBtn = page.locator(CHAT.sendBtn)
    const userBubbles = page.locator(CHAT.userMessageBubble)
    const title = `Draft walk ${Date.now()}`
    const question = `Question for the new chat ${Date.now()}`
    const headers = await getAuthHeaders(request, credentials)
    const chatIds: string[] = []

    try {
      await test.step('Arrange: a named conversation', async () => {
        await openApp(page)
        await chat.startNewChat()
        const before = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
        await chat.waitForAnswer(before, true)
        await nameActiveChat(page, title)
        const id = await activeChatId(page)
        if (id) chatIds.push(id)
      })

      // A slow server: New Chat waits for the chat list, so the empty chat opens
      // well after the click, whether it is reused or created.
      await page.route(
        (url) => url.pathname === '/api/v1/chats',
        async (route) => {
          await new Promise((resolve) => setTimeout(resolve, 1_500))
          await route.continue()
        }
      )

      await test.step('Act: start a draft, then New Chat and type at once', async () => {
        await page.reload()
        await expect(textInput).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await textInput.fill('Draft for the named chat')
        await page.locator(selectors.nav.sidebarV2NewChat).click()
        await textInput.pressSequentially(question)
      })

      await test.step('Assert: the question waits in the new chat and is answered there', async () => {
        await expect(sendBtn).toBeEnabled({ timeout: TIMEOUTS.STANDARD })
        await expect(textInput).toHaveValue(question)
        // The composer belongs to the new chat before the message list has been
        // swapped. Counting while the named chat's answer is still on screen
        // makes waitForAnswer wait for a second bubble the new chat never gets.
        await expect(chat.conversationBubbles()).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
        const before = await chat.conversationBubbles().count()
        await sendBtn.click()
        await chat.waitForAnswer(before, true)
        await expect(userBubbles.filter({ hasText: question })).toBeVisible()
        await expect(userBubbles.filter({ hasText: PROMPTS.CHAT_SMOKE })).toHaveCount(0)
        const id = await activeChatId(page)
        if (id) chatIds.push(id)
      })

      await test.step('Assert: the named chat keeps its conversation and its draft', async () => {
        await page.locator(selectors.nav.chatV2Row).filter({ hasText: title }).click()
        await expect(userBubbles.filter({ hasText: PROMPTS.CHAT_SMOKE })).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(userBubbles.filter({ hasText: question })).toHaveCount(0)
        await expect(textInput).toHaveValue('Draft for the named chat')
      })
    } finally {
      for (const id of new Set(chatIds)) {
        await request.delete(`${getApiUrl()}/api/v1/chats/${id}`, { headers })
      }
    }
  })
})
