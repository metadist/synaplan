import type { APIRequestContext, Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { isAgentsEnabled } from '../helpers/features'
import { selectors } from '../helpers/selectors'
import { getApiUrl, TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

const CHAT = selectors.chat
const ASSISTANTS = selectors.assistants

function activeChatId(page: Page): Promise<string | null> {
  return page.evaluate(() => window.localStorage.getItem('synaplan_active_chat_id'))
}

async function publishedAgent(
  request: APIRequestContext,
  headers: Record<string, string>,
  name = `Pin first message ${Date.now()}`
): Promise<number> {
  const created = await request.post(`${getApiUrl()}/api/v1/agents`, {
    headers,
    data: { name },
  })
  expect(created.ok()).toBeTruthy()
  const agentId = ((await created.json()) as { agent: { id: number } }).agent.id

  const published = await request.post(`${getApiUrl()}/api/v1/agents/${agentId}/publish`, {
    headers,
    data: { changelog: 'e2e' },
  })
  expect(published.ok()).toBeTruthy()

  return agentId
}

/** Answers every send with an empty reply and records the assistant it was sent to. */
async function recordSends(page: Page): Promise<string[]> {
  const seen: string[] = []
  await page.route('**/api/v1/messages/stream', async (route) => {
    if (route.request().method() !== 'POST') {
      await route.continue()
      return
    }
    const body = route.request().postDataJSON() as { agentId?: string | number }
    seen.push(body.agentId == null ? '' : String(body.agentId))
    await route.fulfill({
      status: 200,
      contentType: 'text/event-stream',
      body: 'data: {"status":"complete"}\n\n',
    })
  })

  return seen
}

test.describe('@ci Agents first chat message', () => {
  test('the first and second messages keep the assistant from Start chat', async ({
    page,
    request,
    credentials,
  }) => {
    test.skip(!(await isAgentsEnabled(request, credentials)), 'AGENTS.ENABLED is off')

    const headers = await getAuthHeaders(request, credentials)
    const agentId = await publishedAgent(request, headers)
    const seen = await recordSends(page)

    try {
      await page.goto(`/?agentId=${agentId}`)
      const providerSetup = page.locator(ASSISTANTS.providerSetup)
      const textInput = page.locator(CHAT.textInput)
      await expect(providerSetup.or(textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      test.skip(await providerSetup.isVisible(), 'No AI provider is configured for chat')
      await expect(page.locator(ASSISTANTS.pinnedBanner)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })

      await page.locator(CHAT.textInput).fill('Who are you?')
      await expect(page.locator(CHAT.sendBtn)).toBeEnabled({ timeout: TIMEOUTS.STANDARD })
      await page.locator(CHAT.sendBtn).click()
      await expect.poll(() => seen.length, { timeout: TIMEOUTS.STANDARD }).toBe(1)
      expect(seen[0]).toBe(String(agentId))
      await expect(page.locator(ASSISTANTS.pinnedBanner)).toBeVisible()

      await page.locator(CHAT.textInput).fill('And now?')
      await expect(page.locator(CHAT.sendBtn)).toBeEnabled({ timeout: TIMEOUTS.STANDARD })
      await page.locator(CHAT.sendBtn).click()
      await expect.poll(() => seen.length, { timeout: TIMEOUTS.STANDARD }).toBe(2)
      expect(seen[1]).toBe(String(agentId))
      await expect(page.locator(ASSISTANTS.pinnedBanner)).toBeVisible()

      await page.locator(ASSISTANTS.pinnedStop).click()
      await expect(page.locator(ASSISTANTS.pinnedBanner)).toBeHidden({
        timeout: TIMEOUTS.STANDARD,
      })
      await page.locator(CHAT.textInput).fill('Without the assistant')
      await expect(page.locator(CHAT.sendBtn)).toBeEnabled({ timeout: TIMEOUTS.STANDARD })
      await page.locator(CHAT.sendBtn).click()
      await expect.poll(() => seen.length, { timeout: TIMEOUTS.STANDARD }).toBe(3)
      expect(seen[2]).toBe('')
    } finally {
      await request.delete(`${getApiUrl()}/api/v1/agents/${agentId}`, { headers })
    }
  })

  test('text typed while Start chat leaves the last conversation is sent to the assistant', async ({
    page,
    request,
    credentials,
  }) => {
    test.skip(!(await isAgentsEnabled(request, credentials)), 'AGENTS.ENABLED is off')
    test.setTimeout(120_000)

    const name = `Start chat walk ${Date.now()}`
    const question = `Who are you, ${Date.now()}?`
    const headers = await getAuthHeaders(request, credentials)
    const agentId = await publishedAgent(request, headers, name)
    const chat = new ChatHelper(page)
    const textInput = page.locator(CHAT.textInput)
    const userBubbles = page.locator(CHAT.userMessageBubble)
    const chatIds: string[] = []

    try {
      await test.step('Arrange: the last chat holds a conversation', async () => {
        await openApp(page)
        await chat.startNewChat()
        const before = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
        await chat.waitForAnswer(before, true)
        const id = await activeChatId(page)
        if (id) chatIds.push(id)
      })

      // A slow server: the chat list and the assistant's new chat arrive well
      // after the composer is usable, whether an empty chat is reused or created.
      await page.route(
        (url) => url.pathname === '/api/v1/chats',
        async (route) => {
          await new Promise((resolve) => setTimeout(resolve, 1_500))
          await route.continue()
        }
      )

      await test.step('Act: Start chat with the assistant and type at once', async () => {
        await page.goto(`/?agentId=${agentId}`)
        await expect(textInput).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await textInput.fill(question)
      })

      await test.step('Assert: the question is answered in a chat of its own', async () => {
        await expect(page.locator(CHAT.sendBtn)).toBeEnabled({ timeout: TIMEOUTS.STANDARD })
        await expect(textInput).toHaveValue(question)
        const before = await chat.conversationBubbles().count()
        await page.locator(CHAT.sendBtn).click()
        await chat.waitForAnswer(before, true)
        await expect(userBubbles.filter({ hasText: question })).toBeVisible()
        await expect(userBubbles.filter({ hasText: PROMPTS.CHAT_SMOKE })).toHaveCount(0)
        const id = await activeChatId(page)
        if (id) chatIds.push(id)
      })

      await test.step('Assert: opened again without the link, the chat still talks to the assistant', async () => {
        await page.goto('/')
        await expect(userBubbles.filter({ hasText: question })).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(ASSISTANTS.pinnedBanner)).toContainText(name)
      })
    } finally {
      for (const id of new Set(chatIds)) {
        await request.delete(`${getApiUrl()}/api/v1/chats/${id}`, { headers })
      }
      await request.delete(`${getApiUrl()}/api/v1/agents/${agentId}`, { headers })
    }
  })
})
