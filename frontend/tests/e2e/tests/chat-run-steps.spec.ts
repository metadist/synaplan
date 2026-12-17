import type { Page, Route } from '@playwright/test'
import { test, expect } from '../test-setup'
import { openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

/**
 * The steps a chat run keeps above its answer.
 *
 * The answer is a real one; the run that belongs to it, with its steps, is
 * served through page.route(), so the test does not depend on what the model
 * decides to call.
 */
const RUN_ID = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const NEXT_RUN_ID = '01M9CQHZ8TTZT4GDPKQEQMQR79'
const STARTED_AT = 1_800_000_000

interface FakeRun {
  status: 'running' | 'completed' | 'stopped' | 'waiting_for_you'
  finishedAt: number | null
  stopCalls: number
  /** Set once "Keep going" was asked: the run that goes on. */
  continuedAs?: string
  /** What the run asks while it waits; the answers it got end up in `answered`. */
  questions?: {
    id: string
    text: string
    options: string[]
    recommended: number | null
    allowText: boolean
    multiple?: boolean
  }[]
  answered?: unknown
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
    id: run.continuedAs ?? RUN_ID,
    chatId,
    messageId,
    status: run.status,
    waitReason: run.status === 'waiting_for_you' ? 'question' : null,
    reason: null,
    steps: 3,
    startedAt: STARTED_AT,
    finishedAt: run.finishedAt,
    continuable: run.status === 'stopped',
    stopping: false,
    questions: run.status === 'waiting_for_you' ? (run.questions ?? null) : null,
  })
  const steps = [
    { seq: 2, event: 'thought', data: { step: 1, ms: 4000, text: 'Two sources will do.' } },
    {
      seq: 4,
      event: 'tool.result',
      data: {
        tool: 'web_search',
        args: '{\n    "query": "synaplan release notes"\n}',
        result: 'Found 5 results',
        chars: 15,
        truncated: false,
        failed: false,
        ms: 1200,
      },
    },
    {
      seq: 6,
      event: 'tool.result',
      data: {
        tool: 'web_fetch',
        args: '{\n    "url": "https://example.com/notes"\n}',
        result: 'Title: Release notes',
        chars: 20,
        truncated: true,
        failed: false,
        ms: 300,
      },
    },
  ].map((step) => ({ ...step, at: STARTED_AT * 1000 + step.seq }))

  await page.route('**/api/v1/runs**', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    if (url.pathname.endsWith('/runs/active')) {
      return json(route, {
        working: run.status === 'running' ? [chatId] : [],
        needsYou: run.status === 'waiting_for_you' ? [chatId] : [],
      })
    }
    if (url.pathname.endsWith('/runs') && request.method() === 'POST') {
      run.continuedAs = NEXT_RUN_ID
      run.status = 'running'
      run.finishedAt = null
      return route.fulfill({
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify(view()),
      })
    }
    if (url.pathname.endsWith('/runs')) {
      chatId = Number(url.searchParams.get('chatId'))
      messageId = await newestAnswerId(page, url.origin, chatId)
      return json(route, { runs: [view()] })
    }
    if (url.pathname.endsWith('/answer')) {
      run.answered = request.postDataJSON()
      run.status = 'running'
      return json(route, view())
    }
    if (url.pathname.endsWith('/stop')) {
      run.stopCalls += 1
      run.status = 'stopped'
      run.finishedAt = STARTED_AT + 31
      return json(route, { status: 'stopped', stopping: true })
    }
    if (url.pathname.endsWith('/events')) {
      const after = Number(url.searchParams.get('after') ?? 0)
      return json(route, {
        status: run.status,
        events: steps.filter((step) => step.seq > after),
      })
    }
    if (url.pathname.endsWith('/steps')) {
      return json(route, { status: run.status, steps })
    }
    return json(route, view())
  })
}

test.describe('@ci Chat run steps', () => {
  test('a finished run keeps one line above its answer that opens to its steps', async ({
    page,
  }) => {
    const chat = new ChatHelper(page)
    await openApp(page)
    await chat.startNewChat()
    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
    const answer = (await chat.waitForAnswer(previousCount, true)).trim()

    await serveRun(page, { status: 'completed', finishedAt: STARTED_AT + 66, stopCalls: 0 })
    await page.reload()

    const steps = page.getByTestId('run-steps')
    await expect(steps).toHaveAttribute('data-status', 'completed', { timeout: TIMEOUTS.LONG })
    await expect(page.getByTestId('text-run-summary')).toHaveText('Worked 1 min 6 s')
    await expect(page.getByTestId('run-step-list')).toHaveCount(0)
    // The steps sit above the answer, not inside its bubble.
    await expect(chat.conversationBubbles().last().getByTestId('run-steps')).toHaveCount(0)
    await expect(chat.conversationBubbles().last()).toContainText(answer)

    await page.getByTestId('btn-run-steps').click()
    await expect(page.getByTestId('run-step-thought')).toContainText('Thought 4 s')
    await expect(page.getByTestId('btn-run-group')).toHaveText('Explored 1 search, 1 page')

    await page.getByTestId('btn-run-group').click()
    const tools = page.getByTestId('btn-run-tool')
    await expect(tools).toHaveCount(2)
    await expect(tools.first()).toContainText('synaplan release notes')

    await tools.nth(1).click()
    await expect(page.getByTestId('run-tool-input')).toContainText('https://example.com/notes')
    await expect(page.getByTestId('run-tool-result')).toHaveText('Title: Release notes')
    await expect(page.getByTestId('run-tool-truncated')).toBeVisible()

    await page.getByTestId('btn-run-steps').click()
    await expect(page.getByTestId('run-step-list')).toHaveCount(0)
  })

  test('Stop in the composer ends a run that works after a reload and keeps the text', async ({
    page,
  }) => {
    const chat = new ChatHelper(page)
    await openApp(page)
    await chat.startNewChat()
    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
    const answer = (await chat.waitForAnswer(previousCount, true)).trim()

    const run: FakeRun = { status: 'running', finishedAt: null, stopCalls: 0 }
    await serveRun(page, run)
    await page.reload()

    const steps = page.getByTestId('run-steps')
    await expect(steps).toHaveAttribute('data-status', 'running', { timeout: TIMEOUTS.LONG })
    await expect(page.getByTestId('text-run-summary')).toHaveText('Working')
    await expect(page.getByTestId('btn-run-group')).toBeVisible()
    await expect(page.getByTestId('btn-run-stop')).toHaveCount(0)
    await expect(page.getByTestId('indicator-chat-active-run').first()).toBeVisible()

    const stop = page.getByTestId('btn-chat-send')
    await expect(stop).toHaveAttribute('aria-label', 'Stop')
    await stop.click()

    await expect(steps).toHaveAttribute('data-status', 'stopped', { timeout: TIMEOUTS.LONG })
    expect(run.stopCalls).toBe(1)
    await expect(page.getByTestId('text-run-summary')).toContainText('Stopped after')
    await expect(stop).not.toHaveAttribute('aria-label', 'Stop')
    await expect(chat.conversationBubbles().last()).toContainText(answer)

    // A stopped answer can go on: one press starts the next run in the same answer.
    const keepGoing = page.getByTestId('btn-run-keep-going')
    await expect(keepGoing).toHaveText('Keep going')
    await keepGoing.click()

    await expect(steps).toHaveAttribute('data-status', 'running', { timeout: TIMEOUTS.LONG })
    expect(run.continuedAs).toBe(NEXT_RUN_ID)
    await expect(keepGoing).toHaveCount(0)
    await expect(stop).toHaveAttribute('aria-label', 'Stop')
    await expect(chat.conversationBubbles().last()).toContainText(answer)
  })

  test('a run that asks shows its questions one at a time and goes on with the answers', async ({
    page,
  }) => {
    const chat = new ChatHelper(page)
    await openApp(page)
    await chat.startNewChat()
    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
    await chat.waitForAnswer(previousCount, true)

    const run: FakeRun = {
      status: 'waiting_for_you',
      finishedAt: null,
      stopCalls: 0,
      questions: [
        {
          id: 'budget',
          text: 'What is your budget?',
          options: ['up to 500', '500 to 1,000'],
          recommended: 1,
          allowText: true,
        },
        {
          id: 'needs',
          text: 'What matters most?',
          options: ['Timer', 'Bridge zone', 'Boost'],
          recommended: null,
          allowText: true,
          multiple: true,
        },
        { id: 'width', text: 'How wide is it?', options: [], recommended: null, allowText: true },
      ],
    }
    await serveRun(page, run)
    await page.reload()

    const card = page.getByTestId('run-questions')
    await expect(card).toBeVisible({ timeout: TIMEOUTS.LONG })
    await expect(card.getByTestId('text-run-question-position')).toHaveText('1 of 3')
    await expect(card).toContainText('What is your budget?')
    await expect(card).toContainText('Recommended')

    // The field for an own answer opens only with the last option.
    await expect(card.getByTestId('btn-ask-user-skip')).toHaveCount(0)
    await expect(card.getByTestId('input-ask-user')).toHaveCount(0)
    await card.getByText('Something else').click()
    await expect(card.getByTestId('input-ask-user')).toBeFocused()

    // Keyboard only: arrow up to the second option, Enter goes to the next question.
    await card.getByTestId('input-ask-user-option-own').focus()
    await page.keyboard.press('ArrowUp')
    await expect(card.getByTestId('input-ask-user-option-1')).toBeChecked()
    await expect(card.getByTestId('input-ask-user')).toHaveCount(0)
    await page.keyboard.press('Enter')
    await expect(card.getByTestId('text-run-question-position')).toHaveText('2 of 3')

    // A question that takes several answers: tick two, untick one, tick another.
    await expect(card.getByTestId('text-ask-user-several')).toBeVisible()
    await card.getByText('Boost').click()
    await card.getByText('Timer').click()
    await card.getByText('Bridge zone').click()
    await card.getByText('Bridge zone').click()
    await expect(card.getByTestId('input-ask-user-option-1')).not.toBeChecked()
    await card.getByTestId('btn-ask-user-submit').click()
    await expect(card.getByTestId('text-run-question-position')).toHaveText('3 of 3')

    // The arrows go back to an answer as it was given, and forward again.
    await card.getByTestId('btn-run-question-previous').click()
    await expect(card.getByTestId('text-run-question-position')).toHaveText('2 of 3')
    await expect(card.getByTestId('input-ask-user-option-0')).toBeChecked()
    await expect(card.getByTestId('input-ask-user-option-2')).toBeChecked()
    await card.getByTestId('btn-run-question-forward').click()
    await expect(card.getByTestId('text-run-question-position')).toHaveText('3 of 3')

    // What was answered so far survives a reload.
    await page.reload()
    await expect(card.getByTestId('text-run-question-position')).toHaveText('3 of 3', {
      timeout: TIMEOUTS.LONG,
    })

    await card.getByTestId('input-ask-user').fill('78 cm')
    await page.keyboard.press('Enter')

    await expect(card).toHaveCount(0)
    await expect(page.getByTestId('run-steps')).toHaveAttribute('data-status', 'running')
    expect(run.answered).toEqual({
      answers: [
        { id: 'budget', option: 1, text: null, skipped: false },
        { id: 'needs', option: null, text: null, options: [0, 2], skipped: false },
        { id: 'width', option: null, text: '78 cm', skipped: false },
      ],
    })
  })
})
