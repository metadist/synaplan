import { test, expect } from '../test-setup'
import { openApp } from '../helpers/auth'
import { ChatHelper, nameActiveChat } from '../helpers/chat'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

const CHAT = selectors.chat

test.describe('@ci Chat drafts', () => {
  test('text typed while New Chat opens goes to the new chat, and the last chat keeps its draft', async ({
    page,
  }) => {
    test.setTimeout(90_000)
    const chat = new ChatHelper(page)
    const textInput = page.locator(CHAT.textInput)
    const sendBtn = page.locator(CHAT.sendBtn)
    const title = `Draft walk ${Date.now()}`

    await test.step('Arrange: a named conversation', async () => {
      await openApp(page)
      await chat.startNewChat()
      const before = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
      await chat.waitForAnswer(before, true)
      await nameActiveChat(page, title)
    })
    const namedChatId = await page.evaluate(() =>
      window.localStorage.getItem('synaplan_active_chat_id')
    )

    const sentTo: string[] = []
    await page.route('**/api/v1/messages/stream', async (route) => {
      if (route.request().method() !== 'POST') {
        await route.continue()
        return
      }
      const body = route.request().postDataJSON() as { chatId?: string | number }
      sentTo.push(String(body.chatId ?? ''))
      await route.fulfill({
        status: 200,
        contentType: 'text/event-stream',
        body: 'data: {"status":"complete"}\n\n',
      })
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
      await textInput.pressSequentially('Question for the new chat')
    })

    await test.step('Assert: the question waits in the new chat and is sent there', async () => {
      await expect(sendBtn).toBeEnabled({ timeout: TIMEOUTS.STANDARD })
      await expect(textInput).toHaveValue('Question for the new chat')
      await sendBtn.click()
      await expect.poll(() => sentTo.length, { timeout: TIMEOUTS.STANDARD }).toBe(1)
      expect(sentTo[0]).not.toBe(namedChatId)
    })

    await test.step('Assert: the named chat still holds its draft', async () => {
      await page.locator(selectors.nav.chatV2Row).filter({ hasText: title }).click()
      await expect(textInput).toHaveValue('Draft for the named chat', {
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })
})
