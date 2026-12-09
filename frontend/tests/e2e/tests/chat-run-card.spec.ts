import type { Page, Route } from '@playwright/test'
import { test, expect } from '../test-setup'
import { openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

/**
 * The card a chat run shows inside its answer.
 *
 * The loop is off on the @ci stack, so no real run exists there. The answer
 * is a real one; the run that belongs to it is served through page.route().
 */
const RUN_ID = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const STARTED_AT = 1_800_000_000

interface FakeRun {
  status: 'running' | 'completed' | 'stopped'
  finishedAt: number | null
  stopCalls: number
}

const json = (route: Route, body: unknown): Promise<void> =>
  route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) })

/** The id of the newest stored answer of a chat, read with the page's own session. */
async function newestAnswerId(page: Page, origin: string, chatId: number): Promise<number> {
  const response = await page.request.get(
    `${origin}/api/v1/chats/${chatId}/messages?offset=0&limit=50`
  )
  const body = (await response.json()) as { messages: { id: number; direction: string }[] }
  const answers = body.messages.filter((message) => message.direction === 'OUT')
  return answers[answers.length - 1].id
}

async function serveRun(page: Page, run: FakeRun): Promise<void> {
  let chatId = 0
  let messageId = 0
  const view = () => ({
    id: RUN_ID,
    chatId,
    messageId,
    status: run.status,
    waitReason: null,
    reason: null,
    steps: 3,
    startedAt: STARTED_AT,
    finishedAt: run.finishedAt,
  })
  const plan = {
    seq: 1,
    event: 'plan.updated',
    data: {
      items: [
        { text: 'Read the sources', state: 'done' },
        { text: 'Write the table', state: run.status === 'completed' ? 'done' : 'in_progress' },
      ],
    },
  }

  await page.route('**/api/v1/runs**', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    if (url.pathname.endsWith('/runs/active')) {
      return json(route, { working: run.status === 'running' ? [chatId] : [], needsYou: [] })
    }
    if (url.pathname.endsWith('/runs')) {
      chatId = Number(url.searchParams.get('chatId'))
      messageId = await newestAnswerId(page, url.origin, chatId)
      return json(route, { runs: [view()] })
    }
    if (url.pathname.endsWith('/stop')) {
      run.stopCalls += 1
      run.status = 'stopped'
      run.finishedAt = STARTED_AT + 31
      return json(route, { status: 'stopped', stopping: true })
    }
    if (url.pathname.endsWith('/events')) {
      const after = Number(url.searchParams.get('after') ?? 0)
      return json(route, { status: run.status, events: after < plan.seq ? [plan] : [] })
    }
    return json(route, view())
  })
}

test.describe('@ci Chat run card', () => {
  test('a finished run comes back folded after a reload and opens to its plan', async ({
    page,
  }) => {
    const chat = new ChatHelper(page)
    await openApp(page)
    await chat.startNewChat()
    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
    await chat.waitForAnswer(previousCount, true)

    await serveRun(page, { status: 'completed', finishedAt: STARTED_AT + 1440, stopCalls: 0 })
    await page.reload()

    const card = page.getByTestId('run-card')
    await expect(card).toHaveAttribute('data-status', 'completed', { timeout: TIMEOUTS.LONG })
    await expect(page.getByTestId('text-run-summary')).toContainText('24 min')
    await expect(page.getByTestId('run-plan')).toHaveCount(0)

    await page.getByTestId('btn-run-steps').click()
    await expect(page.getByTestId('run-plan-item')).toHaveCount(2)
    await expect(page.getByTestId('run-plan')).toContainText('Write the table')

    await page.getByTestId('btn-run-steps').click()
    await expect(page.getByTestId('run-plan')).toHaveCount(0)
  })

  test('Stop on the card ends the run and keeps the text', async ({ page }) => {
    const chat = new ChatHelper(page)
    await openApp(page)
    await chat.startNewChat()
    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
    const answer = (await chat.waitForAnswer(previousCount, true)).trim()

    const run: FakeRun = { status: 'running', finishedAt: null, stopCalls: 0 }
    await serveRun(page, run)
    await page.reload()

    const card = page.getByTestId('run-card')
    await expect(card).toHaveAttribute('data-status', 'running', { timeout: TIMEOUTS.LONG })
    await expect(page.getByTestId('run-plan-item')).toHaveCount(2)
    await expect(page.getByTestId('indicator-chat-active-run').first()).toBeVisible()

    await page.getByTestId('btn-run-stop').click()

    await expect(card).toHaveAttribute('data-status', 'stopped', { timeout: TIMEOUTS.LONG })
    expect(run.stopCalls).toBe(1)
    await expect(page.getByTestId('btn-run-stop')).toHaveCount(0)
    await expect(chat.conversationBubbles().last()).toContainText(answer)
  })
})
