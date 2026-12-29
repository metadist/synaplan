import type { APIRequestContext, Browser, Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { ChatHelper, nameActiveChat } from '../helpers/chat'
import { selectors } from '../helpers/selectors'
import { getApiUrl, TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

async function activeChatId(page: Page): Promise<string> {
  const id = await page.evaluate(() => window.localStorage.getItem('synaplan_active_chat_id'))
  return id ?? ''
}

/** The laptop hears nothing from the server on its own, as after a long sleep. */
async function openWithoutRealtime(page: Page): Promise<void> {
  await page.routeWebSocket(/\/connection\/websocket/, () => {})
  await openApp(page)
}

/** Presses New chat and waits until another chat than `left` is open. */
async function newChat(page: Page, left = ''): Promise<string> {
  await page.locator(selectors.nav.sidebarV2NewChat).click()
  await expect.poll(() => activeChatId(page), { timeout: TIMEOUTS.STANDARD }).not.toBe(left)
  await expect(page.locator(selectors.chat.stateEmpty)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  return activeChatId(page)
}

test.describe('@ci Tidying empty chats', () => {
  let chatIds: Set<string>
  let headers: Record<string, string>

  const messagesOf = (request: APIRequestContext, chatId: string) =>
    request.get(`${getApiUrl()}/api/v1/chats/${chatId}/messages`, { headers })

  /** A chat with an answer, and an empty one that is open. */
  async function prepareLaptop(
    page: Page
  ): Promise<{ named: string; title: string; empty: string }> {
    const chat = new ChatHelper(page)
    await openWithoutRealtime(page)
    await newChat(page)
    await chat.waitForAnswer(await chat.sendMessage(PROMPTS.CHAT_SMOKE), true)
    const named = await activeChatId(page)
    chatIds.add(named)
    const title = `Tidying ${Date.now()}`
    await nameActiveChat(page, title)
    const empty = await newChat(page, named)
    chatIds.add(empty)
    return { named, title, empty }
  }

  /** The same person writes on the phone, into the chat the laptop shows as empty. */
  async function writeOnPhone(
    browser: Browser,
    storageState: Awaited<ReturnType<ReturnType<Page['context']>['storageState']>>,
    empty: string,
    { question, title }: { question: string; title: string }
  ): Promise<void> {
    const context = await browser.newContext({ storageState })
    try {
      const phone = await context.newPage()
      await openApp(phone)
      await phone.locator(selectors.nav.sidebarV2NewChat).click()
      await expect.poll(() => activeChatId(phone), { timeout: TIMEOUTS.STANDARD }).toBe(empty)
      const chat = new ChatHelper(phone)
      await chat.waitForAnswer(await chat.sendMessage(question), true)
      await nameActiveChat(phone, title)
    } finally {
      await context.close()
    }
  }

  test.beforeEach(async ({ request, credentials }) => {
    test.setTimeout(120_000)
    chatIds = new Set()
    headers = await getAuthHeaders(request, credentials)
  })

  test.afterEach(async ({ request }) => {
    for (const id of chatIds) {
      await request.delete(`${getApiUrl()}/api/v1/chats/${id}`, { headers })
    }
  })

  for (const way of ['picking another chat', 'New Chat'] as const) {
    test(`${way} keeps what was written on another device`, async ({
      page,
      browser,
      request,
      workerStorageState,
    }) => {
      const question = `Written on the phone ${Date.now()}`
      const phoneTitle = `Phone ${Date.now()}`
      const { title, empty } = await prepareLaptop(page)
      const namedRow = page.locator(selectors.nav.chatV2Row).filter({ hasText: title })

      await writeOnPhone(browser, workerStorageState, empty, { question, title: phoneTitle })

      if (way === 'New Chat') {
        chatIds.add(await newChat(page, empty))
      } else {
        await namedRow.click()
        await expect(
          page.locator(selectors.chat.userMessageBubble).filter({ hasText: PROMPTS.CHAT_SMOKE })
        ).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      }

      // The list is loaded again only after the server has decided.
      const keptRow = page.locator(selectors.nav.chatV2Row).filter({ hasText: phoneTitle })
      await expect(keptRow).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      const kept = await messagesOf(request, empty)
      expect(kept.status()).toBe(200)
      expect(await kept.text()).toContain(question)

      await keptRow.click()
      await expect(
        page.locator(selectors.chat.userMessageBubble).filter({ hasText: question })
      ).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })
  }

  test('a chat that is really empty is still tidied away', async ({ page, request }) => {
    const { title, empty } = await prepareLaptop(page)

    await page.locator(selectors.nav.chatV2Row).filter({ hasText: title }).click()

    await expect
      .poll(async () => (await messagesOf(request, empty)).status(), { timeout: TIMEOUTS.STANDARD })
      .toBe(404)
  })

  test('an empty chat with unsent text stays, and New Chat brings the text back', async ({
    page,
    request,
  }) => {
    const { named, title, empty } = await prepareLaptop(page)
    const draft = `Not sent yet ${Date.now()}`
    const input = page.locator(selectors.chat.textInput)

    // Left right after typing: the draft is not stored yet when the chat changes.
    await input.fill(draft)
    await page.locator(selectors.nav.chatV2Row).filter({ hasText: title }).click()
    await expect(
      page.locator(selectors.chat.userMessageBubble).filter({ hasText: PROMPTS.CHAT_SMOKE })
    ).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expect(input).toHaveValue('')

    expect(await newChat(page, named)).toBe(empty)
    await expect(input).toHaveValue(draft)
    expect((await messagesOf(request, empty)).status()).toBe(200)

    // Without the text the chat is as it was made, and goes when it is left.
    await input.fill('')
    await page.locator(selectors.nav.chatV2Row).filter({ hasText: title }).click()
    await expect
      .poll(async () => (await messagesOf(request, empty)).status(), { timeout: TIMEOUTS.STANDARD })
      .toBe(404)
  })
})
